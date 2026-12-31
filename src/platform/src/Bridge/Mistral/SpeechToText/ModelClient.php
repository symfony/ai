<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Mistral\SpeechToText;

use Symfony\AI\Platform\Bridge\Mistral\SpeechToText;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class ModelClient implements ModelClientInterface
{
    private readonly string $baseUrl;

    /**
     * @param string $baseUrl Base URL of a Mistral-compatible endpoint, with or without a trailing slash
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[\SensitiveParameter] private readonly string $apiKey,
        string $baseUrl = 'https://api.mistral.ai',
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function supports(Model $model): bool
    {
        return $model instanceof SpeechToText;
    }

    public function request(Model $model, array|string $payload, array $options = []): RawHttpResult
    {
        if (\is_string($payload)) {
            throw new InvalidArgumentException(\sprintf('Payload must be an array, but a string was given to "%s".', self::class));
        }

        /** @var array<string, mixed> $httpOptions */
        $httpOptions = $options[PlatformOptions::HTTP_OPTIONS] ?? [];
        unset($options[PlatformOptions::HTTP_OPTIONS]);

        $options = PlatformOptions::toProviderOptions($options, [PlatformOptions::LANGUAGE => 'language', PlatformOptions::TEMPERATURE => 'temperature']);

        if ($options['verbose'] ?? false) {
            $options['timestamp_granularities'] ??= 'segment';
        }
        unset($options['verbose']);

        $formData = $this->createFormData(array_merge($options, $payload, ['model' => $model->getName()]));

        return new RawHttpResult($this->httpClient->request('POST', $this->baseUrl.'/v1/audio/transcriptions', [
            'auth_bearer' => $this->apiKey,
            'headers' => $formData->getPreparedHeaders()->toArray(),
            'body' => $this->createBody($formData),
        ] + $httpOptions));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createFormData(array $values): FormDataPart
    {
        $fields = [];

        foreach ($values as $name => $value) {
            if (null === $value) {
                continue;
            }

            if (\is_resource($value)) {
                $fields[] = [$name => $this->createFilePart($value)];
            } elseif (\is_array($value) && 'speaker_references' !== $name) {
                // Mistral reads a list from one form field per item, "speaker_references" is the only map
                foreach ($value as $item) {
                    $fields[] = [$name => $this->stringify($name, $item)];
                }
            } else {
                $fields[] = [$name => $this->stringify($name, $value)];
            }
        }

        return new FormDataPart($fields);
    }

    /**
     * A generator can only be read once, which would keep a failed request from being retried.
     *
     * @return \IteratorAggregate<int, string>
     */
    private function createBody(FormDataPart $formData): \IteratorAggregate
    {
        return new class($formData) implements \IteratorAggregate {
            public function __construct(
                private readonly FormDataPart $formData,
            ) {
            }

            public function getIterator(): \Generator
            {
                yield from $this->formData->bodyToIterable();
            }
        };
    }

    /**
     * @param resource $file
     */
    private function createFilePart($file): DataPart
    {
        $path = stream_get_meta_data($file)['uri'] ?? '';
        $contentType = is_file($path) ? MimeTypes::getDefault()->guessMimeType($path) : null;

        return new DataPart($file, '' !== $path ? basename($path) : 'audio', $contentType ?? 'application/octet-stream');
    }

    /**
     * @return string|array<array-key, mixed>
     */
    private function stringify(string $name, mixed $value): string|array
    {
        if (\is_array($value)) {
            return array_map(fn (mixed $item): string|array => $this->stringify($name, $item), $value);
        }

        if (\is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }

        if (\is_scalar($value) || $value instanceof \Stringable) {
            return (string) $value;
        }

        throw new InvalidArgumentException(\sprintf('The speech-to-text option "%s" must be a scalar or an array of scalars, got "%s".', $name, get_debug_type($value)));
    }
}
