<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor;

use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\MetadataDelta;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingStart;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\ResultConverterInterface;

/**
 * Tool calls of the CLI agent are not exposed: they already ran inside the CLI,
 * and a Symfony AI agent would try to execute them again.
 *
 * @author Gumbraise
 */
final class ResultConverter implements ResultConverterInterface
{
    public function supports(Model $model): bool
    {
        return $model instanceof Cursor;
    }

    public function convert(RawResultInterface $result, array $options = []): ResultInterface
    {
        if ($options['stream'] ?? false) {
            return new StreamResult($this->convertStream($result));
        }

        $data = $result->getData();
        $this->assertResult($data);

        $textResult = new TextResult($data['result']);

        if (isset($data['session_id'])) {
            $textResult->getMetadata()->add('session_id', $data['session_id']);
        }

        return $textResult;
    }

    public function getTokenUsageExtractor(): TokenUsageExtractor
    {
        return new TokenUsageExtractor();
    }

    private function convertStream(RawResultInterface $result): \Generator
    {
        $thinking = null;
        $completed = false;

        foreach ($result->getDataStream() as $event) {
            $type = $event['type'] ?? null;

            if ('thinking' === $type && 'delta' === ($event['subtype'] ?? null)) {
                if (null === $thinking) {
                    $thinking = '';
                    yield new ThinkingStart();
                }

                $thinking .= $event['text'];
                yield new ThinkingDelta($event['text']);

                continue;
            }

            if (null !== $thinking) {
                yield new ThinkingComplete($thinking);
                $thinking = null;
            }

            // With partial output, only timestamped events without "model_call_id" are new text, others repeat it.
            if ('assistant' === $type && isset($event['timestamp_ms']) && !isset($event['model_call_id'])) {
                foreach ($event['message']['content'] ?? [] as $content) {
                    if ('text' === ($content['type'] ?? null)) {
                        yield new TextDelta($content['text']);
                    }
                }
            }

            if ('result' === $type) {
                $this->assertResult($event);
                $completed = true;

                if (isset($event['session_id'])) {
                    yield new MetadataDelta('session_id', $event['session_id']);
                }

                if (isset($event['usage'])) {
                    yield TokenUsageExtractor::fromUsage($event['usage']);
                }
            }
        }

        if (!$completed) {
            throw new IncompleteStreamException('The Cursor CLI stream ended before its result.');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertResult(array $data): void
    {
        if (true === ($data['is_error'] ?? false)) {
            throw new RuntimeException(\sprintf('Cursor CLI error: "%s"', $data['result'] ?? $data['subtype'] ?? 'unknown error'));
        }

        if (!\is_string($data['result'] ?? null)) {
            throw new RuntimeException('The Cursor CLI did not return any result.');
        }
    }
}
