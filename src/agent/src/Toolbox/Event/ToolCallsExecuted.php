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

use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ResultInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolCallsExecuted
{
    private ResultInterface $result;

    /**
     * @param ToolResult[] $toolResults
     */
    public function __construct(
        private readonly array $toolResults,
        private MessageBag $messages = new MessageBag(),
        private readonly string $agentName = 'agent',
    ) {
    }

    public function getAgentName(): string
    {
        return $this->agentName;
    }

    public function getMessages(): MessageBag
    {
        return $this->messages;
    }

    public function setMessages(MessageBag $messages): void
    {
        $this->messages = $messages;
    }

    public function hasResult(): bool
    {
        return isset($this->result);
    }

    public function setResult(ResultInterface $result): void
    {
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
}
