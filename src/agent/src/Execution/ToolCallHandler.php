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

use Symfony\AI\Agent\Exception\CancellationException;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\Event\ToolResultConverted;
use Symfony\AI\Agent\Toolbox\SequentialToolExecutor;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\Tool\SuspendedDelegation;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolExecution;
use Symfony\AI\Agent\Toolbox\ToolExecutorInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\ToolCallRound;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Handles the tool calls of a round. Listeners decide on them first, then they are handled by their state: it executes
 * the requested, approved and started calls, answers the rejected and fulfilled ones with their reason or content, and
 * leaves the suspended ones unanswered, as well as the ones whose subagent waits for a decision.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @internal
 */
final class ToolCallHandler
{
    public function __construct(
        private readonly ToolboxInterface $toolbox,
        private readonly ToolExecutorInterface $toolExecutor = new SequentialToolExecutor(),
        private readonly ToolResultConverter $resultConverter = new ToolResultConverter(),
        private readonly bool $includeSources = false,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ?string $agentName = null,
    ) {
    }

    /**
     * Lets listeners suspend or reject the tool calls of a new round, one by one in the order of the model.
     */
    public function decide(AssistantMessage $message, MessageBag $messages): AssistantMessage
    {
        if (null === $this->eventDispatcher) {
            return $message;
        }

        $definitions = $this->definitions();
        foreach ($message->getToolCalls() as $toolCall) {
            $event = new ToolCallRequested($toolCall, $definitions, new ToolCallRound($message), $messages, $this->agentName);
            $this->eventDispatcher->dispatch($event);

            $message = $event->getRound()->getAssistantMessage();
        }

        return $message;
    }

    /**
     * @param MessageBag                                        $messages  the conversation, ending with the round
     * @param list<ToolCall>                                    $toolCalls the tool calls of the round to handle
     * @param (\Closure(MessageBag, list<ToolCall>): void)|null $onCancel  receives the messages of a round that a cancellation cut off, and the calls that wait for their subagent
     *
     * @return \Generator<int, UpdateInterface, mixed, array{MessageBag, SourceCollection, list<ToolResult>, list<ToolCall>}> with the answers appended, and the calls that wait for their subagent
     *
     * @throws CancellationException when the execution was canceled before all tool calls were started
     */
    public function handle(MessageBag $messages, SourceCollection $sources, array $toolCalls, ?Cancellation $cancellation = null, ?\Closure $onCancel = null): \Generator
    {
        $executable = array_values(array_filter($toolCalls, static fn (ToolCall $toolCall): bool => \in_array($toolCall->getState(), [ToolCallState::Requested, ToolCallState::Approved, ToolCallState::Started], true)));
        $started = [];
        $finished = [];
        $completed = false;

        // a canceled execution closes this generator, so nothing after the yield it stopped at runs
        try {
            $toolResults = yield from $this->execute($executable, $cancellation, $started, $finished);
            $completed = true;
        } finally {
            if (!$completed && null !== $onCancel && $cancellation?->isRequested()) {
                [$messages, , , $delegated] = $this->answer($messages, $sources, $toolCalls, $this->resultsOfCanceled($executable, $started, $finished), $cancellation);
                $onCancel($messages, $delegated);
            }
        }

        [$messages, $sources, $toolResults, $delegated, $answers] = $this->answer($messages, $sources, $toolCalls, $toolResults, $cancellation);

        yield from $this->report($answers, $cancellation, null === $onCancel ? null : static fn () => $onCancel($messages, $delegated));

        return [$messages, $sources, $toolResults, $delegated];
    }

    /**
     * A generator of its own, as PHP before 8.4 skips the finally block when closing a generator after a completed "yield from".
     *
     * @param list<ToolCallMessage>   $answers
     * @param (\Closure(): void)|null $onCancel
     *
     * @return \Generator<int, UpdateInterface, mixed, void>
     */
    private function report(array $answers, ?Cancellation $cancellation, ?\Closure $onCancel): \Generator
    {
        $completed = false;

        try {
            foreach ($answers as $answer) {
                $toolCall = $answer->getToolCall();
                $message = ToolCallState::Rejected === $toolCall->getState() || ToolCallState::Fulfilled === $toolCall->getState()
                    ? \sprintf('Answered the %s tool call "%s".', $toolCall->getState()->value, $toolCall->getName())
                    : \sprintf('Answered the tool call "%s".', $toolCall->getName());
                yield new Progress(Progress::STAGE_TOOL_RESULT, $message, $answer);
            }

            $completed = true;
        } finally {
            if (!$completed && null !== $onCancel && $cancellation?->isRequested()) {
                $onCancel();
            }
        }
    }

    /**
     * @param list<ToolCall>         $toolCalls
     * @param array<int, ToolResult> $toolResults keyed by the object id of the tool call
     *
     * @return array{MessageBag, SourceCollection, list<ToolResult>, list<ToolCall>, list<ToolCallMessage>}
     */
    private function answer(MessageBag $messages, SourceCollection $sources, array $toolCalls, array $toolResults, ?Cancellation $cancellation): array
    {
        $delegated = [];
        foreach ($toolResults as $id => $toolResult) {
            $delegation = $toolResult->getResult();
            if ($delegation instanceof SuspendedDelegation) {
                $delegated[$id] = $toolResult->getToolCall()->delegate($delegation->getMessages(), $delegation->getReason());
                unset($toolResults[$id]);
            }
        }

        if ([] !== $delegated) {
            $messages = $this->replaceToolCalls($messages, $delegated);
        }

        // answered in the order the model requested them
        $answered = [];
        foreach ($toolCalls as $toolCall) {
            $toolResult = match ($toolCall->getState()) {
                ToolCallState::Rejected => new ToolResult($toolCall, $toolCall->getReason() ?? 'The tool call was rejected.'),
                ToolCallState::Fulfilled => new ToolResult($toolCall, $toolCall->getContent()),
                default => $toolResults[spl_object_id($toolCall)] ?? null,
            };

            if (null !== $toolResult) {
                $answered[] = $toolResult;
            }
        }

        $round = $messages->getToolCallRound();
        \assert($round instanceof ToolCallRound);

        try {
            $contents = array_map(fn (ToolResult $toolResult): string => $this->convert($toolResult, $round), $answered);
        } catch (\Throwable $exception) {
            // a round without its answers can't be saved
            $cancellation?->setSaveError($exception);

            throw $exception;
        }

        $answers = [];
        foreach ($answered as $i => $toolResult) {
            $answer = Message::ofToolCall($toolResult->getToolCall(), $contents[$i])->withIsError($toolResult->isError());

            if (null !== $toolResult->getSources()) {
                $sources = $sources->merge($toolResult->getSources());

                // stored on the answer, so a resumed turn keeps the sources of its earlier rounds
                if ($this->includeSources) {
                    $answer->getMetadata()->add('sources', $toolResult->getSources());
                }
            }

            $messages = $messages->with($answer);
            $answers[] = $answer;
        }

        return [$messages, $sources, array_values($toolResults), array_values($delegated), $answers];
    }

    /**
     * @param list<ToolCall>         $toolCalls
     * @param array<int, true>       $started   keyed by the object id of the tool call
     * @param array<int, ToolResult> $finished  keyed by the object id of the tool call
     *
     * @return array<int, ToolResult> keyed by the object id of the tool call
     */
    private function resultsOfCanceled(array $toolCalls, array $started, array $finished): array
    {
        $results = [];
        foreach ($toolCalls as $toolCall) {
            $id = spl_object_id($toolCall);
            if (isset($finished[$id])) {
                $results[$id] = $this->resultOf($toolCall, $finished[$id]);
            } elseif (!isset($started[$id])) {
                $results[$id] = new ToolResult($toolCall, 'The tool call was canceled and not executed.');
            } elseif (!$toolCall->isStarted()) {
                // an approved call stays open instead, to be rejected or fulfilled
                $results[$id] = new ToolResult($toolCall, 'The tool call was canceled while it was running, its outcome is unknown.');
            }
        }

        return $results;
    }

    /**
     * A toolbox can return a shared result, e.g. from a cache, but each call needs its own answer.
     */
    private function resultOf(ToolCall $toolCall, ToolResult $toolResult): ToolResult
    {
        return $toolResult->getToolCall() === $toolCall ? $toolResult : new ToolResult($toolCall, $toolResult->getResult(), $toolResult->getSources(), $toolResult->isError());
    }

    /**
     * @return array<string, Tool> keyed by tool name
     */
    private function definitions(): array
    {
        $definitions = [];
        foreach ($this->toolbox->getTools() as $tool) {
            $definitions[$tool->getName()] = $tool;
        }

        return $definitions;
    }

    /**
     * @param array<int, ToolCall> $replacements keyed by the object id of the tool call they replace
     */
    private function replaceToolCalls(MessageBag $messages, array $replacements): MessageBag
    {
        $message = $messages->getToolCallRound()?->getAssistantMessage();
        \assert(null !== $message);

        $toolCalls = array_map(static fn (ToolCall $toolCall): ToolCall => $replacements[spl_object_id($toolCall)] ?? $toolCall, $message->getToolCalls());

        return $messages->replace($message->getId(), $message->withToolCalls(...$toolCalls));
    }

    private function convert(ToolResult $toolResult, ToolCallRound $round): string
    {
        // a tool returning nothing still has to answer its call
        $event = new ToolResultConverted($toolResult, $this->resultConverter->convert($toolResult) ?? '', $round, $this->agentName);
        $this->eventDispatcher?->dispatch($event);

        return $event->getContent();
    }

    /**
     * @param list<ToolCall>         $toolCalls
     * @param array<int, true>       $started   receives the calls whose execution began, keyed by the object id of the tool call
     * @param array<int, ToolResult> $finished  receives the results as they arrive, keyed by the object id of the tool call
     *
     * @return \Generator<int, UpdateInterface, mixed, array<int, ToolResult>> keyed by the object id of the tool call
     */
    private function execute(array $toolCalls, ?Cancellation $cancellation, array &$started, array &$finished): \Generator
    {
        if ([] === $toolCalls) {
            return [];
        }

        $execute = function (ToolCall $toolCall) use ($cancellation, &$started, &$finished): ToolResult {
            if ($cancellation?->isRequested()) {
                throw new CancellationException($cancellation->getReason());
            }

            $started[spl_object_id($toolCall)] = true;

            return $finished[spl_object_id($toolCall)] = null === $cancellation
                ? $this->toolbox->execute($toolCall)
                : $cancellation->duringToolCall(fn (CancellationInterface $callCancellation): ToolResult => $this->toolbox->execute($toolCall, $callCancellation));
        };

        $isCanceled = static fn (): bool => $cancellation?->isRequested() ?? false;

        $toolResults = yield from $this->toolExecutor->execute(array_map(
            static fn (ToolCall $toolCall): ToolExecution => new ToolExecution($toolCall, $execute, $isCanceled),
            $toolCalls,
        ));

        // not keyed by id, since providers like Gemini before 3.0 leave the ids empty
        $results = [];
        foreach ($toolCalls as $i => $toolCall) {
            $results[spl_object_id($toolCall)] = $this->resultOf($toolCall, $toolResults[$i]);
        }

        return $results;
    }
}
