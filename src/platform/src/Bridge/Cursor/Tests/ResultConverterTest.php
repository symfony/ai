<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Cursor\ResultConverter;
use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\Stream\Delta\MetadataDelta;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

final class ResultConverterTest extends TestCase
{
    public function testConvertsTheResultEvent()
    {
        $result = (new ResultConverter())->convert(new InMemoryRawResult(['result' => 'Hello', 'session_id' => 'session-1']));

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertSame('Hello', $result->getContent());
        $this->assertSame('session-1', $result->getMetadata()->get('session_id'));
    }

    public function testStreamsEachTextOnce()
    {
        $deltas = $this->stream($this->fixture());

        $this->assertSame(['Let me ', 'look.', 'Done.'], array_values(array_map(
            static fn (TextDelta $delta): string => $delta->getText(),
            array_filter($deltas, static fn (object $delta): bool => $delta instanceof TextDelta),
        )));

        $thinking = array_values(array_filter($deltas, static fn (object $delta): bool => $delta instanceof ThinkingComplete));
        $this->assertSame('Hmm', $thinking[0]->getThinking());

        $this->assertCount(1, array_filter($deltas, static fn (object $delta): bool => $delta instanceof MetadataDelta));
        $this->assertCount(1, array_filter($deltas, static fn (object $delta): bool => $delta instanceof TokenUsage));
    }

    public function testRefusesAStreamWithoutResult()
    {
        $this->expectException(IncompleteStreamException::class);

        $this->stream(\array_slice($this->fixture(), 0, -1));
    }

    public function testReportsAnErrorResult()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('quota exceeded');

        (new ResultConverter())->convert(new InMemoryRawResult(['is_error' => true, 'result' => 'quota exceeded']));
    }

    /**
     * @param list<array<string, mixed>> $events
     *
     * @return list<object>
     */
    private function stream(array $events): array
    {
        $result = (new ResultConverter())->convert(new InMemoryRawResult(dataStream: $events), ['stream' => true]);
        $this->assertInstanceOf(StreamResult::class, $result);

        return iterator_to_array($result->getContent(), false);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fixture(): array
    {
        return array_map(
            static fn (string $line): array => json_decode($line, true, flags: \JSON_THROW_ON_ERROR),
            file(__DIR__.'/Fixtures/tool_use.jsonl', \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [],
        );
    }
}
