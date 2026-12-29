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

/**
 * Dispatched by the agent before it handles the tool calls of a round, also when it resumes a suspended one.
 *
 * To decide on the tool calls, listen to {@see ToolCallRequested}.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolCallRoundStarting
{
    /**
     * @param MessageBag  $messages  the conversation, including the round
     * @param string|null $agentName the name of the agent running the round
     */
    public function __construct(
        private readonly ToolCallRound $round,
        private readonly MessageBag $messages,
        private readonly ?string $agentName = null,
    ) {
    }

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
}
