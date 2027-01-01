<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\CallerStack;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlainConverter;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\Stream\AbstractStreamListener;
use Symfony\AI\Platform\Result\Stream\CompleteEvent;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\DeltaEvent;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TraceablePlatform;
use Symfony\Component\Stopwatch\Stopwatch;

final class TraceablePlatformTest extends TestCase
{
    public function testResetClearsCallsAndResultCache()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);
        $result = new TextResult('Assistant response');

        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($result), $this->createStub(RawResultInterface::class)));

        $traceablePlatform->invoke('gpt-4o', 'Hello');
        $this->assertCount(1, $traceablePlatform->getCalls());
        $this->assertSame('gpt-4o', $traceablePlatform->getCalls()[0]['model']);
        $this->assertSame('Hello', $traceablePlatform->getCalls()[0]['input']);

        $oldCache = $traceablePlatform->getResultCache();

        $traceablePlatform->reset();

        $this->assertCount(0, $traceablePlatform->getCalls());
        $this->assertNotSame($oldCache, $traceablePlatform->getResultCache());
        $this->assertInstanceOf(\WeakMap::class, $traceablePlatform->getResultCache());
    }

    public function testResetDoesNotBreakStreamBeingConsumed()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);

        $stream = new StreamResult((static function () {
            yield new TextDelta('first ');
            yield new TextDelta('second');
        })());
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($stream), $this->createStub(RawResultInterface::class)));

        $generator = $traceablePlatform->invoke('gpt-4o', 'Hello', ['stream' => true])->asStream();
        $this->assertEquals(new TextDelta('first '), $generator->current());

        $traceablePlatform->reset();

        $generator->next();
        $this->assertEquals(new TextDelta('second'), $generator->current());

        $generator->next();
        $this->assertFalse($generator->valid());
        $this->assertCount(0, $traceablePlatform->getResultCache());
    }

    public function testAStreamKeepsItsListeners()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);

        $listener = new class extends AbstractStreamListener {
        };
        $stream = new StreamResult((static function () {
            yield new TextDelta('Hello');
        })(), [$listener]);
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($stream), $this->createStub(RawResultInterface::class)));

        $result = $traceablePlatform->invoke('gpt-4o', 'Hello', ['stream' => true])->getResult();

        $this->assertSame($stream, $result);
        $this->assertContains($listener, $result->getListeners());
    }

    public function testAStreamedCallCanGetAResultThatIsNotAStream()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $stopwatch = new Stopwatch();
        $traceablePlatform = new TraceablePlatform($platform, $stopwatch);

        $toolCalls = new ToolCallResult([new ToolCall('call_1', 'tool')]);
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($toolCalls), $this->createStub(RawResultInterface::class)));

        $this->assertSame($toolCalls, $traceablePlatform->invoke('gpt-4o', 'Hello', ['stream' => true])->getResult());
        $this->assertFalse($stopwatch->getEvent('ai.platform.invoke "gpt-4o"')->isStarted());
    }

    public function testTheTextOfAStreamIsRecordedWhenAListenerReplacesItsDeltas()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);

        $stream = new StreamResult((static function () {
            yield new TextDelta('Hello ');
            yield new TextDelta('World');
        })(), [new class extends AbstractStreamListener {
            public function onDelta(DeltaEvent $event): void
            {
                $delta = $event->getDelta();
                $event->setDelta((static function () use ($delta) {
                    yield $delta;
                })());
            }
        }]);
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($stream), $this->createStub(RawResultInterface::class)));

        $deferredResult = $traceablePlatform->invoke('gpt-4o', 'Hello', ['stream' => true]);
        iterator_to_array($deferredResult->asStream(), false);

        $this->assertSame('Hello World', $traceablePlatform->getResultCache()[$deferredResult->getResult()]);
    }

    public function testAFailingStreamStopsItsEventAndKeepsItsText()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $stopwatch = new Stopwatch();
        $traceablePlatform = new TraceablePlatform($platform, $stopwatch);

        $stream = new StreamResult((static function () {
            yield new TextDelta('Hello ');

            throw new RuntimeException('Connection lost.');
        })());
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($stream), $this->createStub(RawResultInterface::class)));

        $deferredResult = $traceablePlatform->invoke('gpt-4o', 'Hello', ['stream' => true]);
        try {
            iterator_to_array($deferredResult->asStream(), false);
            $this->fail('The stream should have failed.');
        } catch (RuntimeException) {
        }

        $this->assertFalse($stopwatch->getEvent('ai.platform.invoke "gpt-4o"')->isStarted());
        $this->assertSame('Hello ', $traceablePlatform->getResultCache()[$stream]);
    }

    public function testAListenerThatFailsToCompleteTheStreamKeepsTheTrace()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $stopwatch = new Stopwatch();
        $traceablePlatform = new TraceablePlatform($platform, $stopwatch);

        $stream = new StreamResult((static function () {
            yield new TextDelta('{"name":');
        })(), [new class extends AbstractStreamListener {
            public function onComplete(CompleteEvent $event): void
            {
                throw new RuntimeException('Cannot json decode the streamed content.');
            }
        }]);
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($stream), $this->createStub(RawResultInterface::class)));

        $deferredResult = $traceablePlatform->invoke('gpt-4o', 'Hello', ['stream' => true]);
        try {
            iterator_to_array($deferredResult->asStream(), false);
            $this->fail('The stream should have failed.');
        } catch (RuntimeException) {
        }

        $this->assertFalse($stopwatch->getEvent('ai.platform.invoke "gpt-4o"')->isStarted());
        $this->assertSame('{"name":', $traceablePlatform->getResultCache()[$stream]);
    }

    public function testInvokeWithModelInstanceRecordsModelName()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);
        $result = new TextResult('Assistant response');

        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($result), $this->createStub(RawResultInterface::class)));

        $traceablePlatform->invoke(new Model('gpt-4o'), 'Hello');

        $this->assertSame('gpt-4o', $traceablePlatform->getCalls()[0]['model']);
    }

    public function testStopwatchEventSpansUntilResultIsConverted()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $stopwatch = new Stopwatch();
        $traceablePlatform = new TraceablePlatform($platform, $stopwatch);

        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter(new TextResult('Assistant response')), $this->createStub(RawResultInterface::class)));

        $deferredResult = $traceablePlatform->invoke('gpt-4o', 'Hello');

        $event = $stopwatch->getEvent('ai.platform.invoke "gpt-4o"');
        $this->assertSame('ai', $event->getCategory());
        $this->assertTrue($event->isStarted());

        $deferredResult->getResult();
        $deferredResult->getResult();

        $this->assertFalse($event->isStarted());
        $this->assertCount(1, $event->getPeriods());
    }

    public function testStopwatchEventStopsOnConversionFailure()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $stopwatch = new Stopwatch();
        $traceablePlatform = new TraceablePlatform($platform, $stopwatch);

        $converter = $this->createStub(ResultConverterInterface::class);
        $converter->method('convert')->willThrowException(new RuntimeException('Conversion failed'));
        $platform->method('invoke')->willReturn(new DeferredResult($converter, $this->createStub(RawResultInterface::class)));

        $deferredResult = $traceablePlatform->invoke('gpt-4o', 'Hello');

        try {
            $deferredResult->getResult();
            $this->fail('Expected conversion to fail.');
        } catch (RuntimeException) {
        }

        $event = $stopwatch->getEvent('ai.platform.invoke "gpt-4o"');
        $this->assertFalse($event->isStarted());
        $this->assertCount(1, $event->getPeriods());
    }

    public function testStopwatchEventStopsOnInvocationFailure()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $stopwatch = new Stopwatch();
        $traceablePlatform = new TraceablePlatform($platform, $stopwatch);

        $platform->method('invoke')->willThrowException(new RuntimeException('Invocation failed'));

        try {
            $traceablePlatform->invoke('gpt-4o', 'Hello');
            $this->fail('Expected invocation to fail.');
        } catch (RuntimeException) {
        }

        $event = $stopwatch->getEvent('ai.platform.invoke "gpt-4o"');
        $this->assertFalse($event->isStarted());
        $this->assertCount(1, $event->getPeriods());
    }

    public function testACallThatFailsBeforeThereIsAResultIsRecorded()
    {
        $exception = new RuntimeException('Invocation failed');
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willThrowException($exception);
        $callerStack = new CallerStack();
        $traceablePlatform = new TraceablePlatform($platform, null, $callerStack);
        $agent = ['agent' => 'conference', 'call' => 0];

        try {
            $callerStack->within($agent, static fn (): DeferredResult => $traceablePlatform->invoke(new Model('gpt-4o'), 'Hello', ['stream' => true]));
            $this->fail('Expected invocation to fail.');
        } catch (RuntimeException $thrown) {
            $this->assertSame($exception, $thrown);
        }

        $this->assertSame([[
            'model' => 'gpt-4o',
            'input' => 'Hello',
            'options' => ['stream' => true],
            'result' => null,
            'callers' => [$agent],
            'exception' => $exception,
        ]], $traceablePlatform->getCalls());
    }

    public function testAnInputThatCannotBeClonedDoesNotHideTheFailure()
    {
        $exception = new RuntimeException('Invocation failed');
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willThrowException($exception);
        $traceablePlatform = new TraceablePlatform($platform);

        try {
            $traceablePlatform->invoke('gpt-4o', Capability::INPUT_TEXT);
            $this->fail('Expected invocation to fail.');
        } catch (RuntimeException $thrown) {
            $this->assertSame($exception, $thrown);
        }

        $this->assertSame(Capability::class, $traceablePlatform->getCalls()[0]['input']);
    }

    public function testAnInputThatFailsToCloneDoesNotHideTheFailure()
    {
        $input = new class {
            public function __clone()
            {
                throw new \LogicException('Cannot be cloned.');
            }
        };
        $exception = new RuntimeException('Invocation failed');
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willThrowException($exception);
        $traceablePlatform = new TraceablePlatform($platform);

        try {
            $traceablePlatform->invoke('gpt-4o', $input);
            $this->fail('Expected invocation to fail.');
        } catch (RuntimeException $thrown) {
            $this->assertSame($exception, $thrown);
        }

        $this->assertSame('class@anonymous', $traceablePlatform->getCalls()[0]['input']);
    }

    public function testStopwatchEventSpansUntilStreamIsConsumed()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $stopwatch = new Stopwatch();
        $traceablePlatform = new TraceablePlatform($platform, $stopwatch);

        $stream = new StreamResult((static function () {
            yield new TextDelta('Hello ');
            yield new TextDelta('World');
        })());
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($stream), $this->createStub(RawResultInterface::class)));

        $deferredResult = $traceablePlatform->invoke('gpt-4o', 'Hello', ['stream' => true]);

        $event = $stopwatch->getEvent('ai.platform.invoke "gpt-4o"');
        $generator = $deferredResult->asStream();
        $generator->current();

        $this->assertTrue($event->isStarted());

        iterator_to_array($generator);

        $this->assertFalse($event->isStarted());
        $this->assertCount(1, $event->getPeriods());
    }

    public function testStopwatchEventIsNotStoppedTwiceWhenAlreadyClosed()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $stopwatch = new Stopwatch();
        $traceablePlatform = new TraceablePlatform($platform, $stopwatch);

        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter(new TextResult('Assistant response')), $this->createStub(RawResultInterface::class)));

        $deferredResult = $traceablePlatform->invoke('gpt-4o', 'Hello');

        // The profiler closes pending events when collecting, before the result may be consumed
        $event = $stopwatch->getEvent('ai.platform.invoke "gpt-4o"');
        $event->ensureStopped();

        $deferredResult->getResult();

        $this->assertCount(1, $event->getPeriods());
    }

    public function testCallIsAttributedToTheCallersInProgress()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter(new TextResult('Hi')), $this->createStub(RawResultInterface::class)));
        $callerStack = new CallerStack();
        $traceablePlatform = new TraceablePlatform($platform, null, $callerStack);
        $agent = ['agent' => 'conference', 'call' => 0];

        $traceablePlatform->invoke('gpt-4o', 'Outside');
        $callerStack->within($agent, static fn (): DeferredResult => $traceablePlatform->invoke('gpt-4o', 'Inside'));

        $this->assertSame([], $traceablePlatform->getCalls()[0]['callers']);
        $this->assertSame([$agent], $traceablePlatform->getCalls()[1]['callers']);
    }
}
