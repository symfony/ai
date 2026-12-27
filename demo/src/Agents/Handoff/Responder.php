<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Agents\Handoff;

use App\Conversation\ResponderInterface;
use App\Conversation\Turn;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\MultiAgent\Handoff\Decision;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Publishes which specialist takes over and why, followed by the answer of that specialist.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsTaggedItem('handoff')]
final class Responder implements ResponderInterface
{
    public function __construct(
        #[Autowire(service: 'ai.multi_agent.support')]
        private readonly AgentInterface $agent,
    ) {
    }

    public function respond(Turn $turn): MessageBag
    {
        $handoff = null;
        $text = '';

        $execution = $this->agent->call($turn->messages, ['stream' => true]);

        foreach ($execution as $update) {
            if (!$update instanceof Progress) {
                continue;
            }

            $payload = $update->getPayload();

            if ($payload instanceof Decision) {
                $handoff = [
                    'specialist' => Specialist::ofAgent($payload->getAgentName())->value,
                    'reasoning' => $payload->getReasoning(),
                ];
                $turn->publish('handed_off', ['handoff' => $handoff]);
            }

            if ($payload instanceof TextDelta) {
                $text .= $payload->getText();
                $turn->publish('answer_updated', ['answer' => $text]);
            }
        }

        $messages = $execution->getMessages();
        $messages->latestAs(Role::Assistant)->getMetadata()->add('handoff', $handoff);

        return $messages;
    }
}
