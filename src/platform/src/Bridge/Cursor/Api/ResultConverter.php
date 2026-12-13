<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor\Api;

use Symfony\AI\Platform\Bridge\Cursor\Cursor;
use Symfony\AI\Platform\Bridge\Cursor\TokenUsageExtractor as CliTokenUsageExtractor;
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
 * @author Gumbraise
 */
final class ResultConverter implements ResultConverterInterface
{
    public function supports(Model $model): bool
    {
        return $model instanceof Cursor;
    }

    /**
     * Supported options: "stream", and "wait_for_result" (true by default).
     *
     * A run keeps going a few seconds after the last word of the agent. With "wait_for_result" set to false, a stream
     * ends when the agent ends its turn instead, so that the answer is complete sooner. The run is not over then,
     * and its token usage is not reported.
     */
    public function convert(RawResultInterface $result, array $options = []): ResultInterface
    {
        if (!$result instanceof RawApiResult) {
            throw new RuntimeException(\sprintf('Expected a "%s", got "%s".', RawApiResult::class, $result::class));
        }

        if ($options['stream'] ?? false) {
            return new StreamResult($this->convertStream($result, (bool) ($options['wait_for_result'] ?? true)));
        }

        $data = $result->getData();

        $textResult = new TextResult($data['result']);
        $textResult->getMetadata()->add('session_id', $data['session_id']);

        return $textResult;
    }

    public function getTokenUsageExtractor(): TokenUsageExtractor
    {
        return new TokenUsageExtractor();
    }

    private function convertStream(RawApiResult $result, bool $waitForResult): \Generator
    {
        $thinking = null;
        $sentText = false;
        $completed = false;
        $turnEnded = false;

        foreach ($result->getDataStream() as $event) {
            // Without text, the answer is in the result of the run: the stream cannot end before it.
            if (!$waitForResult && $sentText && 'interaction_update' === $event['type'] && 'turn-ended' === ($event['update'] ?? null)) {
                if (null !== $thinking) {
                    yield new ThinkingComplete($thinking);
                }

                $turnEnded = true;

                break;
            }

            if ('thinking' === $event['type']) {
                if (null === $thinking) {
                    $thinking = '';
                    yield new ThinkingStart();
                }

                $thinking .= $event['text'] ?? '';
                yield new ThinkingDelta($event['text'] ?? '');

                continue;
            }

            // Other events, such as "interaction_update" or "status", can come in the middle of a thought.
            if (!\in_array($event['type'], ['assistant', 'tool_call', 'result'], true)) {
                continue;
            }

            if (null !== $thinking) {
                yield new ThinkingComplete($thinking);
                $thinking = null;
            }

            if ('assistant' === $event['type'] && '' !== ($event['text'] ?? '')) {
                $sentText = true;
                yield new TextDelta($event['text']);
            }

            if ('result' === $event['type']) {
                $completed = true;

                if (!$sentText && '' !== ($event['text'] ?? '')) {
                    yield new TextDelta($event['text']);
                }
            }
        }

        if (!$completed && !$turnEnded) {
            throw new IncompleteStreamException('The Cursor API stream ended before the result of the run.');
        }

        yield new MetadataDelta('session_id', $result->getSessionId());

        // The usage of a run that is still going is not final.
        if (!$turnEnded && [] !== $usage = $result->getUsage()) {
            yield CliTokenUsageExtractor::fromUsage($usage);
        }
    }
}
