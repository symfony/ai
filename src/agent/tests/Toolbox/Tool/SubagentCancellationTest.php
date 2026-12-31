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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Exception\CancellationException;
use Symfony\AI\Agent\Execution\Cancellation;
use Symfony\AI\Agent\Execution\CancellationInterface;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Execution\ExecutionStatus;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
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
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\EventDispatcher\EventDispatcher;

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

    public function testCallbacksEndWithTheirToolCall()
    {
        $cancellation = new Cancellation();
        $calls = [];

        $cancellation->duringToolCall(static function (CancellationInterface $finished) use (&$calls): void {
            $finished->onRequest(static function () use (&$calls): void {
                $calls[] = 'finished';
            });
        });
        $cancellation->duringToolCall(static function (CancellationInterface $running) use ($cancellation, &$calls): void {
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
    private function subagent(): Subagent
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturnCallback(function (ToolCall $toolCall): ToolResult {
            $this->steps[] = $toolCall->getName();
            $this->execution?->cancel('Stopped by the user');

            return new ToolResult($toolCall, 'done');
        });

        $platform = MockPlatformFactory::createPlatform(function (): ToolCallResult|TextResult {
            $this->steps[] = 'model';

            return ['model'] === $this->steps
                ? new ToolCallResult([new ToolCall('inner1', 'first'), new ToolCall('inner2', 'second')])
                : new TextResult('Done.');
        });

        return new Subagent(new Agent($platform, 'gpt-4o', [], [], 'subagent', $toolbox));
    }

    private function subagentToolbox(Subagent $subagent, ?EventDispatcher $dispatcher = null): Toolbox
    {
        return new Toolbox([$subagent], (new MemoryToolFactory())->addTool($subagent, 'subagent', 'Asks the subagent'), new ToolCallArgumentResolver(), new NullLogger(), $dispatcher);
    }
}
