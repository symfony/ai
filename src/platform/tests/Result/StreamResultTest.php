<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Result;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Result\Stream\AbstractStreamListener;
use Symfony\AI\Platform\Result\Stream\CompleteEvent;
use Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\DeltaEvent;
use Symfony\AI\Platform\Result\Stream\ErrorEvent;
use Symfony\AI\Platform\Result\Stream\ListenerInterface;
use Symfony\AI\Platform\Result\StreamResult;

final class StreamResultTest extends TestCase
{
    public function testGetContent()
    {
        $generator = (static function () {
            yield new TextDelta('data1');
            yield new TextDelta('data2');
        })();

        $result = new StreamResult($generator);
        $this->assertInstanceOf(\Generator::class, $result->getContent());

        $content = iterator_to_array($result->getContent());

        $this->assertCount(2, $content);
        $this->assertInstanceOf(TextDelta::class, $content[0]);
        $this->assertSame('data1', $content[0]->getText());
        $this->assertInstanceOf(TextDelta::class, $content[1]);
        $this->assertSame('data2', $content[1]->getText());
    }

    public function testGetAssistantMessageReturnsTheDrainedTurn()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('Hello ');
            yield new ThinkingComplete('Pondering.', 'sig-abc');
            yield new TextDelta('World');
        })());

        iterator_to_array($result->getContent());

        $this->assertEquals(
            [new Text('Hello '), new Thinking('Pondering.', 'sig-abc'), new Text('World')],
            $result->getAssistantMessage()->getContent(),
        );
    }

    public function testGetAssistantMessageDrainsAStreamNobodyRead()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('Never ');
            yield new TextDelta('iterated');
        })());

        $this->assertSame('Never iterated', $result->getAssistantMessage()->asText());
    }

    public function testOfAssistantAcceptsAStreamedResultLikeABufferedOne()
    {
        $result = new StreamResult((static function () {
            yield new ThinkingComplete('Pondering.', 'sig-abc');
            yield new TextDelta('The answer is 42.');
        })());

        $message = Message::ofAssistant($result);

        $this->assertEquals(
            [new Thinking('Pondering.', 'sig-abc'), new Text('The answer is 42.')],
            $message->getContent(),
        );
    }

    public function testGetAssistantMessageDrainsAStreamAbandonedMidIteration()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('one ');
            yield new TextDelta('two ');
            yield new TextDelta('three');
        })());

        $stream = $result->getContent();
        foreach ($stream as $delta) {
            break;
        }

        $this->assertSame('one two three', $result->getAssistantMessage()->asText());
        $this->assertSame('one two three', Message::ofAssistant($result)->asText());
    }

    public function testGetAssistantMessageReturnsThePartialTurnOfADiscardedStream()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('one ');
            yield new TextDelta('two ');
        })());

        // nothing holds the generator once the loop drops it, and a fresh one would re-read the
        // delta this one stopped on
        foreach ($result->getContent() as $delta) {
            break;
        }

        $this->assertSame('one ', $result->getAssistantMessage()->asText());
    }

    public function testGetAssistantMessageReturnsThePartialTurnAfterTheStreamThrew()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('one ');
            yield new TextDelta('two ');

            throw new \RuntimeException('upstream failed');
        })());

        try {
            iterator_to_array($result->getContent());
            $this->fail('the stream was expected to throw');
        } catch (\RuntimeException) {
        }

        // a stream that threw cannot be resumed
        $this->assertSame('one two ', $result->getAssistantMessage()->asText());
    }

    public function testADeltaRewrittenInPlaceDoesNotDiscardTheTurn()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('My number is ');
            yield new TextDelta('555-0100');
            yield new TextDelta(', call me.');
        })());

        // a rewrite leaves the rest of the collected turn intact
        $result->addListener(new class extends AbstractStreamListener {
            public function onDelta(DeltaEvent $event): void
            {
                $delta = $event->getDelta();

                if ($delta instanceof TextDelta && str_contains($delta->getText(), '555')) {
                    $event->setDelta(new TextDelta('[redacted]'));
                }
            }
        });

        iterator_to_array($result->getContent());

        $this->assertSame('My number is [redacted], call me.', $result->getAssistantMessage()->asText());
    }

    public function testADeltaReplacedByAStreamOfItsOwnDoesNotDiscardTheTurn()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('{"name":');
            yield new TextDelta('"Berlin"}');
        })());

        // what PartialObjectStreamListener does: the original delta is re-yielded alongside a snapshot
        $result->addListener(new class extends AbstractStreamListener {
            public function onDelta(DeltaEvent $event): void
            {
                $delta = $event->getDelta();

                $event->setDelta((static function () use ($delta) {
                    yield $delta;
                })());
            }
        });

        iterator_to_array($result->getContent(), false);

        $this->assertSame('{"name":"Berlin"}', $result->getAssistantMessage()->asText());
    }

    public function testAListenerReadsTheTurnFromInsideTheStream()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('Collected');
        })());

        $listener = new class extends AbstractStreamListener {
            public ?string $seen = null;

            public function onComplete(CompleteEvent $event): void
            {
                // runs inside the generator, so reading the turn must not resume it
                $this->seen = $event->getResult()->getAssistantMessage()->asText();
            }
        };
        $result->addListener($listener);

        iterator_to_array($result->getContent());

        $this->assertSame('Collected', $listener->seen);
    }

    public function testGetDelta()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('chunk1');
            yield new TextDelta('chunk2');
        })());

        /** @var \ArrayObject<int, DeltaInterface> $captured */
        $captured = new \ArrayObject();
        $result->addListener(new class($captured) extends AbstractStreamListener {
            /** @param \ArrayObject<int, DeltaInterface> $captured */
            public function __construct(private \ArrayObject $captured)
            {
            }

            public function onDelta(DeltaEvent $event): void
            {
                $this->captured->append($event->getDelta());
            }
        });

        iterator_to_array($result->getContent());

        $capturedDeltas = $captured->getArrayCopy();

        $this->assertCount(2, $capturedDeltas);
        $this->assertInstanceOf(TextDelta::class, $capturedDeltas[0]);
        $this->assertSame('chunk1', $capturedDeltas[0]->getText());
        $this->assertInstanceOf(TextDelta::class, $capturedDeltas[1]);
        $this->assertSame('chunk2', $capturedDeltas[1]->getText());
    }

    public function testListenerCanAddMetadataDuringStreaming()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('chunk1');
            yield new TextDelta('chunk2');
        })());

        // Listener that adds metadata when it sees a specific delta
        $result->addListener(new class extends AbstractStreamListener {
            public function onDelta(DeltaEvent $event): void
            {
                $delta = $event->getDelta();
                if ($delta instanceof TextDelta && 'chunk2' === $delta->getText()) {
                    $event->getResult()->getMetadata()->add('seen_chunk2', true);
                }
            }
        });

        // Before consumption, metadata is empty
        $this->assertFalse($result->getMetadata()->has('seen_chunk2'));

        iterator_to_array($result->getContent());

        // After consumption, metadata is populated
        $this->assertTrue($result->getMetadata()->has('seen_chunk2'));
    }

    public function testListenerIsNotifiedOnErrorNotOnCompleteWhenStreamThrows()
    {
        $exception = new \RuntimeException('stream failed mid-flight');

        $result = new StreamResult((static function () use ($exception): \Generator {
            yield new TextDelta('chunk1');

            throw $exception;
        })());

        $listener = new class extends AbstractStreamListener {
            public ?\Throwable $error = null;
            public bool $completed = false;

            public function onComplete(CompleteEvent $event): void
            {
                $this->completed = true;
            }

            public function onError(ErrorEvent $event): void
            {
                $this->error = $event->getError();
            }
        };
        $result->addListener($listener);

        $caught = null;
        try {
            iterator_to_array($result->getContent());
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        $this->assertSame($exception, $caught);
        $this->assertSame($exception, $listener->error);
        $this->assertFalse($listener->completed);
    }

    public function testFailingErrorListenerDoesNotHideTheStreamErrorOrSkipOtherListeners()
    {
        $exception = new \RuntimeException('Stream interrupted.');
        $result = new StreamResult((static function () use ($exception): \Generator {
            yield new TextDelta('partial');

            throw $exception;
        })());

        $first = $this->createStub(ListenerInterface::class);
        $first->method('onError')->willThrowException(new \RuntimeException('Listener failed.'));
        $result->addListener($first);

        $next = $this->createMock(ListenerInterface::class);
        $next->expects($this->once())->method('onError');
        $result->addListener($next);

        $caught = null;
        try {
            iterator_to_array($result->getContent());
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        $this->assertSame($exception, $caught);
        $this->assertSame([], iterator_to_array($result->getContent()));
    }

    public function testAListenerThatFailsToCompleteDoesNotKeepTheOthersFromCompleting()
    {
        $exception = new \RuntimeException('Cannot json decode the streamed content.');

        $failing = new class($exception) extends AbstractStreamListener {
            public function __construct(private \RuntimeException $exception)
            {
            }

            public function onComplete(CompleteEvent $event): void
            {
                throw $this->exception;
            }
        };
        $next = new class extends AbstractStreamListener {
            public bool $completed = false;

            public function onComplete(CompleteEvent $event): void
            {
                $this->completed = true;
            }
        };
        $result = new StreamResult((static function (): \Generator {
            yield new TextDelta('{"name":');
        })(), [$failing, $next]);

        $caught = null;
        try {
            iterator_to_array($result->getContent(), false);
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        $this->assertSame($exception, $caught);
        $this->assertTrue($next->completed);
        $this->assertSame([], iterator_to_array($result->getContent(), false));
        $this->assertSame('{"name":', $result->getAssistantMessage()->asText());
    }

    public function testErrorListenerReadsMetadataMergedBeforeTheThrow()
    {
        $result = new StreamResult((static function (): \Generator {
            yield new TextDelta('chunk1');

            throw new \RuntimeException('truncated at the output token ceiling');
        })());

        $result->addListener(new class extends AbstractStreamListener {
            public function onDelta(DeltaEvent $event): void
            {
                $event->getResult()->getMetadata()->add('token_usage', true);
            }
        });

        $listener = new class extends AbstractStreamListener {
            public bool $sawUsageAtError = false;

            public function onError(ErrorEvent $event): void
            {
                $this->sawUsageAtError = $event->getResult()->getMetadata()->has('token_usage');
            }
        };
        $result->addListener($listener);

        try {
            iterator_to_array($result->getContent());
        } catch (\RuntimeException) {
        }

        $this->assertTrue($listener->sawUsageAtError);
    }

    public function testAListenerEmitsDeltasAroundTheOneItIsHandling()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('b');
            yield new TextDelta('d');
        })());

        $before = self::recordingListener();
        $after = self::recordingListener();

        $result->addListener($before);
        $result->addListener(self::surroundingListener('a', 'c'));
        $result->addListener($after);

        $expected = [new TextDelta('a'), new TextDelta('b'), new TextDelta('c'), new TextDelta('d')];

        $this->assertEquals($expected, iterator_to_array($result->getContent(), false));
        $this->assertEquals($expected, $after->deltas);
        $this->assertEquals([new TextDelta('b'), new TextDelta('d')], $before->deltas);
        $this->assertEquals([new Text('abcd')], $result->getAssistantMessage()->getContent());
    }

    public function testDeltasEmittedByALaterListenerSitCloserToTheDelta()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('b');
        })());

        $result->addListener(self::surroundingListener('a', 'c'));
        $result->addListener(self::surroundingListener('(', ')'));

        $this->assertSame('a(b)c', implode('', array_map(
            static fn (DeltaInterface $delta): string => $delta instanceof TextDelta ? $delta->getText() : '',
            iterator_to_array($result->getContent(), false),
        )));
    }

    public function testASkippedDeltaStillEmitsTheDeltasAroundIt()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('Hello World');
        })());

        $result->addListener(new class extends AbstractStreamListener {
            public function onDelta(DeltaEvent $event): void
            {
                $event->skipDelta();
                $event->append(new TextDelta('Hello '), new TextDelta('World'));
            }
        });
        $after = self::recordingListener();
        $result->addListener($after);

        $expected = [new TextDelta('Hello '), new TextDelta('World')];

        $this->assertEquals($expected, iterator_to_array($result->getContent(), false));
        $this->assertEquals($expected, \array_slice($after->deltas, 1));
    }

    public function testAListenerEmitsTrailingDeltasWhenTheStreamCompletes()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('Hello');
        })());

        $before = self::recordingListener();
        $after = self::recordingListener();

        $result->addListener($before);
        $result->addListener(new class extends AbstractStreamListener {
            public function onComplete(CompleteEvent $event): void
            {
                $event->append(new TextDelta(' World'));
            }
        });
        $result->addListener($after);

        $expected = [new TextDelta('Hello'), new TextDelta(' World')];

        $this->assertEquals($expected, iterator_to_array($result->getContent(), false));
        $this->assertEquals($expected, $after->deltas);
        $this->assertSame(2, $after->deltasSeenAtCompletion);
        $this->assertEquals([new TextDelta('Hello')], $before->deltas);
        $this->assertEquals([new Text('Hello World')], $result->getAssistantMessage()->getContent());
    }

    public function testTrailingDeltasOfAStreamNobodyReadAreDrainedIntoTheTurn()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('Hello');
        })());

        $result->addListener(new class extends AbstractStreamListener {
            public function onComplete(CompleteEvent $event): void
            {
                $event->append(new TextDelta(' World'));
            }
        });

        $this->assertEquals([new Text('Hello World')], $result->getAssistantMessage()->getContent());
    }

    public function testDeltasAppendedByTwoListenersKeepTheirOrder()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('a');
        })());

        $result->addListener(self::emittingListener([], ['d', 'e'], []));
        $result->addListener(new class extends AbstractStreamListener {
            public function onDelta(DeltaEvent $event): void
            {
                $delta = $event->getDelta();

                if ($delta instanceof TextDelta && 'a' === $delta->getText()) {
                    $event->append(new TextDelta('b'), new TextDelta('c'));
                }
            }
        });

        $this->assertSame('abcde', self::text($result->getContent()));
    }

    public function testAnEmittedDeltaIsSurroundedByTheListenersAfterIt()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('b');
        })());

        $result->addListener(self::emittingListener(['a'], ['c'], []));
        $result->addListener(self::emittingListener(['<'], ['>'], []));

        $this->assertSame('<a><b><c>', self::text($result->getContent()));
    }

    public function testDeltasAreEmittedAroundAReplacingGenerator()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('ignored');
        })());

        $result->addListener(new class extends AbstractStreamListener {
            public function onDelta(DeltaEvent $event): void
            {
                $event->prepend(new TextDelta('a'));
                $event->setDelta((static function () {
                    yield new TextDelta('b');
                    yield new TextDelta('c');
                })());
                $event->append(new TextDelta('d'));
            }
        });

        $this->assertSame('abcd', self::text($result->getContent()));
        $this->assertEquals([new Text('abcd')], $result->getAssistantMessage()->getContent());
    }

    public function testTrailingDeltasOfAListenerFailingOnCompleteAreDropped()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('Hello');
        })());

        $result->addListener(new class extends AbstractStreamListener {
            public function onComplete(CompleteEvent $event): void
            {
                $event->append(new TextDelta(' World'));

                throw new RuntimeException('boom');
            }
        });
        $after = self::recordingListener();
        $result->addListener($after);

        $deltas = [];

        try {
            foreach ($result->getContent() as $delta) {
                $deltas[] = $delta;
            }
            $this->fail('The failure of the listener was not rethrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertEquals([new TextDelta('Hello')], $deltas);
        $this->assertTrue($after->completed);
        $this->assertFalse($after->failed);
    }

    public function testAListenerFailingOnATrailingDeltaFailsTheCompletion()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('Hello');
        })());

        $before = self::recordingListener();
        $after = self::recordingListener();

        $result->addListener($before);
        $result->addListener(self::emittingListener([], [], [' World', '!']));
        $result->addListener(new class extends AbstractStreamListener {
            public function onDelta(DeltaEvent $event): void
            {
                $delta = $event->getDelta();

                if ($delta instanceof TextDelta && ' World' === $delta->getText()) {
                    throw new RuntimeException('boom');
                }
            }
        });
        $result->addListener($after);

        try {
            iterator_to_array($result->getContent(), false);
            $this->fail('The failure of the listener was not rethrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertTrue($before->completed);
        $this->assertTrue($after->completed);
        $this->assertFalse($before->failed);
        $this->assertFalse($after->failed);
        $this->assertEquals([new Text('Hello')], $result->getAssistantMessage()->getContent());
    }

    public function testAStreamAbandonedOnATrailingDeltaCompletesWhenReadAgain()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('Hello');
        })());

        $before = self::recordingListener();
        $after = self::recordingListener();

        $result->addListener($before);
        $result->addListener(self::emittingListener([], [], [' World', '!']));
        $result->addListener($after);

        foreach ($result->getContent() as $delta) {
            if ($delta instanceof TextDelta && ' World' === $delta->getText()) {
                break;
            }
        }

        $this->assertTrue($before->completed);
        $this->assertFalse($after->completed);

        $this->assertSame('!', self::text($result->getContent()));
        $this->assertTrue($after->completed);
        $this->assertFalse($before->failed);
        $this->assertFalse($after->failed);
        $this->assertEquals([new Text('Hello World!')], $result->getAssistantMessage()->getContent());
    }

    public function testAStreamAbandonedOnATrailingDeltaIsDrainedIntoTheTurn()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('Hello');
        })());

        $after = self::recordingListener();

        $result->addListener(self::emittingListener([], [], [' World', '!']));
        $result->addListener($after);

        foreach ($result->getContent() as $delta) {
            if ($delta instanceof TextDelta && ' World' === $delta->getText()) {
                break;
            }
        }

        $this->assertEquals([new Text('Hello World!')], $result->getAssistantMessage()->getContent());
        $this->assertTrue($after->completed);
    }

    public function testAReadSuspendedOnATrailingDeltaEndsWhenAnotherReadFinishedTheStream()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('a');
        })());
        $result->addListener(new class extends AbstractStreamListener {
            public function onComplete(CompleteEvent $event): void
            {
                $event->append(new TextDelta('b'), new TextDelta('c'));
            }
        });

        $first = $result->getContent();
        $first->current();
        $first->next();
        $this->assertEquals(new TextDelta('b'), $first->current());

        $this->assertEquals([new TextDelta('c')], iterator_to_array($result->getContent(), false));

        $first->next();

        $this->assertFalse($first->valid());
        $this->assertEquals([new Text('abc')], $result->getAssistantMessage()->getContent());
    }

    public function testAStreamAbandonedOnATrailingDeltaKeepsTheDeltasAroundIt()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('a');
        })());

        $result->addListener(self::emittingListener([], [], ['b', 'c']));
        $result->addListener(self::emittingListener(['<'], ['>'], []));

        $read = '';
        foreach ($result->getContent() as $delta) {
            $read .= $delta instanceof TextDelta ? $delta->getText() : '';

            if ('<a><b' === $read) {
                break;
            }
        }

        $this->assertSame('><c>', self::text($result->getContent()));
        $this->assertEquals([new Text('<a><b><c>')], $result->getAssistantMessage()->getContent());
    }

    public function testAStreamAbandonedOnATrailingDeltaKeepsTheMetadataOfCompletedListeners()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('Hello');
        })());

        $result->addListener(new class extends AbstractStreamListener {
            public function onComplete(CompleteEvent $event): void
            {
                $event->getMetadata()->add('completed', true);
            }
        });
        $result->addListener(self::emittingListener([], [], [' World', '!']));

        foreach ($result->getContent() as $delta) {
            if ($delta instanceof TextDelta && ' World' === $delta->getText()) {
                break;
            }
        }

        $this->assertSame('!', self::text($result->getContent()));
        $this->assertTrue($result->getMetadata()->get('completed'));
    }

    public function testAStreamAbandonedOnATrailingDeltaStillRethrowsTheFailureOfACompletedListener()
    {
        $result = new StreamResult((static function () {
            yield new TextDelta('Hello');
        })());

        $result->addListener(new class extends AbstractStreamListener {
            public function onComplete(CompleteEvent $event): void
            {
                throw new RuntimeException('boom');
            }
        });
        $result->addListener(self::emittingListener([], [], [' World', '!']));

        foreach ($result->getContent() as $delta) {
            if ($delta instanceof TextDelta && ' World' === $delta->getText()) {
                break;
            }
        }

        $deltas = [];

        try {
            foreach ($result->getContent() as $delta) {
                $deltas[] = $delta;
            }
            $this->fail('The failure of the listener was not rethrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertEquals([new TextDelta('!')], $deltas);
    }

    /**
     * @param \Generator<DeltaInterface> $stream
     */
    private static function text(\Generator $stream): string
    {
        return implode('', array_map(
            static fn (DeltaInterface $delta): string => $delta instanceof TextDelta ? $delta->getText() : '',
            iterator_to_array($stream, false),
        ));
    }

    /**
     * @param list<string> $prepend
     * @param list<string> $append
     * @param list<string> $trailing
     */
    private static function emittingListener(array $prepend, array $append, array $trailing): AbstractStreamListener
    {
        return new class($prepend, $append, $trailing) extends AbstractStreamListener {
            /**
             * @param list<string> $prepend
             * @param list<string> $append
             * @param list<string> $trailing
             */
            public function __construct(
                private readonly array $prepend,
                private readonly array $append,
                private readonly array $trailing,
            ) {
            }

            public function onDelta(DeltaEvent $event): void
            {
                $event->prepend(...array_map(static fn (string $text): TextDelta => new TextDelta($text), $this->prepend));
                $event->append(...array_map(static fn (string $text): TextDelta => new TextDelta($text), $this->append));
            }

            public function onComplete(CompleteEvent $event): void
            {
                $event->append(...array_map(static fn (string $text): TextDelta => new TextDelta($text), $this->trailing));
            }
        };
    }

    /**
     * @return AbstractStreamListener&object{deltas: list<DeltaInterface|\Generator<DeltaInterface>>, deltasSeenAtCompletion: ?int, completed: bool, failed: bool}
     */
    private static function recordingListener(): AbstractStreamListener
    {
        return new class extends AbstractStreamListener {
            /**
             * @var list<DeltaInterface|\Generator<DeltaInterface>>
             */
            public array $deltas = [];

            public ?int $deltasSeenAtCompletion = null;

            public bool $completed = false;

            public bool $failed = false;

            public function onDelta(DeltaEvent $event): void
            {
                $this->deltas[] = $event->getDelta();
            }

            public function onComplete(CompleteEvent $event): void
            {
                $this->deltasSeenAtCompletion = \count($this->deltas);
                $this->completed = true;
            }

            public function onError(ErrorEvent $event): void
            {
                $this->failed = true;
            }
        };
    }

    private static function surroundingListener(string $before, string $after): AbstractStreamListener
    {
        return new class($before, $after) extends AbstractStreamListener {
            public function __construct(
                private readonly string $before,
                private readonly string $after,
            ) {
            }

            public function onDelta(DeltaEvent $event): void
            {
                $delta = $event->getDelta();

                if ($delta instanceof TextDelta && 'b' === $delta->getText()) {
                    $event->prepend(new TextDelta($this->before));
                    $event->append(new TextDelta($this->after));
                }
            }
        };
    }
}
