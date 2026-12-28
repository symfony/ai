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

use Symfony\AI\Agent\Exception\LogicException;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Message\ToolCallRound;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Dispatched by the agent after it handled the tool calls of a round, also when it resumed or suspended some of them.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolCallRoundExecuted
{
    private ResultInterface $result;

    /**
     * @param ToolResult[]   $toolResults      the results of the tool calls the round executed
     * @param ToolCallRound  $round            all tool calls of the round, with their state and answers
     * @param list<ToolCall> $pendingToolCalls the suspended tool calls the execution waits for
     * @param string|null    $agentName        the name of the agent running the round
     */
    public function __construct(
        private readonly array $toolResults,
        private readonly ToolCallRound $round,
        private readonly array $pendingToolCalls = [],
        private readonly ?string $agentName = null,
    ) {
    }

    public function getRound(): ToolCallRound
    {
        return $this->round;
    }

    public function getAgentName(): ?string
    {
        return $this->agentName;
    }

    public function hasResult(): bool
    {
        return isset($this->result);
    }

    /**
     * @throws LogicException if tool calls are suspended, since the execution has to wait for them
     */
    public function setResult(ResultInterface $result): void
    {
        if ([] !== $this->pendingToolCalls) {
            throw new LogicException('The result of a round cannot be replaced while tool calls of it are suspended.');
        }

        $this->result = $result;
    }

    public function getResult(): ResultInterface
    {
        return $this->result;
    }

    /**
     * @return ToolResult[]
     */
    public function getToolResults(): array
    {
        return $this->toolResults;
    }

    /**
     * @return list<ToolCall>
     */
    public function getPendingToolCalls(): array
    {
        return $this->pendingToolCalls;
    }
}
