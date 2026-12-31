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
use Symfony\AI\Platform\Bridge\Mistral\SpeechToText\Result\Segment;
use Symfony\AI\Platform\Bridge\Mistral\SpeechToText\Result\Transcript;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\HttpStatusErrorHandlingTrait;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;

/**
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class ResultConverter implements ResultConverterInterface
{
    use HttpStatusErrorHandlingTrait;

    public function supports(Model $model): bool
    {
        return $model instanceof SpeechToText;
    }

    public function convert(RawResultInterface $result, array $options = []): ObjectResult|TextResult
    {
        $httpResponse = $result->getObject();

        $this->throwOnHttpError($httpResponse);

        if (200 !== $httpResponse->getStatusCode()) {
            throw new RuntimeException(\sprintf('Unexpected response code %d: "%s"', $httpResponse->getStatusCode(), $httpResponse->getContent(false)));
        }

        $data = $result->getData();

        if (!isset($data['text'])) {
            throw new RuntimeException('Response does not contain transcription text.');
        }

        $convertedResult = ($options[PlatformOptions::PROVIDER_OPTIONS]['verbose'] ?? false) ? new ObjectResult($this->createTranscript($data)) : new TextResult($data['text']);

        if (isset($data['usage'])) {
            $convertedResult->getMetadata()->add('usage', $data['usage']);
        }

        return $convertedResult;
    }

    public function getTokenUsageExtractor(): ?TokenUsageExtractorInterface
    {
        return null;
    }

    /**
     * @param array{
     *     text: string,
     *     language?: string|null,
     *     segments?: list<array{text: string, start?: float|null, end?: float|null, speaker_id?: string|null}>|null,
     * } $data
     */
    private function createTranscript(array $data): Transcript
    {
        return new Transcript(
            $data['text'],
            $data['language'] ?? null,
            array_map(static fn (array $segment): Segment => new Segment(
                $segment['start'] ?? null,
                $segment['end'] ?? null,
                $segment['text'],
                $segment['speaker_id'] ?? null,
            ), $data['segments'] ?? []),
        );
    }
}
