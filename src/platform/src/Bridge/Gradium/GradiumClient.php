<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Gradium;

use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\JsonBodyEncodingTrait;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 */
final class GradiumClient implements ModelClientInterface
{
    use JsonBodyEncodingTrait;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    public function supports(Model $model): bool
    {
        return $model instanceof Gradium;
    }

    public function request(Model $model, array|string $payload, array $options = []): RawResultInterface
    {
        $stream = true === ($options['stream'] ?? false);
        unset($options['stream']);

        if (\is_array($payload) && \array_key_exists('input_audio', $payload)) {
            if (!$model->supports(Capability::SPEECH_TO_TEXT)) {
                throw new InvalidArgumentException(\sprintf('The model "%s" does not support speech-to-text.', $model->getName()));
            }

            return $this->doSpeechToText($model, $payload['input_audio'], $options, $stream);
        }

        if (!$model->supports(Capability::TEXT_TO_SPEECH)) {
            throw new InvalidArgumentException(\sprintf('The model "%s" does not support text-to-speech.', $model->getName()));
        }

        return $this->doTextToSpeech($model, $payload, $options, $stream);
    }

    /**
     * @param array<int|string, mixed>|string $payload
     * @param array<string, mixed>            $options
     */
    private function doTextToSpeech(Model $model, array|string $payload, array $options, bool $stream): RawHttpResult
    {
        $text = \is_string($payload) ? $payload : ($payload['text'] ?? null);
        if (!\is_string($text) || '' === $text) {
            throw new InvalidArgumentException('The text-to-speech payload must be a non-empty string or contain a non-empty "text" key.');
        }

        $voice = $options['voice'] ?? $options['voice_id'] ?? null;
        if (!\is_string($voice) || '' === $voice) {
            throw new InvalidArgumentException('The "voice" option is required for text-to-speech.');
        }

        unset($options['voice'], $options['voice_id'], $options['only_audio']);

        if (\is_array($options['json_config'] ?? null)) {
            $options['json_config'] = $this->encodeJsonBody($options['json_config']);
        }

        return new RawHttpResult($this->httpClient->request('POST', 'speech/tts', [
            'buffer' => !$stream,
            'headers' => [
                'Content-Type' => 'application/json',
            ],
            'body' => $this->encodeJsonBody([
                'output_format' => 'wav',
                ...$options,
                'text' => $text,
                'voice_id' => $voice,
                'model_name' => $model->getName(),
                'only_audio' => true,
            ]),
        ]));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function doSpeechToText(Model $model, mixed $audio, array $options, bool $stream): RawHttpResult
    {
        if (!\is_array($audio) || !\is_string($audio['format'] ?? null)) {
            throw new InvalidArgumentException('The speech-to-text payload must contain an "input_audio" entry with a "format" key.');
        }

        $jsonConfig = $options['json_config'] ?? [];
        if (\is_array($jsonConfig)) {
            // Gradium rejects transcriptions without a language, "any" lets it detect the language
            $jsonConfig = $this->encodeJsonBody(['language' => 'any', ...$jsonConfig]);
        }

        unset($options['json_config']);

        return new RawHttpResult($this->httpClient->request('POST', 'speech/asr', [
            'buffer' => !$stream,
            'query' => [
                ...$options,
                'model' => $model->getName(),
                'json_config' => $jsonConfig,
            ],
            'headers' => [
                'Content-Type' => match ($audio['format']) {
                    'audio/x-wav', 'audio/wave', 'audio/vnd.wave' => 'audio/wav',
                    default => $audio['format'],
                },
            ],
            'body' => $this->resolveAudioBody($audio),
        ]));
    }

    /**
     * @param array<int|string, mixed> $audio
     *
     * @return resource|string
     */
    private function resolveAudioBody(array $audio)
    {
        if (\is_string($audio['path'] ?? null) && is_readable($audio['path'])) {
            $resource = fopen($audio['path'], 'r');
            if (false !== $resource) {
                return $resource;
            }
        }

        $binary = \is_string($audio['data'] ?? null) ? base64_decode($audio['data'], true) : false;
        if (false === $binary || '' === $binary) {
            throw new InvalidArgumentException('The speech-to-text payload must contain a readable "input_audio.path" or a base64-encoded "input_audio.data".');
        }

        return $binary;
    }
}
