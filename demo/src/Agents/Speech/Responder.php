<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Agents\Speech;

use App\Audio\RecordingFactory;
use App\Conversation\ResponderInterface;
use App\Conversation\Turn;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\SpeechAgent;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Transcribes the recording, answers with the help of the subagents and reads the answer out loud.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsTaggedItem('speech')]
final class Responder implements ResponderInterface
{
    public function __construct(
        #[Autowire(service: 'ai.agent.speech')]
        private readonly AgentInterface $agent,
        private readonly RecordingFactory $recordingFactory,
    ) {
    }

    public function respond(Turn $turn): MessageBag
    {
        $question = $turn->messages->latestAs(Role::User);
        $recording = array_find($question->getContent(), static fn ($content): bool => $content instanceof Audio);
        \assert($recording instanceof Audio);

        try {
            // Whisper reads the recording from a file
            $messages = $turn->messages->replace($question->getId(), Message::ofUser($this->recordingFactory->toFile($recording))->withId($question->getId()));
            $toolCalls = [];
            $execution = $this->call($messages, $turn, $toolCalls);

            // there is no way to approve a call in a spoken conversation, e.g. to add a movie to the watchlist
            while ($execution->isSuspended()) {
                $messages = $execution->getMessages()->withDecidedToolCalls(static fn (ToolCall $toolCall): ToolCall => $toolCall->reject('This needs the approval of the user, which is not possible in a spoken conversation.'));
                $execution = $this->call($messages, $turn, $toolCalls);
            }

            $result = $execution->getResult();
        } finally {
            // The worker never terminates a kernel, which removes the recordings otherwise
            $this->recordingFactory->removeFiles();
        }

        if (!$result instanceof BinaryResult) {
            throw new \UnexpectedValueException(\sprintf('Expected speech, got "%s".', get_debug_type($result)));
        }

        // the transcript takes the id of the stored recording, so the conversation continues the stored one
        $messages = $execution->getMessages();
        $transcript = $messages->latestAs(Role::User);
        $messages = $messages->replace($transcript->getId(), $transcript->withId($question->getId()));
        $response = $messages->latestAs(Role::Assistant);
        $response->getMetadata()->add('speech', $result->toDataUri('audio/mpeg'));
        $response->getMetadata()->add('tool_calls', array_values(array_unique($toolCalls)));

        return $messages;
    }

    /**
     * @param list<string> $toolCalls the names of the called tools are added
     */
    private function call(MessageBag $messages, Turn $turn, array &$toolCalls): ExecutionInterface
    {
        $execution = $this->agent->call($messages);
        $transcribed = !$messages->latestAs(Role::User)->hasAudioContent();

        foreach ($execution as $update) {
            if (!$update instanceof Progress) {
                continue;
            }

            $payload = $update->getPayload();

            if (SpeechAgent::STAGE_TRANSCRIPTION === $update->getStage()) {
                $transcribed = true;
                $turn->publish('transcribed', ['transcript' => $payload]);
            }

            // The first model request is the one that transcribes the recording
            if ($transcribed && Progress::STAGE_MODEL_REQUEST === $update->getStage()) {
                $turn->publish('status_updated', ['status' => 'Looking for an answer ...']);
            }

            if ($payload instanceof ToolCall) {
                $toolCalls[] = $payload->getName();
                $turn->publish('status_updated', ['status' => \sprintf('Asking the "%s" subagent ...', $payload->getName())]);
            }
        }

        return $execution;
    }
}
