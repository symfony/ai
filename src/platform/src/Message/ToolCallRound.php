<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Message;

use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;

/**
 * The tool calls of an assistant message, each with its status from the tool call messages answering them.
 *
 * An answer with a position belongs to the tool call at that position, if the ids match. Any other answer belongs to
 * the first unanswered tool call with its id, so a reused id answers one call at a time.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolCallRound
{
    /**
     * @var array<int, true> the answered positions
     */
    private readonly array $answered;

    public function __construct(
        private readonly AssistantMessage $message,
        ToolCallMessage ...$answers,
    ) {
        $toolCalls = array_values($message->getToolCalls());
        $answered = [];
        $unlinked = [];
        foreach ($answers as $answer) {
            $position = $answer->getPosition();
            $toolCall = null !== $position ? $toolCalls[$position] ?? null : null;
            if (null !== $toolCall && !isset($answered[$position]) && $toolCall->getId() === $answer->getToolCall()->getId()) {
                $answered[$position] = true;
            } else {
                $unlinked[] = $answer;
            }
        }

        foreach ($unlinked as $answer) {
            foreach ($toolCalls as $position => $toolCall) {
                if (!isset($answered[$position]) && $toolCall->getId() === $answer->getToolCall()->getId()) {
                    $answered[$position] = true;

                    break;
                }
            }
        }

        $this->answered = $answered;
    }

    public function getAssistantMessage(): AssistantMessage
    {
        return $this->message;
    }

    /**
     * @return list<ToolCall> the tool calls with one of the given statuses, or all of them, in the order of the message
     */
    public function getToolCalls(ToolCallStatus ...$statuses): array
    {
        $toolCalls = [];
        foreach (array_values($this->message->getToolCalls()) as $position => $toolCall) {
            if ([] === $statuses || \in_array($this->getStatus($position), $statuses, true)) {
                $toolCalls[] = $toolCall;
            }
        }

        return $toolCalls;
    }

    /**
     * @throws InvalidArgumentException if the message has no tool call at the position
     */
    public function getStatus(int $position): ToolCallStatus
    {
        $toolCall = array_values($this->message->getToolCalls())[$position] ?? null;
        if (null === $toolCall) {
            throw new InvalidArgumentException(\sprintf('The message has no tool call at position %d.', $position));
        }

        if (isset($this->answered[$position])) {
            return ToolCallStatus::Answered;
        }

        if ($toolCall->isSuspended()) {
            return ToolCallStatus::AwaitingDecision;
        }

        if ($toolCall->isStarted()) {
            return ToolCallStatus::Unfinished;
        }

        if (ToolCallState::Requested === $toolCall->getState()) {
            return ToolCallStatus::Open;
        }

        return ToolCallStatus::Ready;
    }
}
