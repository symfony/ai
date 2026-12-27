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
 * The tool calls of an assistant message, together with the tool call messages answering them.
 *
 * An answer belongs to the first unanswered tool call with its id, so a reused id answers one call at a time.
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
        $answered = [];
        foreach ($answers as $answer) {
            foreach ($message->getToolCalls() as $position => $toolCall) {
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
     * @return list<ToolCall> all tool calls, answered or not, in the order of the message
     */
    public function getToolCalls(): array
    {
        return array_values($this->message->getToolCalls());
    }

    /**
     * @return list<ToolCall> the tool calls without an answer that have one of the given states, or all of them, in the order of the message
     */
    public function getOpenToolCalls(ToolCallState ...$states): array
    {
        $toolCalls = [];
        foreach ($this->getToolCalls() as $position => $toolCall) {
            if (!$this->isAnswered($position) && ([] === $states || \in_array($toolCall->getState(), $states, true))) {
                $toolCalls[] = $toolCall;
            }
        }

        return $toolCalls;
    }

    /**
     * @throws InvalidArgumentException if the message has no tool call at the position
     */
    public function isAnswered(int $position): bool
    {
        if (!isset($this->message->getToolCalls()[$position])) {
            throw new InvalidArgumentException(\sprintf('The message has no tool call at position %d.', $position));
        }

        return isset($this->answered[$position]);
    }
}
