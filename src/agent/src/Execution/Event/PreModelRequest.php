<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Execution\Event;

use Symfony\AI\Agent\Exception\LogicException;
use Symfony\AI\Platform\Message\MessageBag;

/**
 * Dispatched by the agent before every request to its model, at the start of a turn as well as after tool calls and
 * injected messages, so a listener can continue in a branch of the conversation, e.g. to compact it.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class PreModelRequest
{
    private ?MessageBag $branch = null;

    /**
     * @param MessageBag  $messages  the conversation as the model gets it, including the messages of input processors
     * @param string|null $agentName the agent that sends the request
     */
    public function __construct(
        private readonly MessageBag $messages,
        private readonly ?string $agentName = null,
    ) {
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
     * Continues the execution in a branch of the conversation, e.g. to replace older messages with a summary.
     *
     * The request consists of exactly the messages of the branch, so it needs the system message too. The last call
     * wins, so check {@see self::getBranch()} first if another listener may have continued in a branch already.
     *
     * @throws LogicException if the messages are no branch of the conversation
     */
    public function continueIn(MessageBag $branch): void
    {
        if (true !== $branch->getParent()?->getConversationId()->equals($this->messages->getId())) {
            throw new LogicException('The execution can only continue in a branch of its conversation, create it with "MessageBag::branch()".');
        }

        $this->branch = $branch;
    }

    public function getBranch(): ?MessageBag
    {
        return $this->branch;
    }
}
