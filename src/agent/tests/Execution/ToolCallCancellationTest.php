<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\Execution;

use Amp\DeferredFuture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Exception\CancellationException;
use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Execution\ExecutionStatus;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Agent\MockAgent;
use Symfony\AI\Agent\MultiAgent\Handoff;
use Symfony\AI\Agent\MultiAgent\Handoff\Decision;
use Symfony\AI\Agent\MultiAgent\MultiAgent;
use Symfony\AI\Agent\Speech\SpeechConfiguration;
use Symfony\AI\Agent\SpeechAgent;
use Symfony\AI\Agent\Toolbox\AmpToolExecutor;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\FiberToolExecutor;
use Symfony\AI\Agent\Toolbox\SequentialToolExecutor;
use Symfony\AI\Agent\Toolbox\SuspendableTrait;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolExecutorInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\Agent\TraceableAgent;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Stopwatch\Stopwatch;

use function Amp\async;
use function Amp\delay;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolCallCancellationTest extends TestCase
{
    private const CUT_OFF_ANSWERS = [
        'id1' => 'The tool call was canceled while it was running, its outcome is unknown.',
        'id2' => 'done',
    ];

    #[DataProvider('provideToolExecutors')]
    public function testToolCallsAreNotStartedOnceTheExecutionIsCanceled(ToolExecutorInterface $toolExecutor)
    {
        $execution = null;
        $executed = [];
        $toolbox = $this->cancelingToolbox($execution, $executed);
        $platform = MockPlatformFactory::createPlatform(static fn (): ToolCallResult => new ToolCallResult([
            new ToolCall('id1', 'first'),
            new ToolCall('id2', 'second'),
            new ToolCall('id3', 'third'),
        ]));

        $agent = new Agent($platform, 'gpt-4o', [], [], 'agent', $toolbox, $toolExecutor);
        $execution = $agent->call('Run the tools.');
        iterator_to_array($execution, false);

        $this->assertSame(['first'], $executed);
        $this->assertSame(ExecutionStatus::Cancelled, $execution->getStatus());
    }

    #[DataProvider('provideToolExecutors')]
    public function testApprovedToolCallsAreNotStartedOnceTheExecutionIsCanceled(ToolExecutorInterface $toolExecutor)
    {
        $execution = null;
        $executed = [];
        $toolbox = $this->cancelingToolbox($execution, $executed);

        $agent = new Agent(MockPlatformFactory::createPlatform('Done.'), 'gpt-4o', [], [], 'agent', $toolbox, $toolExecutor);
        $execution = $agent->call(new MessageBag(
            Message::ofUser('Run the tools.'),
            new AssistantMessage(
                (new ToolCall('id1', 'first'))->suspend()->approve(),
                (new ToolCall('id2', 'second'))->suspend()->approve(),
            ),
        ));

        try {
            $execution->getResult();
            $this->fail('The canceled execution must not have a result.');
        } catch (CancellationException $exception) {
            $this->assertSame('Stopped by the user', $exception->getReason());
        }

        $this->assertSame(['first'], $executed);
    }

    #[DataProvider('provideToolExecutors')]
    public function testCanceledRoundIsStored(ToolExecutorInterface $toolExecutor)
    {
        $execution = null;
        $executed = [];
        $toolbox = $this->cancelingToolbox($execution, $executed);
        $platform = MockPlatformFactory::createPlatform(static fn (): ToolCallResult => new ToolCallResult([
            new ToolCall('id1', 'first'),
            new ToolCall('id2', 'second'),
        ]));
        $store = new InMemoryMessageStore();
        $messages = new MessageBag(Message::ofUser('Run the tools.'));

        $agent = new Agent($platform, 'gpt-4o', [], [], 'agent', $toolbox, $toolExecutor, 50, false, null, new ToolResultConverter(), $store);
        $execution = $agent->call($messages);
        iterator_to_array($execution, false);

        $this->assertSame(['id1' => 'done', 'id2' => 'The tool call was canceled and not executed.'], $this->storedAnswers($store, $messages));
    }

    #[DataProvider('provideToolExecutors')]
    public function testCanceledResumedRoundIsStored(ToolExecutorInterface $toolExecutor)
    {
        $execution = null;
        $executed = [];
        $toolbox = $this->cancelingToolbox($execution, $executed);
        $store = new InMemoryMessageStore();
        $first = (new ToolCall('id1', 'first'))->suspend();
        $second = (new ToolCall('id2', 'second'))->suspend();
        $messages = new MessageBag(Message::ofUser('Run the tools.'), new AssistantMessage($first, $second));
        $store->save($messages);

        $agent = new Agent(MockPlatformFactory::createPlatform('Done.'), 'gpt-4o', [], [], 'agent', $toolbox, $toolExecutor, 50, false, null, new ToolResultConverter(), $store);
        $execution = $agent->call($messages->withToolCall($first->approve())->withToolCall($second->approve()));
        iterator_to_array($execution, false);

        $this->assertSame(['id1' => 'done', 'id2' => 'The tool call was canceled and not executed.'], $this->storedAnswers($store, $messages));
    }

    public function testRoundIsStoredWhenCanceledWhileReportingItsResults()
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturnCallback(static fn (ToolCall $toolCall): ToolResult => new ToolResult($toolCall, $toolCall->getName().' done'));
        $platform = MockPlatformFactory::createPlatform(static fn (): ToolCallResult => new ToolCallResult([
            new ToolCall('id1', 'first'),
            new ToolCall('id2', 'second'),
        ]));
        $store = new InMemoryMessageStore();
        $messages = new MessageBag(Message::ofUser('Run the tools.'));

        $agent = new Agent($platform, 'gpt-4o', [], [], 'agent', $toolbox, null, 50, false, null, new ToolResultConverter(), $store);
        $execution = $agent->call($messages);
        foreach ($execution as $update) {
            if ($update instanceof Progress && Progress::STAGE_TOOL_RESULT === $update->getStage()) {
                $execution->cancel();
            }
        }

        $this->assertSame(['id1' => 'first done', 'id2' => 'second done'], $this->storedAnswers($store, $messages));
    }

    public function testCallFailingAfterTheCancellationIsStoredWithUnknownOutcome()
    {
        $execution = null;
        $executed = [];
        $toolbox = $this->cancelingToolbox($execution, $executed, new RuntimeException('Connection lost.'));
        $platform = MockPlatformFactory::createPlatform(static fn (): ToolCallResult => new ToolCallResult([new ToolCall('id1', 'first')]));
        $store = new InMemoryMessageStore();
        $messages = new MessageBag(Message::ofUser('Run the tools.'));

        $agent = new Agent($platform, 'gpt-4o', [], [], 'agent', $toolbox, null, 50, false, null, new ToolResultConverter(), $store);
        $execution = $agent->call($messages);
        iterator_to_array($execution, false);

        $this->assertSame(['id1' => 'The tool call was canceled while it was running, its outcome is unknown.'], $this->storedAnswers($store, $messages));
    }

    public function testApprovedCallFailingAfterTheCancellationStaysOpen()
    {
        $execution = null;
        $executed = [];
        $toolbox = $this->cancelingToolbox($execution, $executed, new RuntimeException('Connection lost.'));
        $store = new InMemoryMessageStore();
        $first = (new ToolCall('id1', 'first'))->suspend();
        $second = (new ToolCall('id2', 'second'))->suspend();
        $messages = new MessageBag(Message::ofUser('Run the tools.'), new AssistantMessage($first, $second));
        $store->save($messages);

        $agent = new Agent(MockPlatformFactory::createPlatform('Done.'), 'gpt-4o', [], [], 'agent', $toolbox, null, 50, false, null, new ToolResultConverter(), $store);
        $execution = $agent->call($messages->withToolCall($first->approve())->withToolCall($second->approve()));
        iterator_to_array($execution, false);

        $this->assertSame(['id2' => 'The tool call was canceled and not executed.'], $this->storedAnswers($store, $messages));
        $open = $store->load($messages->getId())->getOpenToolCalls(ToolCallState::Started);
        $this->assertSame(['id1'], array_map(static fn (ToolCall $toolCall): string => $toolCall->getId(), $open));
    }

    public function testUndecidedCallStaysSuspendedWhenTheRoundIsCanceled()
    {
        $execution = null;
        $executed = [];
        $toolbox = $this->cancelingToolbox($execution, $executed);
        $platform = MockPlatformFactory::createPlatform(static fn (): ToolCallResult => new ToolCallResult([
            new ToolCall('id1', 'first'),
            new ToolCall('id2', 'second'),
            new ToolCall('id3', 'third'),
        ]));
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(ToolCallRequested::class, static function (ToolCallRequested $event): void {
            if ('id2' === $event->getToolCall()->getId()) {
                $event->suspend();
            }
        });
        $store = new InMemoryMessageStore();
        $messages = new MessageBag(Message::ofUser('Run the tools.'));

        $agent = new Agent($platform, 'gpt-4o', [], [], 'agent', $toolbox, null, 50, false, $eventDispatcher, new ToolResultConverter(), $store);
        $execution = $agent->call($messages);
        iterator_to_array($execution, false);

        $this->assertSame(['id1' => 'done', 'id3' => 'The tool call was canceled and not executed.'], $this->storedAnswers($store, $messages));
        $open = $store->load($messages->getId())->getOpenToolCalls(ToolCallState::Suspended);
        $this->assertSame(['id2'], array_map(static fn (ToolCall $toolCall): string => $toolCall->getId(), $open));
    }

    public function testCallFailingWithoutACancellationIsNotStoredAsCanceled()
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willThrowException(new RuntimeException('Connection lost.'));
        $platform = MockPlatformFactory::createPlatform(static fn (): ToolCallResult => new ToolCallResult([new ToolCall('id1', 'first')]));
        $store = new InMemoryMessageStore();
        $messages = new MessageBag(Message::ofUser('Run the tools.'));

        $agent = new Agent($platform, 'gpt-4o', [], [], 'agent', $toolbox, null, 50, false, null, new ToolResultConverter(), $store);

        try {
            $agent->call($messages)->getResult();
            $this->fail('The failure of the tool must not be swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Connection lost.', $exception->getMessage());
        }

        $this->assertSame([], $this->storedAnswers($store, $messages));
    }

    #[DataProvider('provideToolExecutors')]
    public function testFailedSaveOfACanceledRoundIsThePreviousException(ToolExecutorInterface $toolExecutor)
    {
        $execution = null;
        $executed = [];
        $error = new RuntimeException('DB down');

        $execution = $this->createAgent($this->cancelingToolbox($execution, $executed), $this->failingStore($error), $toolExecutor)->call('Run the tools.');

        $this->assertSame($error, $this->cancellationOf($execution)->getPrevious());
        $this->assertSame(ExecutionStatus::Cancelled, $execution->getStatus());
        $this->assertNull($execution->getError());
    }

    public function testFailedSaveOfACanceledResumedRoundIsThePreviousException()
    {
        $execution = null;
        $executed = [];
        $error = new RuntimeException('DB down');
        $toolCall = (new ToolCall('id1', 'first'))->suspend();
        $messages = new MessageBag(Message::ofUser('Run the tools.'), new AssistantMessage($toolCall));

        $agent = $this->createAgent($this->cancelingToolbox($execution, $executed), $this->failingStore($error, $messages));
        $execution = $agent->call($messages->withToolCall($toolCall->approve()));

        $this->assertSame($error, $this->cancellationOf($execution)->getPrevious());
        $this->assertSame(['first'], $executed);
        $this->assertSame(ExecutionStatus::Cancelled, $execution->getStatus());
        $this->assertNull($execution->getError());
    }

    /**
     * @param list<ToolCall> $toolCalls
     */
    #[DataProvider('provideCanceledRounds')]
    public function testFailedConversionOfACanceledRoundIsThePreviousException(array $toolCalls)
    {
        $execution = null;
        $executed = [];
        $toolbox = $this->cancelingToolbox($execution, $executed, null, ["M\xfcller"]);
        $platform = MockPlatformFactory::createPlatform(static fn (): ToolCallResult => new ToolCallResult($toolCalls));

        $agent = new Agent($platform, 'gpt-4o', [], [], 'agent', $toolbox, null, 50, false, null, new ToolResultConverter(), new InMemoryMessageStore());
        $execution = $agent->call('Run the tools.');

        $this->assertSame('Cannot serialize the tool result.', $this->cancellationOf($execution)->getPrevious()?->getMessage());
        $this->assertSame(ExecutionStatus::Cancelled, $execution->getStatus());
        $this->assertNull($execution->getError());
    }

    /**
     * @return iterable<string, array{list<ToolCall>}>
     */
    public static function provideCanceledRounds(): iterable
    {
        yield 'canceled by the last tool' => [[new ToolCall('id1', 'first')]];
        yield 'canceled before the last tool' => [[new ToolCall('id1', 'first'), new ToolCall('id2', 'second')]];
    }

    /**
     * @param \Closure(AgentInterface): AgentInterface $decorate
     */
    #[DataProvider('provideDelegatingAgents')]
    public function testFailedSaveOfADelegatedAgentIsThePreviousException(\Closure $decorate)
    {
        $execution = null;
        $executed = [];
        $error = new RuntimeException('DB down');

        $execution = $decorate($this->createAgent($this->cancelingToolbox($execution, $executed), $this->failingStore($error)))->call('Run the tools.');

        $this->assertSame($error, $this->cancellationOf($execution)->getPrevious());
        $this->assertSame(ExecutionStatus::Cancelled, $execution->getStatus());
    }

    /**
     * @return iterable<string, array{\Closure(AgentInterface): AgentInterface}>
     */
    public static function provideDelegatingAgents(): iterable
    {
        yield 'traceable' => [static fn (AgentInterface $agent): AgentInterface => new TraceableAgent($agent, new MonotonicClock(), new Stopwatch())];
        yield 'speech' => [static fn (AgentInterface $agent): AgentInterface => new SpeechAgent($agent, new SpeechConfiguration())];
        yield 'multi' => [static fn (AgentInterface $agent): AgentInterface => new MultiAgent(
            new Agent(MockPlatformFactory::createPlatform(static fn (): ObjectResult => new ObjectResult(new Decision('agent', 'Runs tools'))), 'gpt-4o'),
            [new Handoff($agent, ['tools'])],
            new MockAgent([], 'fallback'),
        )];
        yield 'nested' => [static fn (AgentInterface $agent): AgentInterface => new TraceableAgent(new SpeechAgent($agent, new SpeechConfiguration()), new MonotonicClock(), new Stopwatch())];
    }

    public function testFailedSaveReachesTheLoopThatIsLeftAfterTheCancellation()
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturnCallback(static fn (ToolCall $toolCall): ToolResult => new ToolResult($toolCall, 'done'));
        $error = new RuntimeException('DB down');
        $execution = $this->createAgent($toolbox, $this->failingStore($error))->call('Run the tools.');

        $thrown = null;
        try {
            foreach ($execution as $update) {
                if ($update instanceof Progress && Progress::STAGE_TOOL_RESULT === $update->getStage()) {
                    $execution->cancel();
                    break;
                }
            }
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }

        $this->assertSame($error, $thrown);
        $this->assertSame($error, $this->cancellationOf($execution)->getPrevious());
    }

    public function testFailingToolIsNotThePreviousExceptionOfTheCancellation()
    {
        $execution = null;
        $executed = [];
        $toolbox = $this->cancelingToolbox($execution, $executed, new RuntimeException('Connection lost.'));

        $execution = $this->createAgent($toolbox, new InMemoryMessageStore())->call('Run the tools.');

        $this->assertNull($this->cancellationOf($execution)->getPrevious());
    }

    public function testFiberExecutorDropsSuspendedTools()
    {
        $events = [];
        $execution = null;
        $toolbox = $this->suspendingToolbox($execution, $events, static fn () => \Fiber::suspend());
        $store = new InMemoryMessageStore();
        $messages = new MessageBag(Message::ofUser('Run the tools.'));

        $execution = $this->agentRequestingTwoTools($toolbox, new FiberToolExecutor(), $store)->call($messages);
        iterator_to_array($execution, false);

        // unwound, so the tool frees its resources before the round is stored
        $this->assertSame(['waiting started', 'canceling started', 'waiting closed'], $events);
        $this->assertSame(self::CUT_OFF_ANSWERS, $this->storedAnswers($store, $messages));
    }

    #[DataProvider('provideConcurrentToolExecutors')]
    public function testWaitingForTheEventLoopEndsWithTheCancellation(ToolExecutorInterface $toolExecutor, bool $inLoop)
    {
        $events = [];
        $execution = null;
        $release = new DeferredFuture();
        $toolbox = $this->suspendingToolbox($execution, $events, static fn () => $release->getFuture()->await());
        // referenced, so the loop has something to wait for
        $timer = EventLoop::delay(2, static fn () => $release->complete());
        $store = new InMemoryMessageStore();
        $messages = new MessageBag(Message::ofUser('Run the tools.'));

        $execution = $this->agentRequestingTwoTools($toolbox, $toolExecutor, $store)->call($messages);
        $run = static fn (): array => iterator_to_array($execution, false);
        $inLoop ? async($run)->await() : $run();

        $this->assertNotContains('waiting closed', $events);
        $this->assertSame(ExecutionStatus::Cancelled, $execution->getStatus());
        $this->assertSame(self::CUT_OFF_ANSWERS, $this->storedAnswers($store, $messages));

        EventLoop::cancel($timer);
        // the abandoned tool ends on the loop, its late error must not reach the loop's error handler
        $release->error(new RuntimeException('Too late.'));
        delay(0.02);

        $this->assertSame(['waiting started', 'canceling started', 'waiting closed'], $events);
    }

    public function testCancellationFromTheEventLoopEndsTheWaitOfTheFiberExecutor()
    {
        $events = [];
        $canceledByTool = null;
        $release = new DeferredFuture();
        $toolbox = $this->suspendingToolbox($canceledByTool, $events, static fn () => $release->getFuture()->await());
        // the timer only ends the tool if the executor waits for it
        $timer = EventLoop::delay(2, static fn () => $release->complete());
        $store = new InMemoryMessageStore();
        $messages = new MessageBag(Message::ofUser('Run the tools.'));

        $execution = $this->agentRequestingTwoTools($toolbox, new FiberToolExecutor(), $store)->call($messages);
        EventLoop::delay(0.05, static fn () => $execution->cancel());
        iterator_to_array($execution, false);

        $this->assertNotContains('waiting closed', $events);
        $this->assertSame(self::CUT_OFF_ANSWERS, $this->storedAnswers($store, $messages));

        EventLoop::cancel($timer);
        $release->complete();
        delay(0.02);
    }

    public function testSuspendedToolRunsToItsEndInTheEventLoop()
    {
        $tool = new class {
            use SuspendableTrait;

            public function suspendOnce(): void
            {
                $this->suspend();
            }
        };
        $events = [];
        $execution = null;
        $returned = new DeferredFuture();
        // the deadline only ends the tool if the executor waits for it
        $deadline = microtime(true) + 2;
        $toolbox = $this->suspendingToolbox($execution, $events, static function () use ($tool, $returned, $deadline): void {
            while (!$returned->isComplete() && microtime(true) < $deadline) {
                $tool->suspendOnce();
            }
        });
        $store = new InMemoryMessageStore();
        $messages = new MessageBag(Message::ofUser('Run the tools.'));

        $execution = $this->agentRequestingTwoTools($toolbox, new FiberToolExecutor(), $store)->call($messages);
        async(static fn (): array => iterator_to_array($execution, false))->await();
        $returned->complete();

        $this->assertNotContains('waiting closed', $events);
        $this->assertSame(self::CUT_OFF_ANSWERS, $this->storedAnswers($store, $messages));

        delay(0.02);

        $this->assertSame(['waiting started', 'canceling started', 'waiting finished', 'waiting closed'], $events);
        $this->assertSame(self::CUT_OFF_ANSWERS, $this->storedAnswers($store, $messages));
    }

    /**
     * @return iterable<string, array{ToolExecutorInterface, bool}>
     */
    public static function provideConcurrentToolExecutors(): iterable
    {
        yield 'fiber outside of the event loop' => [new FiberToolExecutor(), false];
        yield 'fiber inside of the event loop' => [new FiberToolExecutor(), true];
        yield 'amp outside of the event loop' => [new AmpToolExecutor(), false];
        yield 'amp inside of the event loop' => [new AmpToolExecutor(), true];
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

    private function createAgent(ToolboxInterface $toolbox, MessageStoreInterface $store, ?ToolExecutorInterface $toolExecutor = null): Agent
    {
        $platform = MockPlatformFactory::createPlatform(static fn (): ToolCallResult => new ToolCallResult([new ToolCall('id1', 'first')]));

        return new Agent($platform, 'gpt-4o', [], [], 'agent', $toolbox, $toolExecutor, 50, false, null, new ToolResultConverter(), $store);
    }

    private function failingStore(\Throwable $error, MessageBag $stored = new MessageBag()): MessageStoreInterface
    {
        $store = $this->createStub(MessageStoreInterface::class);
        $store->method('load')->willReturn($stored);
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

    /**
     * @param list<string> $executed
     */
    private function cancelingToolbox(?ExecutionInterface &$execution, array &$executed, ?\Throwable $error = null, mixed $result = 'done'): ToolboxInterface
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturnCallback(static function (ToolCall $toolCall) use (&$execution, &$executed, $error, $result): ToolResult {
            $executed[] = $toolCall->getName();
            $execution?->cancel('Stopped by the user');

            if (null !== $error) {
                throw $error;
            }

            return new ToolResult($toolCall, $result);
        });

        return $toolbox;
    }

    /**
     * The first tool waits, the second one cancels the execution.
     *
     * @param list<string>      $events
     * @param \Closure(): mixed $wait
     */
    private function suspendingToolbox(?ExecutionInterface &$execution, array &$events, \Closure $wait): ToolboxInterface
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturnCallback(static function (ToolCall $toolCall) use (&$execution, &$events, $wait): ToolResult {
            $events[] = $toolCall->getName().' started';

            if ('waiting' === $toolCall->getName()) {
                try {
                    $wait();
                    $events[] = 'waiting finished';
                } finally {
                    $events[] = 'waiting closed';
                }
            } else {
                $execution?->cancel();
            }

            return new ToolResult($toolCall, 'done');
        });

        return $toolbox;
    }

    private function agentRequestingTwoTools(ToolboxInterface $toolbox, ToolExecutorInterface $toolExecutor, InMemoryMessageStore $store): Agent
    {
        $platform = MockPlatformFactory::createPlatform(static fn (): ToolCallResult => new ToolCallResult([
            new ToolCall('id1', 'waiting'),
            new ToolCall('id2', 'canceling'),
        ]));

        return new Agent($platform, 'gpt-4o', [], [], 'agent', $toolbox, $toolExecutor, 50, false, null, new ToolResultConverter(), $store);
    }

    /**
     * @return array<string, string|null> keyed by tool call id
     */
    private function storedAnswers(InMemoryMessageStore $store, MessageBag $messages): array
    {
        $answers = [];
        foreach ($store->load($messages->getId())->getMessages() as $message) {
            if ($message instanceof ToolCallMessage) {
                $answers[$message->getToolCall()->getId()] = $message->asText();
            }
        }

        return $answers;
    }
}
