<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Exception\LogicException;
use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\ExecutionEvent;
use Symfony\AI\Agent\Execution\ProgressRecorder;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result;
use Symfony\AI\Agent\MockAgent;
use Symfony\AI\Agent\Toolbox\AmpToolExecutor;
use Symfony\AI\Agent\Toolbox\FiberToolExecutor;
use Symfony\AI\Agent\Toolbox\Tool\Subagent;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolExecution;
use Symfony\AI\Agent\Toolbox\ToolFactory\MemoryToolFactory;
use Symfony\AI\Agent\TraceableAgent;
use Symfony\AI\Platform\CallerStack;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Stopwatch\Stopwatch;

use function Amp\delay;

final class TraceableAgentTest extends TestCase
{
    public function testDataAreCollectedWhenCallingAgent()
    {
        $clock = new MockClock('2020-01-01 10:00:00');

        $traceableAgent = new TraceableAgent(new MockAgent([
            'Hello there' => 'General Kenobi',
        ]), $clock);

        $messageBag = new MessageBag(
            Message::ofUser('Hello there'),
        );

        $traceableAgent->call($messageBag);

        $this->assertCount(1, $traceableAgent->getCalls());
        $this->assertEquals([
            [
                'input' => $messageBag,
                'options' => [],
                'called_at' => $clock->now(),
            ],
        ], $traceableAgent->getCalls());
    }

    public function testGetModelDelegatesToInnerAgent()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $model = new class('gpt-4o') extends Model {};

        $this->assertSame('gpt-4o', (new TraceableAgent(new Agent($platform, 'gpt-4o')))->getModel());
        $this->assertSame($model, (new TraceableAgent(new TraceableAgent(new Agent($platform, $model))))->getModel());
    }

    public function testGetModelThrowsWhenInnerAgentHasNoModel()
    {
        $agent = new TraceableAgent(new MockAgent([], 'mock'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(\sprintf('The agent "mock" of class "%s" does not provide a model.', MockAgent::class));

        $agent->getModel();
    }

    public function testGetModelsTracksRequestsThroughStopwatchDecorator()
    {
        $execution = new Execution(static function (): \Generator {
            yield new Progress(Progress::STAGE_MODEL_REQUEST, '', 'gpt-4o');
            yield new Result(new TextResult('General Kenobi'));
        });

        $agent = new TraceableAgent($this->createAgent($execution), new MonotonicClock(), new Stopwatch());
        $traceableExecution = $agent->call('Hello there');

        $this->assertSame([], $traceableExecution->getModels());
        $this->assertSame('General Kenobi', $traceableExecution->asText());
        $this->assertSame(['gpt-4o'], $traceableExecution->getModels());
    }

    public function testExecutionIsReturnedAsIsWithoutStopwatch()
    {
        $execution = new Execution(static function (): \Generator {
            yield new Result(new TextResult('General Kenobi'));
        });

        $traceableAgent = new TraceableAgent($this->createAgent($execution));

        $this->assertSame($execution, $traceableAgent->call('Hello there'));
    }

    public function testStopwatchEventSpansTheConsumptionOfTheExecution()
    {
        $stopwatch = new Stopwatch();
        $traceableAgent = new TraceableAgent(new MockAgent(['Hello there' => 'General Kenobi']), new MonotonicClock(), $stopwatch);

        $execution = $traceableAgent->call('Hello there');

        $this->assertFalse($stopwatch->isStarted('ai.agent.call "mock"'));

        $this->assertSame('General Kenobi', $execution->getResult()->getContent());

        $event = $stopwatch->getEvent('ai.agent.call "mock"');
        $this->assertSame('ai', $event->getCategory());
        $this->assertFalse($event->isStarted());
        $this->assertCount(1, $event->getPeriods());
    }

    public function testStopwatchEventStopsOnFailure()
    {
        $stopwatch = new Stopwatch();
        $execution = new Execution(static function (): \Generator {
            yield new Progress('model', 'Calling the model.');

            throw new RuntimeException('Agent failed');
        });
        $traceableAgent = new TraceableAgent($this->createAgent($execution), new MonotonicClock(), $stopwatch);

        try {
            $traceableAgent->call('Hello there')->getResult();
            $this->fail('Expected the execution to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Agent failed', $exception->getMessage());
        }

        $event = $stopwatch->getEvent('ai.agent.call "my_agent"');
        $this->assertFalse($event->isStarted());
        $this->assertCount(1, $event->getPeriods());
    }

    public function testStreamedExecutionStaysStreamed()
    {
        $execution = new Execution(static function (): \Generator {
            yield new Result(new TextResult('General Kenobi'));
        }, true);
        $traceableAgent = new TraceableAgent($this->createAgent($execution), new MonotonicClock(), new Stopwatch());

        $this->assertTrue($traceableAgent->call('Hello there')->isStreamed());
    }

    public function testCancellationIsForwardedToTheExecution()
    {
        $stopwatch = new Stopwatch();
        $execution = new Execution(static function (): \Generator {
            yield new Progress('model', 'Calling the model.');
            yield new Result(new TextResult('General Kenobi'));
        });
        $traceableAgent = new TraceableAgent($this->createAgent($execution), new MonotonicClock(), $stopwatch);

        $traceableExecution = $traceableAgent->call('Hello there');
        foreach ($traceableExecution as $update) {
            $traceableExecution->cancel();
        }

        $this->assertFalse($stopwatch->getEvent('ai.agent.call "my_agent"')->isStarted());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The agent execution was canceled.');

        $execution->getResult();
    }

    public function testCancellationBeforeConsumptionDoesNotRunTheAgent()
    {
        $stopwatch = new Stopwatch();
        $ran = false;
        $execution = new Execution(static function () use (&$ran): \Generator {
            $ran = true;
            yield new Result(new TextResult('General Kenobi'));
        });
        $traceableAgent = new TraceableAgent($this->createAgent($execution), new MonotonicClock(), $stopwatch);

        $traceableExecution = $traceableAgent->call('Hello there');
        $traceableExecution->cancel();

        try {
            $traceableExecution->getResult();
            $this->fail('Expected the execution to be canceled.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The agent execution was canceled.', $exception->getMessage());
        }

        $this->assertFalse($ran);
        $this->assertArrayNotHasKey('ai.agent.call "my_agent"', $stopwatch->getSectionEvents('__root__'));
    }

    public function testCancellationFromProgressCallbackStopsStopwatchEvent()
    {
        $stopwatch = new Stopwatch();
        $finished = false;
        $execution = new Execution(static function () use (&$finished): \Generator {
            yield new Progress('model', 'Calling the model.');
            yield new Progress('tool', 'Calling a tool.');
            $finished = true;
            yield new Result(new TextResult('General Kenobi'));
        });
        $traceableAgent = new TraceableAgent($this->createAgent($execution), new MonotonicClock(), $stopwatch);

        $traceableExecution = $traceableAgent->call('Hello there');
        $traceableExecution->onProgress(static function () use ($traceableExecution): void {
            $traceableExecution->cancel();
        });

        try {
            $traceableExecution->getResult();
            $this->fail('Expected the execution to be canceled.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The agent execution was canceled.', $exception->getMessage());
        }

        $this->assertFalse($finished);

        $event = $stopwatch->getEvent('ai.agent.call "my_agent"');
        $this->assertFalse($event->isStarted());
        $this->assertCount(1, $event->getPeriods());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The agent execution was canceled.');

        $execution->getResult();
    }

    public function testAgentCallIsInProgressOnlyWhileItsExecutionRuns()
    {
        $callerStack = new CallerStack();
        /** @var \ArrayObject<int, list<array<string, mixed>>> $seen */
        $seen = new \ArrayObject();
        $execution = new Execution(static function () use ($callerStack, $seen): \Generator {
            $seen[] = $callerStack->getCallers();
            yield new Progress('step');
            $seen[] = $callerStack->getCallers();
            yield new Result(new TextResult('General Kenobi'));
        });
        $traceableAgent = new TraceableAgent($this->createAgent($execution), new MonotonicClock(), null, $callerStack);

        $tracedExecution = $traceableAgent->call('Hello there');
        $this->assertCount(0, $seen);

        $outside = [];
        foreach ($tracedExecution as $update) {
            $outside[] = $callerStack->getCallers();
        }

        $caller = ['agent' => 'my_agent', 'call' => 0, 'instance' => $traceableAgent];
        $this->assertSame([[$caller], [$caller]], $seen->getArrayCopy());
        $this->assertNotEmpty($outside);
        $this->assertSame(array_fill(0, \count($outside), []), $outside);
    }

    public function testInterleavedExecutionsAreAttributedToTheirOwnCall()
    {
        $callerStack = new CallerStack();
        /** @var array{first: \ArrayObject<int, list<array<string, mixed>>>, second: \ArrayObject<int, list<array<string, mixed>>>} $seen */
        $seen = ['first' => new \ArrayObject(), 'second' => new \ArrayObject()];
        $factory = static fn (string $name): Execution => new Execution(static function () use ($callerStack, $seen, $name): \Generator {
            $seen[$name][] = $callerStack->getCallers();
            yield new Progress('step');
            $seen[$name][] = $callerStack->getCallers();
            yield new Result(new TextResult($name));
        });
        $agent = $this->createStub(AgentInterface::class);
        $agent->method('call')->willReturnOnConsecutiveCalls($factory('first'), $factory('second'));
        $agent->method('getName')->willReturn('my_agent');
        $traceableAgent = new TraceableAgent($agent, new MonotonicClock(), null, $callerStack);

        $first = $traceableAgent->call('First')->getIterator();
        $second = $traceableAgent->call('Second')->getIterator();
        $this->assertInstanceOf(\Generator::class, $first);
        $this->assertInstanceOf(\Generator::class, $second);
        $first->current();
        $second->current();
        $first->next();
        $second->next();

        $this->assertSame(array_fill(0, 2, [['agent' => 'my_agent', 'call' => 0, 'instance' => $traceableAgent]]), $seen['first']->getArrayCopy());
        $this->assertSame(array_fill(0, 2, [['agent' => 'my_agent', 'call' => 1, 'instance' => $traceableAgent]]), $seen['second']->getArrayCopy());
    }

    public function testWorkDoneWhenCallingTheAgentIsAttributedToItsCall()
    {
        $callerStack = new CallerStack();
        $callers = null;
        $agent = $this->createStub(AgentInterface::class);
        $agent->method('getName')->willReturn('eager_agent');
        $agent->method('call')->willReturnCallback(static function () use ($callerStack, &$callers): Execution {
            $callers = $callerStack->getCallers();

            return new Execution(static function (): \Generator {
                yield new Result(new TextResult('done'));
            });
        });

        $traceableAgent = new TraceableAgent($agent, new MonotonicClock(), null, $callerStack);
        $traceableAgent->call('Hello');

        $this->assertSame([['agent' => 'eager_agent', 'call' => 0, 'instance' => $traceableAgent]], $callers);
        $this->assertSame([], $callerStack->getCallers());
    }

    /**
     * @param class-string<AmpToolExecutor|FiberToolExecutor> $executorClass
     * @param \Closure(): mixed                               $suspend
     */
    #[DataProvider('provideConcurrentToolExecutors')]
    public function testSubagentsRunningInFibersAreAttributedToTheirOwnCall(string $executorClass, \Closure $suspend)
    {
        $callerStack = new CallerStack();
        /** @var \ArrayObject<string, list<list<string>>> $seen */
        $seen = new \ArrayObject(['one' => [], 'two' => []]);
        $toolFactory = new MemoryToolFactory();
        $subagents = [];
        foreach (['one', 'two'] as $name) {
            $execution = new Execution(static function () use ($callerStack, $seen, $name, $suspend): \Generator {
                $seen[$name] = [array_column($callerStack->getCallers(), 'agent')];
                $suspend();
                $seen[$name] = [...$seen[$name], array_column($callerStack->getCallers(), 'agent')];
                yield new Result(new TextResult($name));
            });
            $subagents[] = $subagent = new Subagent(new TraceableAgent($this->createAgent($execution, $name), new MonotonicClock(), null, $callerStack));
            $toolFactory->addTool($subagent, $name, 'A subagent');
        }

        $toolbox = new Toolbox($subagents, $toolFactory);
        $executor = new $executorClass();
        $afterTools = null;
        $execution = new Execution(static function () use ($executor, $toolbox, $callerStack, &$afterTools): \Generator {
            yield from $executor->execute([
                new ToolExecution(new ToolCall('1', 'one', ['message' => 'Hello']), $toolbox->execute(...)),
                new ToolExecution(new ToolCall('2', 'two', ['message' => 'Hello']), $toolbox->execute(...)),
            ]);
            $afterTools = array_column($callerStack->getCallers(), 'agent');
            yield new Result(new TextResult('done'));
        });

        (new TraceableAgent($this->createAgent($execution, 'main'), new MonotonicClock(), null, $callerStack))->call('Hello')->getResult();

        $this->assertSame([['main', 'one'], ['main', 'one']], $seen['one']);
        $this->assertSame([['main', 'two'], ['main', 'two']], $seen['two']);
        $this->assertSame(['main'], $afterTools);
        $this->assertSame([], $callerStack->getCallers());
    }

    /**
     * @return iterable<string, array{class-string<AmpToolExecutor|FiberToolExecutor>, \Closure(): mixed}>
     */
    public static function provideConcurrentToolExecutors(): iterable
    {
        yield 'fibers' => [FiberToolExecutor::class, static fn (): mixed => \Fiber::suspend()];
        yield 'amp' => [AmpToolExecutor::class, static fn () => delay(0)];
    }

    #[DataProvider('provideTracingSetups')]
    public function testAProgressRecorderSeesEveryProgressOnce(?Stopwatch $stopwatch, ?CallerStack $callerStack)
    {
        $execution = new Execution(static function (): \Generator {
            yield new Progress('model_request');
            yield new Progress('tool_call');
            yield new Result(new TextResult('General Kenobi'));
        });
        $traceableAgent = new TraceableAgent($this->createAgent($execution), new MonotonicClock(), $stopwatch, $callerStack);

        $recorder = new ProgressRecorder();
        $traceableAgent->call('Hello there')->onProgress($recorder)->getResult();

        $this->assertSame(
            [[1, 'model_request'], [2, 'tool_call']],
            array_map(static fn (ExecutionEvent $event): array => [$event->getSequence(), $event->getStage()], $recorder->since()),
        );
    }

    /**
     * @return iterable<string, array{Stopwatch|null, CallerStack|null}>
     */
    public static function provideTracingSetups(): iterable
    {
        yield 'no tracing' => [null, null];
        yield 'stopwatch' => [new Stopwatch(), null];
        yield 'caller stack' => [null, new CallerStack()];
    }

    private function createAgent(Execution $execution, string $name = 'my_agent'): AgentInterface
    {
        $agent = $this->createStub(AgentInterface::class);
        $agent->method('call')->willReturn($execution);
        $agent->method('getName')->willReturn($name);

        return $agent;
    }
}
