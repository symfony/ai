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
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolCallsExecuted
{
    private ResultInterface $result;

    /**
     * @param ToolResult[]   $toolResults      the results of the tool calls the round executed
     * @param list<ToolCall> $pendingToolCalls the suspended tool calls the execution waits for
     */
    public function __construct(
        private readonly array $toolResults,
        private readonly array $pendingToolCalls = [],
    ) {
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
