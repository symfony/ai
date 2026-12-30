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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Exception\CancellationException;
use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Execution\ExecutionStatus;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Agent\Toolbox\AmpToolExecutor;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\FiberToolExecutor;
use Symfony\AI\Agent\Toolbox\SequentialToolExecutor;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolExecutorInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolCallCancellationTest extends TestCase
{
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
     * @param list<string> $executed
     */
    private function cancelingToolbox(?ExecutionInterface &$execution, array &$executed, ?\Throwable $error = null): ToolboxInterface
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturnCallback(static function (ToolCall $toolCall) use (&$execution, &$executed, $error): ToolResult {
            $executed[] = $toolCall->getName();
            $execution?->cancel('Stopped by the user');

            if (null !== $error) {
                throw $error;
            }

            return new ToolResult($toolCall, 'done');
        });

        return $toolbox;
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
