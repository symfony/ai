<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\ElevenLabs;

use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 */
final class ElevenLabsClient implements ModelClientInterface
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    public function supports(Model $model): bool
    {
        return $model instanceof ElevenLabs;
    }

    public function request(Model $model, array|string $payload, array $options = []): RawResultInterface
    {
        /** @var array<string, mixed> $httpOptions */
        $httpOptions = $options[PlatformOptions::HTTP_OPTIONS] ?? [];
        unset($options[PlatformOptions::HTTP_OPTIONS]);

        return match (true) {
            $model->supports(Capability::SPEECH_TO_TEXT) => $this->doSpeechToTextRequest($model, $payload, [
                ...PlatformOptions::toProviderOptions($model->getOptions(), [PlatformOptions::LANGUAGE => 'language_code', PlatformOptions::TEMPERATURE => 'temperature']),
                ...PlatformOptions::toProviderOptions($options, [PlatformOptions::LANGUAGE => 'language_code', PlatformOptions::TEMPERATURE => 'temperature']),
            ], $httpOptions),
            $model->supports(Capability::TEXT_TO_SPEECH) => $this->doTextToSpeechRequest(
                $model,
                $payload,
                PlatformOptions::toProviderOptions($model->getOptions(), [PlatformOptions::STREAM => 'stream', PlatformOptions::LANGUAGE => 'language_code']),
                PlatformOptions::toProviderOptions($options, [PlatformOptions::STREAM => 'stream', PlatformOptions::LANGUAGE => 'language_code']),
                $httpOptions,
            ),
            default => throw new InvalidArgumentException(\sprintf('The model "%s" does not support text-to-speech or speech-to-text, please check the model information.', $model->getName())),
        };
    }

    /**
     * @param array<string|int, mixed> $payload
     * @param array<string, mixed>     $options
     * @param array<string, mixed>     $httpOptions
     */
    private function doSpeechToTextRequest(Model $model, array|string $payload, array $options, array $httpOptions): RawHttpResult
    {
        if (!\is_array($payload)) {
            throw new InvalidArgumentException(\sprintf('Payload must be an array for speech-to-text request, got "%s".', \gettype($payload)));
        }

        if (!\array_key_exists('input_audio', $payload)) {
            throw new InvalidArgumentException('Input audio is required for speech-to-text request.');
        }

        if (!\is_array($payload['input_audio']) || !\is_resource($payload['input_audio']['file'] ?? null)) {
            throw new InvalidArgumentException('Input audio must be an array with a "file" resource for speech-to-text request, use an "Audio" created with "Audio::fromFile()".');
        }

        $file = $payload['input_audio']['file'];
        $metadata = stream_get_meta_data($file);
        $path = $metadata['uri'] ?? null;
        // Named and typed like HttpClient does for a stream in a multipart body
        $contentType = null !== $path && 'plainfile' === $metadata['wrapper_type'] ? MimeTypes::getDefault()->guessMimeType($path) : null;

        $fields = [
            ['file' => new DataPart($file, null !== $path ? basename($path) : null, $contentType ?? 'application/octet-stream')],
            ['model_id' => $model->getName()],
        ];

        foreach ($options as $key => $value) {
            if (null === $value) {
                continue;
            }

            // ElevenLabs reads a list of scalars, such as "keyterms", from one form field per item.
            if (\is_array($value) && array_is_list($value) && [] === array_filter($value, static fn (mixed $item): bool => !\is_scalar($item))) {
                foreach ($value as $item) {
                    $fields[] = [$key => $this->stringifySpeechToTextOption($key, $item)];
                }

                continue;
            }

            $fields[] = [$key => $this->stringifySpeechToTextOption($key, $value)];
        }

        $formData = new FormDataPart($fields);

        return new RawHttpResult($this->httpClient->request('POST', 'speech-to-text', [
            'headers' => $formData->getPreparedHeaders()->toArray(),
            'body' => $formData->bodyToIterable(),
        ] + $httpOptions));
    }

    /**
     * ElevenLabs expects the speech-to-text multipart fields to be sent as plain
     * strings: booleans as `true`/`false`, integers as their string representation
     * and array-shaped options (e.g. `additional_formats`) as a JSON-encoded string.
     */
    private function stringifySpeechToTextOption(int|string $key, mixed $value): string
    {
        if (\is_array($value)) {
            try {
                return json_encode($value, \JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new InvalidArgumentException(\sprintf('The speech-to-text option "%s" could not be JSON-encoded.', $key), 0, $e);
            }
        }

        if (\is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (\is_string($value)) {
            return $value;
        }

        if (\is_scalar($value)) {
            return (string) $value;
        }

        throw new InvalidArgumentException(\sprintf('The speech-to-text option "%s" must be a scalar or an array, got "%s".', $key, get_debug_type($value)));
    }

    /**
     * @param array<string|int, mixed> $payload
     * @param array<string, mixed>     $modelOptions
     * @param array<string, mixed>     $options
     * @param array<string, mixed>     $httpOptions
     */
    private function doTextToSpeechRequest(Model $model, array|string $payload, array $modelOptions, array $options, array $httpOptions): RawHttpResult
    {
        $options = [...$modelOptions, ...$options];

        if (!\array_key_exists('voice', $options)) {
            throw new InvalidArgumentException('The voice option is required.');
        }

        $text = \is_string($payload) ? $payload : ($payload['text'] ?? throw new InvalidArgumentException('The payload must contain a "text" key.'));

        $voice = $modelOptions['voice'] ?? $options['voice'] ?? throw new InvalidArgumentException('The voice option is required.');
        $stream = $options['stream'] ?? false;

        $url = $stream
            ? \sprintf('text-to-speech/%s/stream', $voice)
            : \sprintf('text-to-speech/%s', $voice);

        unset($options['voice'], $options['stream']);

        return new RawHttpResult($this->httpClient->request('POST', $url, [
            'json' => [
                'text' => $text,
                'model_id' => $model->getName(),
                ...$options,
            ],
        ] + $httpOptions));
    }
}
