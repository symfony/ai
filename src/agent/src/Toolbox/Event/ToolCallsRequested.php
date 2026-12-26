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

use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Dispatched by the agent before it executes the tool calls of a model round.
 *
 * The agent executes the requested tool calls and answers the rejected ones with their reason. A suspended call
 * ends the execution, which then waits for input. Approve, reject or fulfill the call in the conversation, then pass
 * the conversation to the next agent call.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolCallsRequested
{
    /**
     * @var list<ToolCall>
     */
    private array $toolCalls;

    /**
     * @param list<ToolCall>      $toolCalls
     * @param array<string, Tool> $definitions the registered tools, keyed by name
     * @param MessageBag          $messages    the conversation the model answered with the tool calls
     * @param string|null         $agentName   the name of the agent running the round
     */
    public function __construct(
        array $toolCalls,
        private readonly array $definitions,
        private readonly MessageBag $messages,
        private readonly ?string $agentName = null,
    ) {
        $this->toolCalls = $toolCalls;
    }

    /**
     * @return list<ToolCall> the tool calls of the round, in their current state
     */
    public function getToolCalls(): array
    {
        return $this->toolCalls;
    }

    /**
     * @return array<string, Tool> the registered tools, keyed by name
     */
    public function getDefinitions(): array
    {
        return $this->definitions;
    }

    /**
     * The definition of the called tool, null for a tool that is not registered.
     */
    public function getDefinition(ToolCall $toolCall): ?Tool
    {
        return $this->definitions[$toolCall->getName()] ?? null;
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
    public function suspend(ToolCall $toolCall, ?string $reason = null): void
    {
        $this->transition($toolCall, static fn (ToolCall $current): ToolCall => ToolCallState::Requested === $current->getState() ? $current->suspend($reason) : $current);
    }

    /**
     * Answers the tool call with the reason. The tool doesn't run.
     */
    public function reject(ToolCall $toolCall, ?string $reason = null): void
    {
        $this->transition($toolCall, static fn (ToolCall $current): ToolCall => ToolCallState::Rejected === $current->getState() ? $current : $current->reject($reason));
    }

    /**
     * @param \Closure(ToolCall): ToolCall $transition
     */
    private function transition(ToolCall $toolCall, \Closure $transition): void
    {
        // matched by identity first, since providers like Gemini before 3.0 leave the ids empty
        foreach ($this->toolCalls as $i => $current) {
            if ($current === $toolCall) {
                $this->toolCalls[$i] = $transition($current);

                return;
            }
        }

        foreach ($this->toolCalls as $i => $current) {
            if ('' !== $toolCall->getId() && $current->getId() === $toolCall->getId()) {
                $this->toolCalls[$i] = $transition($current);

                return;
            }
        }

        throw new InvalidArgumentException(\sprintf('The round has no tool call with id "%s".', $toolCall->getId()));
    }
}
