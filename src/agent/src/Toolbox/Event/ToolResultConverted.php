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
use Symfony\AI\Platform\Message\ToolCallRound;

/**
 * Dispatched by the agent for each executed, rejected or fulfilled tool call, before the message answering it joins
 * the conversation, so a listener can rewrite the content the model gets, e.g. to mark it as untrusted or to redact
 * it. A rejected or fulfilled tool call carries its reason or content as result.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolResultConverted
{
    /**
     * @param string        $content   the tool result, converted for the model
     * @param ToolCallRound $round     all tool calls of the round
     * @param string|null   $agentName the name of the agent running the round
     */
    public function __construct(
        private readonly ToolResult $toolResult,
        private string $content,
        private readonly ToolCallRound $round,
        private readonly ?string $agentName = null,
    ) {
    }

    public function getToolResult(): ToolResult
    {
        return $this->toolResult;
    }

    /**
     * The tool result, converted for the model.
     */
    public function getContent(): string
    {
        return $this->content;
    }

    public function setContent(string $content): void
    {
        $this->content = $content;
    }

    public function getRound(): ToolCallRound
    {
        return $this->round;
    }

    public function getAgentName(): ?string
    {
        return $this->agentName;
    }
}
