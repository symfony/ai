<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Knowledge;

use App\Conversation\ResponderInterface;
use App\Conversation\Turn;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Result\Stream\Delta\CommentaryDelta;
use Symfony\AI\Platform\Result\Stream\Delta\CommentaryStart;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Researches the answer with the tools of the switched-on sources and shows every step.
 *
 * @phpstan-type Step array{type: 'commentary'|'tool', text: string, icon?: string}
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsTaggedItem('knowledge')]
final class Responder implements ResponderInterface
{
    public function __construct(
        #[Autowire(service: 'ai.agent.knowledge')]
        private readonly AgentInterface $agent,
    ) {
    }

    public function respond(Turn $turn): MessageBag
    {
        /** @var list<Step> $steps */
        $steps = [];
        $answer = '';

        $execution = $this->agent->call($turn->messages, ['stream' => true, 'tools' => $turn->options['tools'] ?? []]);

        foreach ($execution as $update) {
            if (!$update instanceof Progress) {
                continue;
            }

            $payload = $update->getPayload();

            if ($payload instanceof CommentaryStart) {
                $steps[] = ['type' => 'commentary', 'text' => ''];
                $turn->publish('step_added', ['step' => array_last($steps), 'index' => array_key_last($steps)]);
            }

            if ($payload instanceof CommentaryDelta && [] !== $steps) {
                $steps[array_key_last($steps)]['text'] .= $payload->getCommentary();
                $turn->publish('step_updated', ['step' => array_last($steps), 'index' => array_key_last($steps)]);
            }

            if ($payload instanceof ToolCall) {
                $source = Source::ofTool($payload->getName());
                $steps[] = ['type' => 'tool', 'text' => $this->describe($payload), 'icon' => $source?->getIcon() ?? 'clock'];
                $turn->publish('step_added', ['step' => array_last($steps), 'index' => array_key_last($steps)]);
            }

            if ($payload instanceof TextDelta) {
                $answer .= $payload->getText();
                $turn->publish('answer_updated', ['answer' => $answer]);
            }
        }

        $messages = $execution->getMessages();
        $messages->latestAs(Role::Assistant)->getMetadata()->add('steps', $steps);

        return $messages;
    }

    private function describe(ToolCall $toolCall): string
    {
        $arguments = $toolCall->getArguments();

        return match ($toolCall->getName()) {
            'similarity_search' => \sprintf('Searching the Symfony blog for "%s"', $arguments['searchTerm'] ?? ''),
            'wikipedia_search' => \sprintf('Searching Wikipedia for "%s"', $arguments['query'] ?? ''),
            'wikipedia_article' => \sprintf('Reading the article "%s"', $arguments['title'] ?? ''),
            'youtube_search' => \sprintf('Searching YouTube for "%s"', $arguments['query'] ?? ''),
            'youtube_transcript' => \sprintf('Reading the transcript of video %s', $arguments['videoId'] ?? ''),
            'document_read' => \sprintf('Reading the document %s', $arguments['url'] ?? ''),
            'clock' => 'Checking the date and time',
            default => \sprintf('Calling "%s"', $toolCall->getName()),
        };
    }
}
