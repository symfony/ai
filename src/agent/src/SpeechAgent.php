<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent;

use Symfony\AI\Agent\Exception\MissingResultException;
use Symfony\AI\Agent\Execution\Cancellation;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Execution\PendingInjections;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result as ResultUpdate;
use Symfony\AI\Agent\Speech\SpeechConfiguration;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Message\Template;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 */
final class SpeechAgent implements AgentInterface
{
    /**
     * The audio input was transcribed; the payload is the transcript.
     */
    public const STAGE_TRANSCRIPTION = 'transcription';

    public function __construct(
        private readonly AgentInterface $agent,
        private readonly SpeechConfiguration $configuration,
        private readonly ?PlatformInterface $speechToTextPlatform = null,
        private readonly ?PlatformInterface $textToSpeechPlatform = null,
    ) {
    }

    public function call(string|MessageBag|UserMessage $input, array $options = []): ExecutionInterface
    {
        $cancellation = new Cancellation();
        $injections = new PendingInjections();

        return new Execution(function () use ($input, $options, $cancellation, $injections): \Generator {
            $messages = InputNormalizer::toMessageBag($input);

            if ($this->configuration->supportsSpeechToText() && $this->speechToTextPlatform instanceof PlatformInterface) {
                $messages = yield from $this->transcribe($messages, $options, $cancellation);
                if (null === $messages) {
                    return;
                }
            }

            $result = null;
            $agentMessages = null;
            foreach ($injections->forward($cancellation->forward($this->agent->call($messages, $options))) as $update) {
                if ($update instanceof ResultUpdate) {
                    $result = $update->getResult();
                    $agentMessages = $update->getMessages(...);

                    continue;
                }

                if ($update instanceof Progress) {
                    yield $update;
                }
            }

            if ($cancellation->isRequested()) {
                return;
            }

            if (!$result instanceof ResultInterface) {
                throw new MissingResultException(\sprintf('The agent "%s" finished without producing a result.', $this->agent->getName()));
            }

            // suspended tool calls wait for a decision, there is no answer to speak yet
            if ($this->hasToolCalls($result) || !$this->textToSpeechPlatform instanceof PlatformInterface || !$this->configuration->supportsTextToSpeech()) {
                yield new ResultUpdate($result, $agentMessages);

                return;
            }

            // Reasoning models answer with a multi part result, whose thinking parts must not be spoken
            $text = $result instanceof MultiPartResult ? $result->asText() : $result->getContent();

            $model = $this->configuration->getTextToSpeechModel();
            $speechResult = $this->textToSpeechPlatform->invoke(
                $model,
                $text,
                $this->configuration->getTextToSpeechOptions(),
            );
            $cancellation->activate($speechResult->getRawResult());

            try {
                yield new Progress(Progress::STAGE_MODEL_REQUEST, 'Invoking text-to-speech model.', $model);

                if ($cancellation->isRequested()) {
                    return;
                }

                $speechResult->getMetadata()->add('text', $text);

                // the messages keep the answer as text
                yield new ResultUpdate($speechResult->getResult(), $agentMessages);
            } finally {
                $cancellation->deactivate();
            }
        }, cancellation: $cancellation, injections: $injections);
    }

    public function getInstructions(): \Stringable|TranslatableInterface|string|File|Template|null
    {
        if (!\is_callable([$this->agent, 'getInstructions'])) {
            return null;
        }

        return $this->agent->getInstructions();
    }

    public function getName(): string
    {
        return $this->agent->getName();
    }

    private function hasToolCalls(ResultInterface $result): bool
    {
        foreach ($result instanceof MultiPartResult ? $result->getContent() : [$result] as $part) {
            if ($part instanceof ToolCallResult) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return \Generator<int, Progress, mixed, MessageBag|null>
     */
    private function transcribe(MessageBag $messages, array $options, Cancellation $cancellation): \Generator
    {
        try {
            $latestUserMessage = $messages->latestAs(Role::User);
        } catch (InvalidArgumentException) {
            return $messages;
        }

        if (!$latestUserMessage->hasAudioContent()) {
            return $messages;
        }

        $audio = $latestUserMessage->getAudioContent();

        $model = $this->configuration->getSpeechToTextModel();
        $result = $this->speechToTextPlatform->invoke(
            $model,
            $audio,
            [
                ...$this->configuration->getSpeechToTextOptions(),
                ...$options,
            ],
        );
        $cancellation->activate($result->getRawResult());

        try {
            yield new Progress(Progress::STAGE_MODEL_REQUEST, 'Invoking speech-to-text model.', $model);

            if ($cancellation->isRequested()) {
                return null;
            }

            $transcript = $result->asText();
        } finally {
            $cancellation->deactivate();
        }

        yield new Progress(self::STAGE_TRANSCRIPTION, 'Transcribed the audio input.', $transcript);

        return $cancellation->isRequested() ? null : $messages->replace($latestUserMessage->getId(), Message::ofUser(new Text($transcript)));
    }
}
