<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Execution;

use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Agent\Exception\MaxIterationsExceededException;
use Symfony\AI\Agent\Execution\Event\PreModelRequest;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result as ResultUpdate;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRoundExecuted;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRoundStarting;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\ToolCallRound;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Metadata\Metadata;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Drives a single agent invocation, producing the generator of updates an {@see Execution} wraps.
 *
 * The tool-calling loop is iterative: every round invokes the model, executes the tool calls it requested
 * and feeds the results back, until the model answers without asking for further tools. A streamed round
 * is assembled by the {@see StreamConsumer}, so a streamed tool call is just another round of that same loop.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @internal
 */
final class Runner
{
    private readonly StreamConsumer $streamConsumer;

    public function __construct(
        private readonly PlatformInterface $platform,
        private readonly ?ToolCallHandler $toolCallHandler = null,
        private readonly ?ToolboxInterface $toolbox = null,
        private readonly ?int $maxToolCalls = 50,
        private readonly bool $includeSources = false,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ?string $agentName = null,
    ) {
        $this->streamConsumer = new StreamConsumer();
    }

    /**
     * @param non-empty-string|Model                        $model
     * @param array<string, mixed>                          $options
     * @param (\Closure(MessageBag): void)|null             $onToolRound receives the messages after each round, also after one that a cancellation cut off
     * @param (\Closure(list<ToolCall>): void)|null         $onStart     receives the approved tool calls once started, before they get executed
     * @param PendingInjections|null                        $injections  messages injected while running, handed to the model with its next request
     * @param (\Closure(MessageBag, MessageBag): void)|null $onBranch    receives the messages and the branch continuing them
     * @param (\Closure(list<ToolCall>): void)|null         $onDelegate  receives the resumed tool calls whose subagent waits for a decision
     *
     * @return \Generator<int, UpdateInterface, mixed, void>
     */
    public function run(string|Model $model, MessageBag $messages, array $options, ?Cancellation $cancellation = null, ?\Closure $onToolRound = null, ?\Closure $onStart = null, ?PendingInjections $injections = null, ?\Closure $onBranch = null, ?\Closure $onDelegate = null): \Generator
    {
        $metadata = new Metadata();
        // a resumed round continues the count of its turn, a round without its number counts as one
        $round = $messages->getToolCallRound();
        $iterations = null === $round ? 0 : ($round->getAssistantMessage()->getToolRound() ?? 1);
        $sources = $this->includeSources ? $this->sourcesOfTurn($messages) : new SourceCollection();
        $suspended = false;
        $assistantMessage = null;

        // a listener can answer the resumed round, like any other round, instead of invoking the model again
        [$messages, $sources, $suspendedToolCalls, $result] = yield from $this->resume($messages, $options, $sources, $cancellation, $onToolRound, $onStart, $onDelegate);
        $answered = null !== $result;
        if ([] !== $suspendedToolCalls) {
            $result = yield from $this->suspend($suspendedToolCalls);
            $suspended = true;
        }

        while (!$suspended && !$answered) {
            $injected = $injections?->getMissingIn($messages) ?? [];
            if ([] !== $injected) {
                $messages = yield from $this->inject($messages, $injected, $onToolRound);
            }

            // a branch can cover injected messages without having them itself
            $conversation = $messages;
            $messages = $this->continueInBranch($messages, $cancellation, $onBranch);
            if ($cancellation?->isRequested()) {
                return;
            }

            $tools = ToolSelection::fromOptions($options, $this->toolbox);

            $deferredResult = $this->platform->invoke($model, $messages, $tools->getOptions());
            $cancellation?->activate($deferredResult->getRawResult());

            try {
                yield new Progress(Progress::STAGE_MODEL_REQUEST, 'Invoking model.', $model);

                if ($cancellation?->isRequested()) {
                    return;
                }

                $result = $deferredResult->getResult();

                $assistantMessage = null;
                if ($result instanceof StreamResult) {
                    $streamedResult = yield from $this->streamConsumer->consume($result, $conversation, $cancellation, $injections);
                    if (null === $streamedResult) {
                        return;
                    }

                    [$result, $assistantMessage] = $streamedResult;
                }

                $injections?->confirm($conversation);
            } finally {
                $cancellation?->deactivate();
            }

            if ($cancellation?->isRequested()) {
                return;
            }

            $toolCallResult = $this->extractToolCallResult($result);
            if (null === $toolCallResult && [] !== ($injections?->getMissingIn($messages) ?? [])) {
                $metadata->merge($result->getMetadata());
                $messages = $messages->with($this->toAssistantMessage($result, $assistantMessage, $result->getMetadata()->all()));

                continue;
            }

            if (null === $toolCallResult || null === $this->toolCallHandler) {
                break;
            }

            // $metadata aggregates the tool calling rounds, the final result carries its own
            $metadata->merge($result->getMetadata());

            ++$iterations;
            if (null !== $this->maxToolCalls && $iterations > $this->maxToolCalls) {
                throw new MaxIterationsExceededException($this->maxToolCalls);
            }

            $toolCalls = array_values($toolCallResult->getContent());
            $tools->denyRestricted($toolCalls);

            $roundMessage = $this->toAssistantMessage($result, $assistantMessage, $result->getMetadata()->all())->withToolCalls(...$toolCalls)->withToolRound($iterations);
            $this->eventDispatcher?->dispatch(new ToolCallRoundStarting(new ToolCallRound($roundMessage), $messages->with($roundMessage), $this->agentName));
            $roundMessage = $this->toolCallHandler->decide($roundMessage, $messages);
            $toolCalls = array_values($roundMessage->getToolCalls());

            $messages = $messages->with($roundMessage);
            [$messages, $sources, $toolResults, $delegated] = yield from $this->toolCallHandler->handle($messages, $sources, $toolCalls, $cancellation, $onToolRound);

            if (null !== $onToolRound) {
                $onToolRound($messages);
            }

            $suspendedToolCalls = [...array_values(array_filter($toolCalls, static fn (ToolCall $toolCall): bool => $toolCall->isSuspended())), ...$delegated];
            $event = new ToolCallRoundExecuted($toolResults, $this->roundOf($messages), $suspendedToolCalls, $this->agentName);
            $this->eventDispatcher?->dispatch($event);

            if ([] !== $suspendedToolCalls) {
                $result = yield from $this->suspend($suspendedToolCalls);
                $suspended = true;

                break;
            }

            if ($event->hasResult()) {
                $result = $event->getResult();
                $assistantMessage = null;

                break;
            }
        }

        \assert($result instanceof ResultInterface);

        $roundMetadata = $result->getMetadata()->all();
        if ($this->includeSources) {
            $roundMetadata['sources'] = $sources;
        }
        $answer = fn (?ResultInterface $replacement = null): MessageBag => $messages->with(null === $replacement
            ? $this->toAssistantMessage($result, $assistantMessage, $roundMetadata)
            : $this->toAssistantMessage($replacement, null, $roundMetadata));

        if ($suspended) {
            $answer = static fn (?ResultInterface $replacement = null): MessageBag => $messages;
        }

        // Merged in order, so mergeable values like the token usage add up and the final result's own values win
        $metadata->merge($result->getMetadata());
        $result->getMetadata()->set($metadata->all());

        if ($this->includeSources) {
            $result->getMetadata()->add('sources', $sources);
        }

        yield new ResultUpdate($result, $answer);
    }

    /**
     * Appends the messages injected while running to the conversation, reporting each one as progress.
     *
     * @param non-empty-list<UserMessage>       $injected
     * @param (\Closure(MessageBag): void)|null $onToolRound
     *
     * @return \Generator<int, UpdateInterface, mixed, MessageBag>
     */
    private function inject(MessageBag $messages, array $injected, ?\Closure $onToolRound): \Generator
    {
        foreach ($injected as $message) {
            $messages = $messages->with($message);
        }

        if (null !== $onToolRound) {
            $onToolRound($messages);
        }

        foreach ($injected as $message) {
            yield new Progress(Progress::STAGE_INJECTION, 'Injected a message.', $message);
        }

        return $messages;
    }

    /**
     * Continues the tool calls a suspended execution left at the end of the conversation: starts and executes the
     * approved ones and answers the rejected and fulfilled ones.
     *
     * A started call without an answer may or may not have run before, so it waits like a suspended one, to be
     * rejected or fulfilled.
     *
     * @param array<string, mixed>                  $options
     * @param (\Closure(MessageBag): void)|null     $onToolRound
     * @param (\Closure(list<ToolCall>): void)|null $onStart
     * @param (\Closure(list<ToolCall>): void)|null $onDelegate
     *
     * @return \Generator<int, UpdateInterface, mixed, array{MessageBag, SourceCollection, list<ToolCall>, ResultInterface|null}> with the tool calls that stay suspended and the result a listener set
     */
    private function resume(MessageBag $messages, array $options, SourceCollection $sources, ?Cancellation $cancellation, ?\Closure $onToolRound, ?\Closure $onStart, ?\Closure $onDelegate): \Generator
    {
        $waiting = $messages->getOpenToolCalls(ToolCallState::Suspended, ToolCallState::Started);
        $decided = $messages->getOpenToolCalls(ToolCallState::Approved, ToolCallState::Rejected, ToolCallState::Fulfilled);
        $approved = array_values(array_filter($decided, static fn (ToolCall $toolCall): bool => $toolCall->isApproved()));

        if ([] === $decided) {
            return [$messages, $sources, $waiting, null];
        }

        if (null === $this->toolCallHandler) {
            throw new InvalidArgumentException('Resuming tool calls requires a toolbox.');
        }

        if ([] !== $approved) {
            ToolSelection::fromOptions($options, $this->toolbox)->denyRestricted($approved);
        }

        $this->eventDispatcher?->dispatch(new ToolCallRoundStarting($this->roundOf($messages), $messages, $this->agentName));

        if ([] !== $approved) {
            $started = [];
            foreach ($decided as $i => $toolCall) {
                if (\in_array($toolCall, $approved, true)) {
                    $decided[$i] = $started[] = $toolCall->start();
                    $messages = $messages->withToolCall($decided[$i]);
                }
            }

            if (null !== $onStart) {
                $onStart($started);
            }
        }

        $onHandled = static function (MessageBag $messages, array $delegated) use ($onToolRound, $onDelegate): void {
            if ([] !== $delegated && null !== $onDelegate) {
                $onDelegate($delegated);
            }

            if (null !== $onToolRound) {
                $onToolRound($messages);
            }
        };

        [$messages, $sources, $toolResults, $delegated] = yield from $this->toolCallHandler->handle($messages, $sources, $decided, $cancellation, $onHandled);
        $onHandled($messages, $delegated);
        $waiting = [...$waiting, ...$delegated];

        $event = new ToolCallRoundExecuted($toolResults, $this->roundOf($messages), $waiting, $this->agentName);
        $this->eventDispatcher?->dispatch($event);

        return [$messages, $sources, $waiting, $event->hasResult() ? $event->getResult() : null];
    }

    /**
     * @param (\Closure(MessageBag, MessageBag): void)|null $onBranch
     */
    private function continueInBranch(MessageBag $messages, ?Cancellation $cancellation, ?\Closure $onBranch): MessageBag
    {
        $event = new PreModelRequest($messages, $this->agentName);
        $this->eventDispatcher?->dispatch($event);

        if (null === ($branch = $event->getBranch()) || $cancellation?->isRequested()) {
            return $messages;
        }

        if (null !== $onBranch) {
            $onBranch($messages, $branch);
        }

        return $branch;
    }

    private function roundOf(MessageBag $messages): ToolCallRound
    {
        $round = $messages->getToolCallRound();
        \assert($round instanceof ToolCallRound);

        return $round;
    }

    /**
     * The suspended tool calls are the result, the assistant message asking for them is already part of the messages.
     *
     * @param non-empty-list<ToolCall> $toolCalls
     *
     * @return \Generator<int, UpdateInterface, mixed, ToolCallResult>
     */
    private function suspend(array $toolCalls): \Generator
    {
        yield new Progress(Progress::STAGE_SUSPENSION, 'Waiting for the suspended tool calls to be approved, rejected or fulfilled.', $toolCalls);

        return new ToolCallResult($toolCalls);
    }

    private function sourcesOfTurn(MessageBag $messages): SourceCollection
    {
        $sources = new SourceCollection();
        $laterRound = null;
        foreach (array_reverse($messages->getMessages()) as $message) {
            // a user message before a later round of the turn, e.g. an injected one, doesn't start the turn
            if ($message instanceof UserMessage && ($laterRound ?? 1) <= 1) {
                break;
            }

            if ($message instanceof AssistantMessage && $message->hasToolCalls()) {
                $laterRound = $message->getToolRound();
            }

            $answerSources = $message instanceof ToolCallMessage ? $message->getMetadata()->get('sources') : null;
            if ($answerSources instanceof SourceCollection) {
                $sources = $answerSources->merge($sources);
            }
        }

        return $sources;
    }

    /**
     * The round's answer as assistant message, carrying the metadata of that round only, like its token usage.
     *
     * @param array<string, mixed> $metadata
     */
    private function toAssistantMessage(ResultInterface $result, ?AssistantMessage $streamedMessage, array $metadata): AssistantMessage
    {
        $message = $streamedMessage ?? Message::ofAssistant($result);
        $message->getMetadata()->set($metadata);

        return $message;
    }

    private function extractToolCallResult(ResultInterface $result): ?ToolCallResult
    {
        if ($result instanceof ToolCallResult) {
            return $result;
        }

        if ($result instanceof MultiPartResult) {
            return $result->asToolCallResult();
        }

        return null;
    }
}
