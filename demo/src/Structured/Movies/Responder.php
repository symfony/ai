<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Structured\Movies;

use App\Conversation\ResponderInterface;
use App\Conversation\Turn;
use App\Structured\Movies\Data\MovieAnswer;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Result\Stream\Delta\CommentaryDelta;
use Symfony\AI\Platform\Result\Stream\Delta\CommentaryStart;
use Symfony\AI\Platform\Result\Stream\Delta\PartialObjectDelta;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Answers with the commentary, the tool calls and the partially streamed {@see MovieAnswer}.
 *
 * @phpstan-type Step array{type: 'commentary', text: string}|array{type: 'tool', name: string, arguments: array<string, mixed>}
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsTaggedItem('movies')]
final class Responder implements ResponderInterface
{
    public function __construct(
        #[Autowire(service: 'ai.agent.movies')]
        private readonly AgentInterface $agent,
        private readonly Suggestions $suggestions,
    ) {
    }

    public function respond(Turn $turn): MessageBag
    {
        /** @var list<Step> $steps */
        $steps = [];

        $execution = $this->agent->call($turn->messages, ['stream' => true, 'response_format' => MovieAnswer::class]);

        foreach ($execution as $update) {
            if (!$update instanceof Progress) {
                continue;
            }

            $payload = $update->getPayload();

            if ($payload instanceof CommentaryStart) {
                $steps[] = ['type' => 'commentary', 'text' => ''];
                $turn->publish('step_added', ['step' => array_last($steps)]);
            }

            $last = array_key_last($steps);
            if ($payload instanceof CommentaryDelta && null !== $last && 'commentary' === $steps[$last]['type']) {
                $steps[$last]['text'] .= $payload->getCommentary();
                $turn->publish('step_updated', ['step' => $steps[$last]]);
            }

            if ($payload instanceof ToolCall) {
                $steps[] = ['type' => 'tool', 'name' => $payload->getName(), 'arguments' => $payload->getArguments()];
                $turn->publish('step_added', ['step' => array_last($steps)]);
            }

            if ($payload instanceof PartialObjectDelta) {
                $partial = $payload->getObject();
                \assert($partial instanceof MovieAnswer);

                $turn->publish('answer_updated', [
                    'answer' => $partial->answer ?? '',
                    'suggestions' => $this->suggestions->resolve($partial->movies),
                ]);
            }
        }

        $result = $execution->asObject(MovieAnswer::class);

        // the agent stored the answer as JSON, replacing it under its ID keeps the conversation readable
        $messages = $execution->getMessages();
        $answerId = $messages->latestAs(Role::Assistant)->getId();
        $response = Message::ofAssistant($result->answer)->withId($answerId);
        $response->getMetadata()->add('movies', $result->movies);
        $response->getMetadata()->add('steps', $steps);

        return $messages->replace($answerId, $response);
    }
}
