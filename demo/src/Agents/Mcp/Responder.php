<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Agents\Mcp;

use App\Conversation\ResponderInterface;
use App\Conversation\Turn;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Answers and shows every call of a remote tool.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsTaggedItem('mcp')]
final class Responder implements ResponderInterface
{
    public function __construct(
        #[Autowire(service: 'ai.agent.mcp')]
        private readonly AgentInterface $agent,
    ) {
    }

    public function respond(Turn $turn): MessageBag
    {
        /** @var list<string> $toolCalls */
        $toolCalls = [];
        $text = '';

        $execution = $this->agent->call($turn->messages, ['stream' => true]);

        foreach ($execution as $update) {
            if (!$update instanceof Progress) {
                continue;
            }

            $payload = $update->getPayload();

            if ($payload instanceof ToolCall) {
                $toolCalls[] = $payload->getName();
                $turn->publish('tool_called', ['tool' => $payload->getName()]);
            }

            if ($payload instanceof TextDelta) {
                $text .= $payload->getText();
                $turn->publish('answer_updated', ['answer' => $text]);
            }
        }

        $messages = $execution->getMessages();
        $messages->latestAs(Role::Assistant)->getMetadata()->add('tool_calls', $toolCalls);

        return $messages;
    }
}
