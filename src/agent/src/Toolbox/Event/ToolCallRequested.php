<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Toolbox\Event;

use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallRound;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Dispatched by the agent for each tool call of a round, before it executes any of them.
 *
 * The agent executes a requested tool call and answers a rejected one with its reason. A suspended call ends the
 * execution, which then waits for input. Approve, reject or fulfill the call in the conversation, then pass the
 * conversation to the next agent call.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolCallRequested
{
    /**
     * @param array<string, Tool> $definitions the registered tools, keyed by name
     * @param ToolCallRound       $round       all tool calls of the round, with the decisions made so far
     * @param MessageBag          $messages    the conversation the model answered with the tool calls
     * @param string|null         $agentName   the name of the agent running the round
     */
    public function __construct(
        private ToolCall $toolCall,
        private readonly array $definitions,
        private ToolCallRound $round,
        private readonly MessageBag $messages,
        private readonly ?string $agentName = null,
    ) {
    }

    /**
     * The tool call in its current state.
     */
    public function getToolCall(): ToolCall
    {
        return $this->toolCall;
    }

    /**
     * The definition of the called tool, null for a tool that is not registered.
     */
    public function getDefinition(): ?Tool
    {
        return $this->definitions[$this->toolCall->getName()] ?? null;
    }

    /**
     * @return array<string, Tool> the registered tools, keyed by name
     */
    public function getDefinitions(): array
    {
        return $this->definitions;
    }

    /**
     * All tool calls of the round, with the decisions made so far, including the one on this tool call.
     */
    public function getRound(): ToolCallRound
    {
        return $this->round;
    }

    public function getMessages(): MessageBag
    {
        return $this->messages;
    }

    public function getAgentName(): ?string
    {
        return $this->agentName;
    }

    /**
     * Holds the tool call back until it gets approved, rejected or fulfilled. A rejected call stays rejected.
     */
    public function suspend(?string $reason = null): void
    {
        if (ToolCallState::Requested === $this->toolCall->getState()) {
            $this->decide($this->toolCall->suspend($reason));
        }
    }

    /**
     * Answers the tool call with the reason. The tool doesn't run.
     */
    public function reject(?string $reason = null): void
    {
        if (ToolCallState::Rejected !== $this->toolCall->getState()) {
            $this->decide($this->toolCall->reject($reason));
        }
    }

    private function decide(ToolCall $decided): void
    {
        $message = $this->round->getAssistantMessage();
        // matched by identity, since providers like Gemini before 3.0 leave the ids empty
        $toolCalls = \array_map(fn (ToolCall $toolCall): ToolCall => $toolCall === $this->toolCall ? $decided : $toolCall, $message->getToolCalls());

        $this->round = new ToolCallRound($message->withToolCalls(...$toolCalls));
        $this->toolCall = $decided;
    }
}
