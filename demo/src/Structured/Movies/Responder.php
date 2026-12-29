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
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\Stream\Delta\CommentaryDelta;
use Symfony\AI\Platform\Result\Stream\Delta\CommentaryStart;
use Symfony\AI\Platform\Result\Stream\Delta\PartialObjectDelta;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Answers with the commentary, the tool calls and the partially streamed {@see MovieAnswer}, or waits for the user to
 * approve the movies the agent adds to the {@see Watchlist}.
 *
 * @phpstan-type Step array{type: 'commentary', text: string}|array{type: 'tool', name: string, arguments: array<string, mixed>, rejected?: true}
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
        private readonly Watchlist $watchlist,
    ) {
    }

    public function respond(Turn $turn): MessageBag
    {
        $this->watchlist->open($turn->messages->getId());

        /** @var list<Step> $steps */
        $steps = [];

        // resumes after the user decided on the tool calls, with the steps before them
        if ([] !== $turn->messages->getOpenToolCalls(ToolCallState::Approved, ToolCallState::Rejected, ToolCallState::Fulfilled, ToolCallState::Started)) {
            $steps = $turn->messages->latestAs(Role::Assistant)->getMetadata()->get('steps', []);
        }

        $execution = $this->agent->call($turn->messages, ['stream' => true, 'response_format' => MovieAnswer::class]);

        foreach ($execution as $update) {
            if (!$update instanceof Progress) {
                continue;
            }

            $payload = $update->getPayload();

            if ($payload instanceof CommentaryStart) {
                $steps[] = ['type' => 'commentary', 'text' => ''];
                $turn->publish('step_added', ['step' => array_last($steps), 'index' => array_key_last($steps)]);
            }

            $last = array_key_last($steps);
            if ($payload instanceof CommentaryDelta && null !== $last && 'commentary' === $steps[$last]['type']) {
                $steps[$last]['text'] .= $payload->getCommentary();
                $turn->publish('step_updated', ['step' => $steps[$last], 'index' => $last]);
            }

            // an executed call starts as a step, a rejected one only shows up with its answer
            $rejected = $payload instanceof ToolCallMessage && $payload->getToolCall()->isRejected() ? $payload->getToolCall() : null;
            if ($payload instanceof ToolCall || null !== $rejected) {
                $toolCall = $rejected ?? $payload;

                $step = ['type' => 'tool', 'name' => $toolCall->getName(), 'arguments' => $toolCall->getArguments()];
                if (null !== $rejected) {
                    $step['rejected'] = true;
                }

                $steps[] = $step;
                $turn->publish('step_added', ['step' => $step, 'index' => array_key_last($steps)]);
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

        if ($execution->isSuspended()) {
            $messages = $execution->getMessages();
            $messages->latestAs(Role::Assistant)->getMetadata()->add('steps', $steps);

            return $messages;
        }

        if ([] !== array_filter($steps, static fn (array $step): bool => 'tool' === $step['type'] && 'add_to_watchlist' === $step['name'] && !isset($step['rejected']))) {
            $turn->publish('watchlist_updated', ['movies' => $this->watchlist->getMovies($turn->messages->getId())]);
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
