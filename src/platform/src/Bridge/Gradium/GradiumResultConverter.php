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

use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\HttpStatusErrorHandlingTrait;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\BinaryDelta;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 */
final class GradiumResultConverter implements ResultConverterInterface
{
    use HttpStatusErrorHandlingTrait {
        extractErrorMessage as extractJsonErrorMessage;
    }

    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    public function supports(Model $model): bool
    {
        return $model instanceof Gradium;
    }

    public function convert(RawResultInterface $result, array $options = []): ResultInterface
    {
        if (!$result instanceof RawHttpResult) {
            throw new RuntimeException(\sprintf('Unsupported raw result of type "%s".', $result::class));
        }

        $response = $result->getObject();

        if (200 !== $response->getStatusCode()) {
            $this->throwOnHttpError($response);

            throw new RuntimeException($this->buildHttpErrorMessage($response));
        }

        $path = parse_url((string) $response->getInfo('url'), \PHP_URL_PATH);
        $stream = true === ($options['stream'] ?? false);

        return match (true) {
            \is_string($path) && str_ends_with($path, '/speech/tts') => $stream
                ? new StreamResult($this->streamAudio($response))
                : new BinaryResult($response->getContent(), $this->resolveAudioMimeType($response, $options)),
            \is_string($path) && str_ends_with($path, '/speech/asr') => $stream
                ? new StreamResult($this->streamTranscript($response))
                : new TextResult(implode(' ', iterator_to_array($this->readTranscript($response), false))),
            default => throw new RuntimeException(\sprintf('Unsupported Gradium endpoint "%s".', $path)),
        };
    }

    public function getTokenUsageExtractor(): ?TokenUsageExtractorInterface
    {
        return null;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveAudioMimeType(ResponseInterface $response, array $options): string
    {
        $contentType = $response->getHeaders(false)['content-type'][0] ?? null;
        if (\is_string($contentType) && str_starts_with($contentType, 'audio/')) {
            return $contentType;
        }

        $outputFormat = $options['output_format'] ?? 'wav';

        return match (true) {
            'opus' === $outputFormat => 'audio/ogg',
            \is_string($outputFormat) && str_starts_with($outputFormat, 'pcm') => 'audio/pcm',
            \in_array($outputFormat, ['ulaw_8000', 'mulaw_8000'], true) => 'audio/basic',
            'alaw_8000' === $outputFormat => 'audio/x-alaw-basic',
            default => 'audio/wav',
        };
    }

    /**
     * @return \Generator<int, BinaryDelta>
     */
    private function streamAudio(ResponseInterface $response): \Generator
    {
        foreach ($this->httpClient->stream($response) as $chunk) {
            $content = $chunk->getContent();
            if ('' !== $content) {
                yield new BinaryDelta($content);
            }
        }
    }

    /**
     * @return \Generator<int, TextDelta>
     */
    private function streamTranscript(ResponseInterface $response): \Generator
    {
        $separator = '';
        foreach ($this->readTranscript($response) as $text) {
            yield new TextDelta($separator.$text);
            $separator = ' ';
        }
    }

    /**
     * Reads the NDJSON messages of the speech-to-text endpoint and yields the transcribed segments.
     *
     * @return \Generator<int, string>
     */
    private function readTranscript(ResponseInterface $response): \Generator
    {
        $buffer = '';
        foreach ($this->httpClient->stream($response) as $chunk) {
            $buffer .= $chunk->getContent();

            if ($chunk->isLast()) {
                $buffer .= "\n";
            }

            while (false !== $position = strpos($buffer, "\n")) {
                $line = trim(substr($buffer, 0, $position));
                $buffer = substr($buffer, $position + 1);

                if ('' === $line) {
                    continue;
                }

                $message = json_decode($line, true);
                if (!\is_array($message)) {
                    throw new RuntimeException(\sprintf('Unexpected Gradium transcription message "%s".', $line));
                }

                if ('error' === ($message['type'] ?? null)) {
                    throw new RuntimeException(\sprintf('The Gradium API returned an error: "%s".', \is_string($message['message'] ?? null) ? $message['message'] : 'unknown error'));
                }

                if ('text' === ($message['type'] ?? null) && \is_string($message['text'] ?? null) && '' !== $message['text']) {
                    yield $message['text'];
                }
            }
        }
    }

    /**
     * Gradium answers pre-stream failures with a plain-text body, e.g. "error from server 1008: API key is revoked or expired".
     */
    private function extractErrorMessage(ResponseInterface $response): ?string
    {
        $message = $this->extractJsonErrorMessage($response);
        if (null !== $message) {
            return $message;
        }

        $content = trim($response->getContent(false));

        return '' === $content ? null : $content;
    }
}
