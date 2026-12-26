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
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Toolbox\Event\ToolResultsConverted;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\ToolExecutorInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Handles the tool calls of a round by their state. It executes the requested and approved calls, answers the
 * rejected and fulfilled ones with their reason or content, and leaves the suspended ones unanswered.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @internal
 */
final class ToolCallRunner
{
    public function __construct(
        private readonly ?ToolExecutorInterface $toolExecutor,
        private readonly ToolResultConverter $resultConverter = new ToolResultConverter(),
        private readonly bool $includeSources = false,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {
    }

    /**
     * @param array<int, ToolCall> $toolCalls keyed by their position in the assistant message
     *
     * @return \Generator<int, UpdateInterface, mixed, array{MessageBag, SourceCollection, list<ToolResult>}> with the answers appended
     */
    public function run(MessageBag $messages, SourceCollection $sources, array $toolCalls): \Generator
    {
        $executable = array_values(array_filter($toolCalls, static fn (ToolCall $toolCall): bool => ToolCallState::Requested === $toolCall->getState() || ToolCallState::Approved === $toolCall->getState()));
        $toolResults = yield from $this->execute($executable);

        // answered in the order the model requested them
        $answered = [];
        foreach ($toolCalls as $position => $toolCall) {
            $toolResult = match ($toolCall->getState()) {
                ToolCallState::Rejected => new ToolResult($toolCall, $toolCall->getReason() ?? 'The tool call was rejected.'),
                ToolCallState::Fulfilled => new ToolResult($toolCall, $toolCall->getContent()),
                default => $toolResults[spl_object_id($toolCall)] ?? null,
            };

            if (null !== $toolResult) {
                $answered[$position] = $toolResult;
            }
        }

        $converted = $this->convert(array_values($answered));
        foreach ($answered as $position => $toolResult) {
            $toolCall = $toolResult->getToolCall();
            $answer = Message::ofToolCall($toolCall, $converted->getContent($toolResult))->withPosition($position);

            if (null !== $toolResult->getSources()) {
                $sources = $sources->merge($toolResult->getSources());

                // stored on the answer, so a resumed turn keeps the sources of its earlier rounds
                if ($this->includeSources) {
                    $answer->getMetadata()->add('sources', $toolResult->getSources());
                }
            }

            $messages = $messages->with($answer);

            $message = ToolCallState::Rejected === $toolCall->getState() || ToolCallState::Fulfilled === $toolCall->getState()
                ? \sprintf('Answered the %s tool call "%s".', $toolCall->getState()->value, $toolCall->getName())
                : \sprintf('Answered the tool call "%s".', $toolCall->getName());
            yield new Progress(Progress::STAGE_TOOL_RESULT, $message, $answer);
        }

        return [$messages, $sources, array_values($toolResults)];
    }

    /**
     * @param list<ToolResult> $toolResults
     */
    private function convert(array $toolResults): ToolResultsConverted
    {
        // a tool returning nothing still has to answer its call
        $contents = array_map(fn (ToolResult $toolResult): string => $this->resultConverter->convert($toolResult) ?? '', $toolResults);
        $converted = new ToolResultsConverted($toolResults, $contents);

        if ([] !== $toolResults) {
            $this->eventDispatcher?->dispatch($converted);
        }

        return $converted;
    }

    /**
     * @param list<ToolCall> $toolCalls
     *
     * @return \Generator<int, UpdateInterface, mixed, array<int, ToolResult>> keyed by the object id of the tool call
     */
    private function execute(array $toolCalls): \Generator
    {
        if ([] === $toolCalls) {
            return [];
        }

        if (null === $this->toolExecutor) {
            throw new InvalidArgumentException('Executing a tool call requires a toolbox.');
        }

        $toolResults = yield from $this->toolExecutor->execute($toolCalls);

        // not keyed by id, since providers like Gemini before 3.0 leave the ids empty
        $results = [];
        foreach ($toolCalls as $i => $toolCall) {
            $toolResult = $toolResults[$i];

            // a toolbox can return a shared result, e.g. from a cache, but each call needs its own answer
            if ($toolResult->getToolCall() !== $toolCall) {
                $toolResult = new ToolResult($toolCall, $toolResult->getResult(), $toolResult->getSources());
            }

            $results[spl_object_id($toolCall)] = $toolResult;
        }

        return $results;
    }
}
