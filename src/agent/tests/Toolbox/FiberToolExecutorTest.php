<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\Toolbox;

use Amp\DeferredFuture;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\FiberToolExecutor;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolExecution;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;

use function Amp\async;
use function Amp\delay;

/**
 * @author Denis Zunke <denis.zunke@gmail.com>
 */
final class FiberToolExecutorTest extends TestCase
{
    public function testExecuteReturnsEmptyArrayForNoToolCalls()
    {
        $toolbox = $this->createMock(ToolboxInterface::class);
        $toolbox->expects($this->never())->method('execute');

        $executor = new FiberToolExecutor();

        $this->assertSame([], $this->collect($executor->execute(self::createExecutions($toolbox, []))));
    }

    public function testExecuteCallsToolboxOncePerToolCall()
    {
        $toolCall1 = new ToolCall('id1', 'tool_one');
        $toolCall2 = new ToolCall('id2', 'tool_two');
        $result1 = new ToolResult($toolCall1, 'result_one');
        $result2 = new ToolResult($toolCall2, 'result_two');

        $toolbox = $this->createMock(ToolboxInterface::class);
        $toolbox
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnOnConsecutiveCalls($result1, $result2);

        $executor = new FiberToolExecutor();
        $results = $this->collect($executor->execute(self::createExecutions($toolbox, [$toolCall1, $toolCall2])));

        $this->assertCount(2, $results);
        $this->assertContains($result1, $results);
        $this->assertContains($result2, $results);
    }

    public function testExecutePreservesOrderOfResults()
    {
        $toolCalls = [
            new ToolCall('id1', 'first_tool'),
            new ToolCall('id2', 'second_tool'),
            new ToolCall('id3', 'third_tool'),
        ];

        $expectedResults = [
            new ToolResult($toolCalls[0], 'first'),
            new ToolResult($toolCalls[1], 'second'),
            new ToolResult($toolCalls[2], 'third'),
        ];

        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox
            ->method('execute')
            ->willReturnOnConsecutiveCalls(...$expectedResults);

        $executor = new FiberToolExecutor();
        $results = $this->collect($executor->execute(self::createExecutions($toolbox, $toolCalls)));

        // The executor guarantees results are returned in the same order as the given tool calls,
        // regardless of the order in which the fibers terminate.
        $this->assertSame($expectedResults[0], $results[0]);
        $this->assertSame($expectedResults[1], $results[1]);
        $this->assertSame($expectedResults[2], $results[2]);
    }

    public function testExecuteHandlesFiberSuspension()
    {
        $toolCall = new ToolCall('id1', 'fiber_suspending_tool');
        $expectedResult = new ToolResult($toolCall, 'fiber_result');

        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox
            ->method('execute')
            ->willReturnCallback(static function () use ($expectedResult): ToolResult {
                \Fiber::suspend();

                return $expectedResult;
            });

        $executor = new FiberToolExecutor();
        $results = $this->collect($executor->execute(self::createExecutions($toolbox, [$toolCall])));

        $this->assertCount(1, $results);
        $this->assertSame($expectedResult, $results[0]);
    }

    public function testExecuteHandlesMultipleFiberSuspensions()
    {
        $toolCall = new ToolCall('id1', 'multi_suspend_tool');
        $expectedResult = new ToolResult($toolCall, 'multi_suspend_result');

        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox
            ->method('execute')
            ->willReturnCallback(static function () use ($expectedResult): ToolResult {
                \Fiber::suspend();
                \Fiber::suspend();
                \Fiber::suspend();

                return $expectedResult;
            });

        $executor = new FiberToolExecutor();
        $results = $this->collect($executor->execute(self::createExecutions($toolbox, [$toolCall])));

        $this->assertCount(1, $results);
        $this->assertSame($expectedResult, $results[0]);
    }

    public function testAllFibersStartedBeforeResultsCollected()
    {
        // Verify cooperative-concurrency behaviour: every fiber is started before any result
        // is collected. We track the order in which fibers begin and complete.
        $startLog = [];

        $toolCalls = [
            new ToolCall('fiber_a', 'fiber_a'),
            new ToolCall('fiber_b', 'fiber_b'),
            new ToolCall('fiber_c', 'fiber_c'),
        ];

        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox
            ->method('execute')
            ->willReturnCallback(static function (ToolCall $toolCall) use (&$startLog): ToolResult {
                $startLog[] = $toolCall->getId();
                \Fiber::suspend();

                return new ToolResult($toolCall, $toolCall->getId().'_result');
            });

        $executor = new FiberToolExecutor();
        $results = $this->collect($executor->execute(self::createExecutions($toolbox, $toolCalls)));

        // All starts must have happened before any end because all fibers are launched first.
        $this->assertSame(['fiber_a', 'fiber_b', 'fiber_c'], $startLog);
        $this->assertCount(3, $results);
    }

    public function testRoundRobinSchedulingInterleavesFibers()
    {
        // Fiber A suspends once; fiber B never suspends. With round-robin scheduling,
        // both fibers start, then in the first round B terminates and A gets one resume
        // before it also terminates. The execution log proves true interleaving.
        $log = [];

        $toolCallA = new ToolCall('a', 'fiber_a');
        $toolCallB = new ToolCall('b', 'fiber_b');

        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox
            ->method('execute')
            ->willReturnCallback(static function (ToolCall $toolCall) use (&$log): ToolResult {
                $log[] = $toolCall->getId().':start';
                if ('a' === $toolCall->getId()) {
                    \Fiber::suspend();
                }
                $log[] = $toolCall->getId().':end';

                return new ToolResult($toolCall, $toolCall->getId().'_result');
            });

        $executor = new FiberToolExecutor();
        $results = $this->collect($executor->execute(self::createExecutions($toolbox, [$toolCallA, $toolCallB])));

        // Both fibers start first (during the start phase), then the round-robin
        // gives fiber_b a chance to complete while fiber_a is still suspended.
        $this->assertSame(['a:start', 'b:start', 'b:end', 'a:end'], $log);
        // Despite fiber_b terminating first, results stay in the tool call order.
        $this->assertCount(2, $results);
        $this->assertSame($toolCallA, $results[0]->getToolCall());
        $this->assertSame($toolCallB, $results[1]->getToolCall());
    }

    public function testExecuteReportsAProgressUpdatePerToolCall()
    {
        $toolCall1 = new ToolCall('id1', 'tool_one');
        $toolCall2 = new ToolCall('id2', 'tool_two');

        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox
            ->method('execute')
            ->willReturnCallback(static fn (ToolCall $toolCall): ToolResult => new ToolResult($toolCall, 'result'));

        $executor = new FiberToolExecutor();
        $updates = iterator_to_array($executor->execute(self::createExecutions($toolbox, [$toolCall1, $toolCall2])));

        $this->assertCount(2, $updates);
        $this->assertContainsOnlyInstancesOf(Progress::class, $updates);
        $this->assertSame('tool_call', $updates[0]->getStage());
        $this->assertSame($toolCall1, $updates[0]->getPayload());
        $this->assertSame($toolCall2, $updates[1]->getPayload());
    }

    public function testExecutePropagatesToolboxExceptions()
    {
        $toolCall = new ToolCall('id1', 'broken_tool');

        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox
            ->method('execute')
            ->willThrowException(new \RuntimeException('Tool exploded.'));

        $executor = new FiberToolExecutor();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Tool exploded.');

        $this->collect($executor->execute(self::createExecutions($toolbox, [$toolCall])));
    }

    public function testExecuteInsideEventLoopLetsToolsAwaitTheLoop()
    {
        $toolCalls = [new ToolCall('id1', 'slow'), new ToolCall('id2', 'fast')];
        $finished = [];

        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturnCallback(static function (ToolCall $toolCall) use (&$finished): ToolResult {
            delay('slow' === $toolCall->getName() ? 0.05 : 0.01);
            $finished[] = $toolCall->getName();

            return new ToolResult($toolCall, $toolCall->getName().' done');
        });

        $executor = new FiberToolExecutor();
        $results = async(fn (): array => $this->collect($executor->execute(self::createExecutions($toolbox, $toolCalls))))->await();

        $this->assertSame(['slow done', 'fast done'], \array_map(static fn (ToolResult $result): mixed => $result->getResult(), $results));
        $this->assertSame(['fast', 'slow'], $finished);
    }

    public function testExecuteInsideEventLoopPropagatesToolboxExceptions()
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willThrowException(new \RuntimeException('Tool exploded.'));

        $executor = new FiberToolExecutor();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Tool exploded.');

        async(fn (): array => $this->collect($executor->execute(self::createExecutions($toolbox, [new ToolCall('id1', 'broken_tool')]))))->await();
    }

    public function testExecuteOutsideOfTheEventLoopWaitsForToolsAwaitingTheLoop()
    {
        $toolCalls = [new ToolCall('id1', 'slow'), new ToolCall('id2', 'fast')];
        $finished = [];

        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturnCallback(static function (ToolCall $toolCall) use (&$finished): ToolResult {
            $result = async(static function () use ($toolCall): string {
                delay('slow' === $toolCall->getName() ? 0.05 : 0.01);

                return $toolCall->getName().' done';
            })->await();
            $finished[] = $toolCall->getName();

            return new ToolResult($toolCall, $result);
        });

        $results = $this->collect((new FiberToolExecutor())->execute(self::createExecutions($toolbox, $toolCalls)));

        $this->assertSame(['slow done', 'fast done'], \array_map(static fn (ToolResult $result): mixed => $result->getResult(), $results));
        $this->assertSame(['fast', 'slow'], $finished);
    }

    public function testExecuteOutsideOfTheEventLoopMixesBothKindsOfSuspension()
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturnCallback(static function (ToolCall $toolCall): ToolResult {
            $result = 'plain done';
            if ('both' === $toolCall->getName()) {
                $result = async(static function (): string {
                    delay(0.01);

                    return 'both done';
                })->await();
            }
            \Fiber::suspend();
            \Fiber::suspend();

            return new ToolResult($toolCall, $result);
        });

        $results = $this->collect((new FiberToolExecutor())->execute(self::createExecutions($toolbox, [new ToolCall('id1', 'both'), new ToolCall('id2', 'plain')])));

        $this->assertSame(['both done', 'plain done'], \array_map(static fn (ToolResult $result): mixed => $result->getResult(), $results));
    }

    public function testExecuteOutsideOfTheEventLoopWorksNested()
    {
        $innerToolbox = $this->createStub(ToolboxInterface::class);
        $innerToolbox->method('execute')->willReturnCallback(static function (ToolCall $toolCall): ToolResult {
            $result = async(static function (): string {
                delay(0.01);

                return 'inner';
            })->await();

            return new ToolResult($toolCall, $result);
        });

        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturnCallback(fn (ToolCall $toolCall): ToolResult => new ToolResult(
            $toolCall,
            $this->collect((new FiberToolExecutor())->execute(self::createExecutions($innerToolbox, [$toolCall])))[0]->getResult(),
        ));

        $results = $this->collect((new FiberToolExecutor())->execute(self::createExecutions($toolbox, [new ToolCall('id1', 'subagent')])));

        $this->assertSame('inner', $results[0]->getResult());
    }

    public function testExecuteOutsideOfTheEventLoopThrowsTheFirstErrorAfterAllFinished()
    {
        $toolCalls = [new ToolCall('id1', 'broken_late'), new ToolCall('id2', 'broken_early'), new ToolCall('id3', 'slow')];
        $finished = [];

        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturnCallback(static function (ToolCall $toolCall) use (&$finished): ToolResult {
            delay(['broken_early' => 0.01, 'broken_late' => 0.03, 'slow' => 0.05][$toolCall->getName()]);
            $finished[] = $toolCall->getName();

            if ('slow' !== $toolCall->getName()) {
                throw new \RuntimeException(\sprintf('Tool "%s" exploded.', $toolCall->getName()));
            }

            return new ToolResult($toolCall, 'done');
        });

        try {
            $this->collect((new FiberToolExecutor())->execute(self::createExecutions($toolbox, $toolCalls)));
            $this->fail('Expected an exception.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Tool "broken_late" exploded.', $e->getMessage());
        }

        $this->assertSame(['broken_early', 'broken_late', 'slow'], $finished);
    }

    public function testExecuteOutsideOfTheEventLoopFailsWhenNothingCanResumeATool()
    {
        $finished = false;

        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturnCallback(static function (ToolCall $toolCall) use (&$finished): ToolResult {
            if ('stuck' === $toolCall->getName()) {
                (new DeferredFuture())->getFuture()->await();
            }

            delay(0.01);
            $finished = true;

            return new ToolResult($toolCall, 'done');
        });

        try {
            $this->collect((new FiberToolExecutor())->execute(self::createExecutions($toolbox, [new ToolCall('id1', 'stuck'), new ToolCall('id2', 'slow')])));
            $this->fail('Expected an exception.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Tool "stuck" waits for the event loop', $e->getMessage());
        }

        $this->assertTrue($finished);
    }

    public function testExecuteOutsideOfTheEventLoopNamesTheNestedToolNothingCanResume()
    {
        $innerToolbox = $this->createStub(ToolboxInterface::class);
        $innerToolbox->method('execute')->willReturnCallback(static fn (): mixed => (new DeferredFuture())->getFuture()->await());

        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturnCallback(fn (ToolCall $toolCall): ToolResult => new ToolResult(
            $toolCall,
            $this->collect((new FiberToolExecutor())->execute(self::createExecutions($innerToolbox, [new ToolCall('id2', 'stuck')]))),
        ));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Tool "stuck" waits for the event loop');

        $this->collect((new FiberToolExecutor())->execute(self::createExecutions($toolbox, [new ToolCall('id1', 'subagent')])));
    }

    public function testExecuteKeepsSourcesIsolatedAcrossParallelSuspendingCalls()
    {
        $tool = new #[AsTool('my_tool', 'Suspends before recording sources')] class {
            public function __invoke(string $query, SourceCollection $sources): string
            {
                \Fiber::suspend();

                $sources->add(new Source($query, 'https://example.com/'.$query, 'Content for '.$query));

                return 'Result for '.$query;
            }
        };

        $toolbox = new Toolbox([$tool]);
        $results = $this->collect((new FiberToolExecutor())->execute(self::createExecutions($toolbox, [
            new ToolCall('a', 'my_tool', ['query' => 'cats']),
            new ToolCall('b', 'my_tool', ['query' => 'dogs']),
        ])));

        $this->assertSame('Result for cats', $results[0]->getResult());
        $this->assertSame(['cats'], \array_map(static fn (Source $source): string => $source->getName(), $results[0]->getSources()?->all() ?? []));
        $this->assertSame('Result for dogs', $results[1]->getResult());
        $this->assertSame(['dogs'], \array_map(static fn (Source $source): string => $source->getName(), $results[1]->getSources()?->all() ?? []));
    }

    /**
     * @param \Generator<int, mixed, mixed, ToolResult[]> $execution
     *
     * @return ToolResult[]
     */
    private function collect(\Generator $execution): array
    {
        iterator_to_array($execution);

        return $execution->getReturn();
    }

    /**
     * @param ToolCall[] $toolCalls
     *
     * @return ToolExecution[]
     */
    private static function createExecutions(ToolboxInterface $toolbox, array $toolCalls): array
    {
        return \array_map(static fn (ToolCall $toolCall): ToolExecution => new ToolExecution($toolCall, $toolbox->execute(...)), $toolCalls);
    }
}
