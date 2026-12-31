<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\Toolbox\Tool;

use Amp\DeferredFuture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Revolt\EventLoop;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Exception\CancellationException;
use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Execution\Cancellation;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Execution\ExecutionStatus;
use Symfony\AI\Agent\Execution\ToolCallCancellation;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Agent\Toolbox\AmpToolExecutor;
use Symfony\AI\Agent\Toolbox\ChainToolbox;
use Symfony\AI\Agent\Toolbox\Event\ToolExecutionFailed;
use Symfony\AI\Agent\Toolbox\FaultTolerantToolbox;
use Symfony\AI\Agent\Toolbox\FiberToolExecutor;
use Symfony\AI\Agent\Toolbox\SequentialToolExecutor;
use Symfony\AI\Agent\Toolbox\Tool\Subagent;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolver;
use Symfony\AI\Agent\Toolbox\ToolExecutorInterface;
use Symfony\AI\Agent\Toolbox\ToolFactory\MemoryToolFactory;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\Agent\Toolbox\TraceableToolbox;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function Amp\async;
use function Amp\delay;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class SubagentCancellationTest extends TestCase
{
    private ?ExecutionInterface $execution = null;

    /**
     * @var list<string>
     */
    private array $steps = [];

    #[DataProvider('provideToolExecutors')]
    public function testSubagentStopsWithTheExecution(ToolExecutorInterface $toolExecutor)
    {
        $answers = $this->cancelDuringSubagent($this->subagentToolbox($this->subagent()), $toolExecutor);

        $this->assertSame(['model', 'first'], $this->steps);
        $this->assertSame(['outer' => 'The tool call was canceled while it was running, its outcome is unknown.'], $answers);
    }

    /**
     * @return iterable<string, array{ToolExecutorInterface}>
     */
    public static function provideToolExecutors(): iterable
    {
        yield 'sequential' => [new SequentialToolExecutor()];
        yield 'fiber' => [new FiberToolExecutor()];
        yield 'amp' => [new AmpToolExecutor()];
    }

    /**
     * @param \Closure(ToolboxInterface): ToolboxInterface $decorate
     */
    #[DataProvider('provideDecorators')]
    public function testDecoratedToolboxStopsTheSubagent(\Closure $decorate)
    {
        $answers = $this->cancelDuringSubagent($decorate($this->subagentToolbox($this->subagent())), new SequentialToolExecutor());

        $this->assertSame(['model', 'first'], $this->steps);
        $this->assertSame(['outer' => 'The tool call was canceled while it was running, its outcome is unknown.'], $answers);
    }

    /**
     * @return iterable<string, array{\Closure(ToolboxInterface): ToolboxInterface}>
     */
    public static function provideDecorators(): iterable
    {
        yield 'fault tolerant' => [static fn (ToolboxInterface $toolbox): ToolboxInterface => new FaultTolerantToolbox($toolbox)];
        yield 'traceable' => [static fn (ToolboxInterface $toolbox): ToolboxInterface => new TraceableToolbox($toolbox)];
        yield 'chain' => [static fn (ToolboxInterface $toolbox): ToolboxInterface => new ChainToolbox([$toolbox])];
    }

    public function testNestedSubagentStopsWithTheExecution()
    {
        $platform = MockPlatformFactory::createPlatform(static fn (): ToolCallResult => new ToolCallResult([new ToolCall('middle', 'subagent', ['message' => 'Go'])]));
        $middle = new Subagent(new Agent($platform, 'gpt-4o', [], [], 'middle', $this->subagentToolbox($this->subagent())));

        $this->cancelDuringSubagent($this->subagentToolbox($middle), new SequentialToolExecutor());

        $this->assertSame(['model', 'first'], $this->steps);
    }

    public function testCanceledSubagentIsReportedAsFailedExecution()
    {
        $failure = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ToolExecutionFailed::class, static function (ToolExecutionFailed $event) use (&$failure): void {
            $failure = $event->getException();
        });

        $this->cancelDuringSubagent($this->subagentToolbox($this->subagent(), $dispatcher), new SequentialToolExecutor());

        $this->assertInstanceOf(CancellationException::class, $failure);
        $this->assertSame('Stopped by the user', $failure->getReason());
    }

    #[DataProvider('provideToolExecutorsAndLoops')]
    public function testFailedSaveOfASubagentIsThePreviousException(ToolExecutorInterface $toolExecutor, bool $inLoop)
    {
        $error = new RuntimeException('DB down');
        $this->execution = $this->agent('outer', $this->subagentToolbox($this->subagent($this->failingStore($error))), $toolExecutor)->call('Ask the subagent.');

        $cancel = fn (): CancellationException => $this->cancellationOf($this->execution);
        $exception = $inLoop ? async($cancel)->await() : $cancel();

        $this->assertSame($error, $exception->getPrevious());
        $this->assertSame('Stopped by the user', $exception->getReason());
        $this->assertSame(ExecutionStatus::Cancelled, $this->execution->getStatus());
    }

    /**
     * @return iterable<string, array{ToolExecutorInterface, bool}>
     */
    public static function provideToolExecutorsAndLoops(): iterable
    {
        foreach (self::provideToolExecutors() as $name => [$toolExecutor]) {
            yield $name.' outside of the event loop' => [$toolExecutor, false];
            yield $name.' inside of the event loop' => [$toolExecutor, true];
        }
    }

    public function testFailedSaveOfANestedSubagentIsThePreviousException()
    {
        $error = new RuntimeException('DB down');
        $middle = new Subagent($this->agent('middle', $this->subagentToolbox($this->subagent($this->failingStore($error)))));
        $this->execution = $this->agent('outer', $this->subagentToolbox($middle))->call('Ask the subagent.');

        $this->assertSame($error, $this->cancellationOf($this->execution)->getPrevious());
    }

    public function testFailedSaveOfTheAgentWinsOverTheOneOfItsSubagent()
    {
        $error = new RuntimeException('Outer DB down');
        $toolbox = $this->subagentToolbox($this->subagent($this->failingStore(new RuntimeException('Inner DB down'))));
        $this->execution = $this->agent('outer', $toolbox, null, $this->failingStore($error))->call('Ask the subagent.');

        $this->assertSame($error, $this->cancellationOf($this->execution)->getPrevious());
    }

    #[DataProvider('provideStoresOfTheAgent')]
    public function testLateFailedSaveOfASubagentDoesNotReplaceTheOneOfTheAgent(?string $outerError, string $expected)
    {
        $release = new DeferredFuture();
        $timer = EventLoop::delay(2, static fn () => $release->complete());
        $subagent = $this->subagent($this->failingStore(new RuntimeException('Inner DB down')), static fn () => $release->getFuture()->await());
        $store = null === $outerError ? null : $this->failingStore(new RuntimeException($outerError));
        $this->execution = $this->agent('outer', $this->subagentToolbox($subagent), new AmpToolExecutor(), $store)->call('Ask the subagent.');

        $this->assertSame($outerError, $this->cancellationOf($this->execution)->getPrevious()?->getMessage());

        EventLoop::cancel($timer);
        $release->complete();
        delay(0.02);

        $this->assertSame($expected, $this->cancellationOf($this->execution)->getPrevious()?->getMessage());
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function provideStoresOfTheAgent(): iterable
    {
        yield 'only the subagent fails' => [null, 'Inner DB down'];
        yield 'both fail' => ['Outer DB down', 'Outer DB down'];
    }

    public function testCallbacksEndWithTheirToolCall()
    {
        $cancellation = new Cancellation();
        $calls = [];

        $cancellation->duringToolCall(static function (ToolCallCancellation $finished) use (&$calls): void {
            $finished->onRequest(static function () use (&$calls): void {
                $calls[] = 'finished';
            });
        });
        $cancellation->duringToolCall(static function (ToolCallCancellation $running) use ($cancellation, &$calls): void {
            $running->onRequest(static function (?string $reason) use (&$calls): void {
                $calls[] = 'running: '.$reason;
            });
            $cancellation->request('Stop');
            $running->onRequest(static function (?string $reason) use (&$calls): void {
                $calls[] = 'late: '.$reason;
            });
        });

        $this->assertSame(['running: Stop', 'late: Stop'], $calls);
    }

    public function testFailingCallbackDoesNotKeepOtherToolCallsRunning()
    {
        $cancellation = new Cancellation();
        $error = new RuntimeException('First');
        $calls = [];
        $thrown = null;

        $cancellation->duringToolCall(static function (ToolCallCancellation $first) use ($cancellation, $error, &$calls, &$thrown): void {
            $first->onRequest(static fn () => throw $error);
            $first->onRequest(static function () use (&$calls): void {
                $calls[] = 'same call';

                throw new RuntimeException('Second');
            });

            $cancellation->duringToolCall(static function (ToolCallCancellation $second) use ($cancellation, &$calls, &$thrown): void {
                $second->onRequest(static function () use (&$calls): void {
                    $calls[] = 'other call';
                });

                try {
                    $cancellation->request('Stop');
                } catch (RuntimeException $exception) {
                    $thrown = $exception;
                }
            });
        });

        $this->assertSame(['same call', 'other call'], $calls);
        $this->assertSame($error, $thrown);
    }

    /**
     * @return array<string, string|null> the stored answers, keyed by tool call id
     */
    private function cancelDuringSubagent(ToolboxInterface $toolbox, ToolExecutorInterface $toolExecutor): array
    {
        $platform = MockPlatformFactory::createPlatform(static fn (): ToolCallResult => new ToolCallResult([new ToolCall('outer', 'subagent', ['message' => 'Go'])]));
        $store = new InMemoryMessageStore();
        $messages = new MessageBag(Message::ofUser('Ask the subagent.'));

        $agent = new Agent($platform, 'gpt-4o', [], [], 'agent', $toolbox, $toolExecutor, 50, false, null, new ToolResultConverter(), $store);
        $this->execution = $agent->call($messages);
        iterator_to_array($this->execution, false);

        $this->assertSame(ExecutionStatus::Cancelled, $this->execution->getStatus());

        $answers = [];
        foreach ($store->load($messages->getId())->getMessages() as $message) {
            if ($message instanceof ToolCallMessage) {
                $answers[$message->getToolCall()->getId()] = $message->asText();
            }
        }

        return $answers;
    }

    /**
     * The first tool of the subagent cancels the execution of the agent that called it.
     */
    private function subagent(?MessageStoreInterface $store = null, ?\Closure $wait = null): Subagent
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturnCallback(function (ToolCall $toolCall) use ($wait): ToolResult {
            $this->steps[] = $toolCall->getName();
            $this->execution?->cancel('Stopped by the user');

            if (null !== $wait) {
                $wait();
            }

            return new ToolResult($toolCall, 'done');
        });

        $platform = MockPlatformFactory::createPlatform(function (): ToolCallResult|TextResult {
            $this->steps[] = 'model';

            return ['model'] === $this->steps
                ? new ToolCallResult([new ToolCall('inner1', 'first'), new ToolCall('inner2', 'second')])
                : new TextResult('Done.');
        });

        return new Subagent(new Agent($platform, 'gpt-4o', [], [], 'subagent', $toolbox, null, 50, false, null, new ToolResultConverter(), $store));
    }

    private function agent(string $name, ToolboxInterface $toolbox, ?ToolExecutorInterface $toolExecutor = null, ?MessageStoreInterface $store = null): Agent
    {
        $platform = MockPlatformFactory::createPlatform(static fn (): ToolCallResult => new ToolCallResult([new ToolCall($name, 'subagent', ['message' => 'Go'])]));

        return new Agent($platform, 'gpt-4o', [], [], $name, $toolbox, $toolExecutor, 50, false, null, new ToolResultConverter(), $store);
    }

    private function failingStore(\Throwable $error): MessageStoreInterface
    {
        $store = $this->createStub(MessageStoreInterface::class);
        $store->method('load')->willReturn(new MessageBag());
        $store->method('save')->willReturnCallback(static function (MessageBag $messages) use ($error): void {
            if ($messages->isLastMessageFrom(Role::ToolCall)) {
                throw $error;
            }
        });

        return $store;
    }

    private function cancellationOf(ExecutionInterface $execution): CancellationException
    {
        try {
            $execution->getResult();
        } catch (CancellationException $exception) {
            return $exception;
        }

        $this->fail('The canceled execution must not have a result.');
    }

    private function subagentToolbox(Subagent $subagent, ?EventDispatcher $dispatcher = null): Toolbox
    {
        return new Toolbox([$subagent], (new MemoryToolFactory())->addTool($subagent, 'subagent', 'Asks the subagent'), new ToolCallArgumentResolver(), new NullLogger(), $dispatcher);
    }
}
