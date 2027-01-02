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
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Agent\Execution\Event\PreModelRequest;
use Symfony\AI\Agent\Execution\ExecutionStatus;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRoundExecuted;
use Symfony\AI\Agent\Toolbox\Event\ToolExecutionFailed;
use Symfony\AI\Agent\Toolbox\Event\ToolExecutionSucceeded;
use Symfony\AI\Agent\Toolbox\Event\ToolResultConverted;
use Symfony\AI\Agent\Toolbox\FaultTolerantToolbox;
use Symfony\AI\Agent\Toolbox\Tool\Subagent;
use Symfony\AI\Agent\Toolbox\Tool\SuspendedDelegation;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolver;
use Symfony\AI\Agent\Toolbox\ToolFactory\MemoryToolFactory;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class SubagentSuspensionTest extends TestCase
{
    /**
     * @var list<array<string, mixed>> the arguments of the executed "delete" calls
     */
    private array $deleted = [];

    /**
     * @return iterable<string, array{MessageStoreInterface|null, MessageStoreInterface|null}>
     */
    public static function provideMessageStores(): iterable
    {
        yield 'without message store' => [null, null];
        yield 'stored by the agent' => [new InMemoryMessageStore(), null];
        yield 'stored by both agents' => [new InMemoryMessageStore(), new InMemoryMessageStore()];
    }

    #[DataProvider('provideMessageStores')]
    public function testApprovedToolCallOfTheSubagentContinuesBothAgents(?MessageStoreInterface $store, ?MessageStoreInterface $subagentStore)
    {
        $agent = $this->agent($this->janitor([
            new ToolCallResult([new ToolCall('inner', 'delete', ['path' => 'a.txt'])]),
            new TextResult('a.txt is gone.'),
        ], $subagentStore), [
            new ToolCallResult([new ToolCall('outer', 'janitor', ['message' => 'Delete a.txt'])]),
            new TextResult('All clean.'),
        ], $store);

        $execution = $agent->call(new MessageBag(Message::ofUser('Clean up')));
        $execution->getResult();

        $this->assertTrue($execution->isSuspended());
        [$outer] = $execution->getPendingToolCalls();
        $this->assertSame('outer', $outer->getId());
        $this->assertSame('The agent "janitor" waits for a decision on its calls of "delete".', $outer->getReason());
        $this->assertSame([], $this->deleted);

        $resumed = $agent->call($execution->getMessages()->withToolCall($this->approve($outer, 'inner')));

        $this->assertSame('All clean.', $resumed->getContent());
        $this->assertSame([['path' => 'a.txt']], $this->deleted);
        $this->assertSame('a.txt is gone.', $this->answer($resumed->getMessages()));
    }

    #[DataProvider('provideMessageStores')]
    public function testSubagentCanSuspendAgainAfterADecision(?MessageStoreInterface $store, ?MessageStoreInterface $subagentStore)
    {
        $agent = $this->agent($this->janitor([
            new ToolCallResult([new ToolCall('inner1', 'delete', ['path' => 'a.txt'])]),
            new ToolCallResult([new ToolCall('inner2', 'delete', ['path' => 'b.txt'])]),
            new TextResult('Both are gone.'),
        ], $subagentStore), [
            new ToolCallResult([new ToolCall('outer', 'janitor', ['message' => 'Delete both'])]),
            new TextResult('All clean.'),
        ], $store);

        $first = $agent->call(new MessageBag(Message::ofUser('Clean up')));
        $first->getResult();

        $second = $agent->call($first->getMessages()->withToolCall($this->approve($first->getPendingToolCalls()[0], 'inner1')));
        $second->getResult();

        $this->assertTrue($second->isSuspended());
        $this->assertSame([['path' => 'a.txt']], $this->deleted);
        [$outer] = $second->getMessages()->getOpenToolCalls(ToolCallState::Suspended);

        $third = $agent->call($second->getMessages()->withToolCall($this->approve($outer, 'inner2')));

        $this->assertSame('All clean.', $third->getContent());
        $this->assertSame([['path' => 'a.txt'], ['path' => 'b.txt']], $this->deleted);
    }

    public function testDecisionsOfTheSubagentCanBeMadeOneByOne()
    {
        $store = new InMemoryMessageStore();
        $agent = $this->agent($this->janitor([
            new ToolCallResult([new ToolCall('inner1', 'delete', ['path' => 'a.txt']), new ToolCall('inner2', 'delete', ['path' => 'b.txt'])]),
            new TextResult('Kept b.txt.'),
        ]), [
            new ToolCallResult([new ToolCall('outer', 'janitor', ['message' => 'Delete both'])]),
            new TextResult('Done.'),
        ], $store);

        $execution = $agent->call(new MessageBag(Message::ofUser('Clean up')));
        $execution->getResult();
        $id = $execution->getMessages()->getId();

        [$outer] = $store->load($id)->getOpenToolCalls(ToolCallState::Suspended);
        $store->save($store->load($id)->withToolCall($this->approve($outer, 'inner1')));

        [$outer] = $store->load($id)->getOpenToolCalls(ToolCallState::Suspended);
        $delegation = $outer->getDelegation();
        [$inner] = $delegation->getOpenToolCalls(ToolCallState::Suspended);
        $this->assertSame('inner2', $inner->getId());
        $store->save($store->load($id)->withToolCall($outer->withDelegation($delegation->withToolCall($inner->reject('Keep it.')))));

        $this->assertSame([], $store->load($id)->getOpenToolCalls(ToolCallState::Suspended));
        $this->assertSame('Done.', $agent->call($store->load($id))->getContent());
        $this->assertSame([['path' => 'a.txt']], $this->deleted);
    }

    public function testApprovedCallOfAnInputProcessorCanWaitForItsSubagent()
    {
        $subagent = new Subagent($this->janitor([new ToolCallResult([new ToolCall('inner1', 'delete', ['path' => 'a.txt'])])]));
        $toolbox = new Toolbox([$subagent], (new MemoryToolFactory())->addTool($subagent, 'janitor', 'A subagent'));
        $processor = new class implements InputProcessorInterface {
            public function processInput(Input $input): void
            {
                $toolCall = (new ToolCall('outer', 'janitor', ['message' => 'Delete a.txt']))->suspend()->approve();
                $input->setMessageBag($input->getMessageBag()->with(new AssistantMessage($toolCall)));
            }
        };

        $execution = (new Agent(MockPlatformFactory::createPlatform('Done.'), 'gpt-4', [$processor], [], 'agent', $toolbox))->call('Clean up');
        $execution->getResult();

        $this->assertTrue($execution->isSuspended());
        $this->assertSame('outer', $execution->getPendingToolCalls()[0]->getId());
        $this->assertNotNull($execution->getPendingToolCalls()[0]->getDelegation());
    }

    public function testRejectingTheCallOfTheSubagentLeavesItsToolCallsBehind()
    {
        $agent = $this->agent($this->janitor([
            new ToolCallResult([new ToolCall('inner', 'delete', ['path' => 'a.txt'])]),
        ]), [
            new ToolCallResult([new ToolCall('outer', 'janitor', ['message' => 'Delete a.txt'])]),
            new TextResult('Okay, I keep it.'),
        ], new InMemoryMessageStore());

        $execution = $agent->call(new MessageBag(Message::ofUser('Clean up')));
        $execution->getResult();
        $resumed = $agent->call($execution->getMessages()->withToolCall($execution->getPendingToolCalls()[0]->reject('Not now.')));

        $this->assertSame('Okay, I keep it.', $resumed->getContent());
        $this->assertSame('Not now.', $this->answer($resumed->getMessages()));
        $this->assertSame([], $this->deleted);
    }

    public function testSubagentOfASubagentCanSuspend()
    {
        $janitor = $this->janitor([
            new ToolCallResult([new ToolCall('inner', 'delete', ['path' => 'a.txt'])]),
            new TextResult('a.txt is gone.'),
        ]);
        $manager = $this->agent($janitor, [
            new ToolCallResult([new ToolCall('middle', 'janitor', ['message' => 'Delete a.txt'])]),
            new TextResult('The janitor is done.'),
        ], null, 'manager');
        $agent = $this->agent($manager, [
            new ToolCallResult([new ToolCall('outer', 'manager', ['message' => 'Clean up'])]),
            new TextResult('All clean.'),
        ], new InMemoryMessageStore());

        $execution = $agent->call(new MessageBag(Message::ofUser('Clean up')));
        $execution->getResult();

        [$outer] = $execution->getPendingToolCalls();
        [$middle] = $outer->getDelegation()->getOpenToolCalls(ToolCallState::Suspended);
        $outer = $outer->withDelegation($outer->getDelegation()->withToolCall($this->approve($middle, 'inner')));

        $this->assertSame('All clean.', $agent->call($execution->getMessages()->withToolCall($outer))->getContent());
        $this->assertSame([['path' => 'a.txt']], $this->deleted);
    }

    #[DataProvider('provideMessageStores')]
    public function testSubagentOfASubagentCanSuspendAgainAfterADecision(?MessageStoreInterface $store, ?MessageStoreInterface $subagentStore)
    {
        $janitor = $this->janitor([
            new ToolCallResult([new ToolCall('inner1', 'delete', ['path' => 'a.txt'])]),
            new ToolCallResult([new ToolCall('inner2', 'delete', ['path' => 'b.txt'])]),
            new TextResult('Both are gone.'),
        ]);
        $manager = $this->agent($janitor, [
            new ToolCallResult([new ToolCall('middle', 'janitor', ['message' => 'Delete both'])]),
            new TextResult('The janitor is done.'),
        ], $subagentStore, 'manager');
        $agent = $this->agent($manager, [
            new ToolCallResult([new ToolCall('outer', 'manager', ['message' => 'Clean up'])]),
            new TextResult('All clean.'),
        ], $store);

        $execution = $agent->call(new MessageBag(Message::ofUser('Clean up')));
        $execution->getResult();

        foreach (['inner1', 'inner2'] as $innerId) {
            $this->assertTrue($execution->isSuspended());
            [$outer] = $execution->getPendingToolCalls();
            [$middle] = $outer->getDelegation()->getOpenToolCalls(ToolCallState::Suspended);
            $outer = $outer->withDelegation($outer->getDelegation()->withToolCall($this->approve($middle, $innerId)));

            $execution = $agent->call($execution->getMessages()->withToolCall($outer));
            $execution->getResult();
        }

        $this->assertSame('All clean.', $execution->getContent());
        $this->assertSame([['path' => 'a.txt'], ['path' => 'b.txt']], $this->deleted);
    }

    #[DataProvider('provideMessageStores')]
    public function testSubagentCanContinueInABranchBeforeItSuspendsAgain(?MessageStoreInterface $store, ?MessageStoreInterface $subagentStore)
    {
        $janitor = $this->janitor([
            new ToolCallResult([new ToolCall('inner1', 'delete', ['path' => 'a.txt'])]),
            new ToolCallResult([new ToolCall('inner2', 'delete', ['path' => 'b.txt'])]),
            new TextResult('Both are gone.'),
        ], $subagentStore, static function (PreModelRequest $event): void {
            $messages = $event->getMessages()->getMessages();
            if (\count($messages) > 1) {
                $event->continueIn($event->getMessages()->branch($messages[array_key_last($messages)]->getId(), Message::ofUser('Summary')));
            }
        });
        $agent = $this->agent($janitor, [
            new ToolCallResult([new ToolCall('outer', 'janitor', ['message' => 'Delete both'])]),
            new TextResult('All clean.'),
        ], $store);

        $execution = $agent->call(new MessageBag(Message::ofUser('Clean up')));
        $execution->getResult();
        $delegation = $execution->getPendingToolCalls()[0]->getDelegation();

        $approve = static fn (ToolCall $toolCall): ToolCall => $toolCall->approve();
        $execution = $agent->call($execution->getMessages()->withDecidedToolCalls($approve));
        $execution->getResult();

        $this->assertTrue($execution->isSuspended());
        $branch = $execution->getPendingToolCalls()[0]->getDelegation();
        $this->assertTrue($delegation->getId()->equals($branch->getParent()?->getConversationId()));

        $this->assertSame('All clean.', $agent->call($execution->getMessages()->withDecidedToolCalls($approve))->getContent());
        $this->assertSame([['path' => 'a.txt'], ['path' => 'b.txt']], $this->deleted);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideStagesToCancelAt(): iterable
    {
        yield 'before the next tool call' => [Progress::STAGE_TOOL_CALL];
        yield 'while reporting the results' => [Progress::STAGE_TOOL_RESULT];
    }

    #[DataProvider('provideStagesToCancelAt')]
    public function testResumedCallOfTheSubagentStaysSuspendedWhenTheRoundIsCanceled(string $stage)
    {
        $store = new InMemoryMessageStore();
        $first = (new ToolCall('outer1', 'janitor', ['message' => 'Delete a.txt']))->suspend();
        $second = (new ToolCall('outer2', 'janitor', ['message' => 'List the files']))->suspend();
        $messages = new MessageBag(Message::ofUser('Clean up'), new AssistantMessage($first, $second));
        $store->save($messages);

        $agent = $this->agent($this->janitor([
            new ToolCallResult([new ToolCall('inner', 'delete', ['path' => 'a.txt'])]),
            new TextResult('Only a.txt.'),
        ]), [], $store);

        $execution = $agent->call($messages->withToolCall($first->approve())->withToolCall($second->approve()));
        foreach ($execution as $update) {
            if (!$update instanceof Progress || $stage !== $update->getStage()) {
                continue;
            }

            $payload = $update->getPayload();
            $toolCall = $payload instanceof ToolCallMessage ? $payload->getToolCall() : $payload;
            if ('outer2' === $toolCall->getId()) {
                $execution->cancel();
            }
        }

        $this->assertSame(ExecutionStatus::Cancelled, $execution->getStatus());
        $open = $store->load($messages->getId())->getOpenToolCalls();
        $this->assertCount(1, $open);
        $this->assertSame('outer1', $open[0]->getId());
        $this->assertTrue($open[0]->isSuspended());
        $this->assertNotNull($open[0]->getDelegation());
    }

    public function testConversationOfTheSubagentIsNotRepeatedByTheAnswer()
    {
        $agent = $this->agent($this->janitor([
            new ToolCallResult([new ToolCall('inner', 'delete', ['path' => 'a.txt'])]),
            new TextResult('a.txt is gone.'),
        ]), [
            new ToolCallResult([new ToolCall('outer', 'janitor', ['message' => 'Delete a.txt'])]),
            new TextResult('All clean.'),
        ]);

        $execution = $agent->call(new MessageBag(Message::ofUser('Clean up')));
        $execution->getResult();
        $messages = $agent->call($execution->getMessages()->withToolCall($this->approve($execution->getPendingToolCalls()[0], 'inner')))->getMessages()->getMessages();

        $this->assertInstanceOf(AssistantMessage::class, $messages[1]);
        $this->assertNotNull($messages[1]->getToolCalls()[0]->getDelegation());
        $this->assertInstanceOf(ToolCallMessage::class, $messages[2]);
        $this->assertNull($messages[2]->getToolCall()->getDelegation());
    }

    public function testCallOfTheSubagentSucceedsOnlyOnceItsToolCallsAreDecided()
    {
        $subagent = new Subagent($this->janitor([
            new ToolCallResult([new ToolCall('inner', 'delete', ['path' => 'a.txt'])]),
            new TextResult('a.txt is gone.'),
        ]));

        $results = [];
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(ToolExecutionSucceeded::class, static function (ToolExecutionSucceeded $event) use (&$results): void {
            $results[] = $event->getResult()->getResult();
        });
        $toolbox = new Toolbox([$subagent], (new MemoryToolFactory())->addTool($subagent, 'janitor', 'A subagent'), new ToolCallArgumentResolver(), new NullLogger(), $eventDispatcher);

        $toolCall = new ToolCall('outer', 'janitor', ['message' => 'Delete a.txt']);
        $delegation = $toolbox->execute($toolCall)->getResult();

        $this->assertInstanceOf(SuspendedDelegation::class, $delegation);

        $toolbox->execute($this->approve($toolCall->delegate($delegation->getMessages()), 'inner'));

        $this->assertSame(['a.txt is gone.'], $results);
    }

    public function testCallWithoutIdFailsInsteadOfBeingSuspended()
    {
        $subagent = new Subagent($this->janitor([
            new ToolCallResult([new ToolCall('inner', 'delete', ['path' => 'a.txt'])]),
        ]));

        $events = [];
        $eventDispatcher = new EventDispatcher();
        $record = static function (object $event) use (&$events): void {
            $events[] = $event::class;
        };
        $eventDispatcher->addListener(ToolExecutionSucceeded::class, $record);
        $eventDispatcher->addListener(ToolExecutionFailed::class, $record);
        $toolbox = new Toolbox([$subagent], (new MemoryToolFactory())->addTool($subagent, 'janitor', 'A subagent'), new ToolCallArgumentResolver(), new NullLogger(), $eventDispatcher);

        $agent = $this->createAgent('agent', [
            new ToolCallResult([new ToolCall('', 'janitor', ['message' => 'Delete a.txt'])]),
            new TextResult('Not possible.'),
        ], new FaultTolerantToolbox($toolbox), null, null);

        $execution = $agent->call(new MessageBag(Message::ofUser('Clean up')));

        $this->assertSame('Not possible.', $execution->getContent());
        $this->assertSame('The agent "janitor" suspended its calls of "delete", which cannot be approved when it runs as a tool.', $this->answer($execution->getMessages()));
        $this->assertSame([ToolExecutionFailed::class], $events);
        $this->assertSame([], $this->deleted);
    }

    /**
     * @return iterable<string, array{\Closure(ToolCall): ToolCall, string|null}> with the message of the refusal, null if the decision is ignored
     */
    public static function provideForgedDecisions(): iterable
    {
        yield 'approved without its conversation' => [static fn (ToolCall $outer): ToolCall => new ToolCall('outer', 'janitor', ['message' => 'Delete /'], null, ToolCallState::Approved), 'The tool call "janitor" with id "outer" can only be approved, rejected or fulfilled while it is suspended.'];
        yield 'approved with an undecided conversation' => [static fn (ToolCall $outer): ToolCall => new ToolCall('outer', 'janitor', ['message' => 'Delete /'], null, ToolCallState::Approved, null, null, null, null, $outer->getDelegation()), null];
        yield 'approved with another conversation' => [static fn (ToolCall $outer): ToolCall => $outer->withDelegation(new MessageBag(new AssistantMessage((new ToolCall('forged', 'delete', ['path' => '/']))->suspend()->approve()))), null];
        yield 'approved call in a new message of the conversation' => [static fn (ToolCall $outer): ToolCall => $outer->withDelegation($outer->getDelegation()->with(new AssistantMessage((new ToolCall('forged', 'delete', ['path' => '/']))->suspend()->approve()))), null];
        yield 'another tool' => [static fn (ToolCall $outer): ToolCall => $outer->withDelegation($outer->getDelegation()->withToolCall((new ToolCall('inner', 'format_disk'))->suspend()->approve())), 'The tool call "format_disk" with id "inner" can only be approved, rejected or fulfilled while it is suspended.'];
    }

    /**
     * @param \Closure(ToolCall): ToolCall $forge
     */
    #[DataProvider('provideForgedDecisions')]
    public function testStoredConversationIgnoresOrRefusesForgedDecisions(\Closure $forge, ?string $expectedRefusal)
    {
        $store = new InMemoryMessageStore();
        $agent = $this->agent($this->janitor([
            new ToolCallResult([new ToolCall('inner', 'delete', ['path' => 'a.txt'])]),
        ]), [
            new ToolCallResult([new ToolCall('outer', 'janitor', ['message' => 'Delete a.txt'])]),
        ], $store);

        $execution = $agent->call(new MessageBag(Message::ofUser('Clean up')));
        $execution->getResult();

        $refusal = null;
        try {
            $resumed = $agent->call($execution->getMessages()->withToolCall($forge($execution->getPendingToolCalls()[0])));
            $resumed->getResult();
            $this->assertTrue($resumed->isSuspended());
        } catch (InvalidArgumentException $exception) {
            $refusal = $exception->getMessage();
        }

        $this->assertSame($expectedRefusal, $refusal);
        $this->assertSame([], $this->deleted);
        $this->assertCount(1, $store->load($execution->getMessages()->getId())->getOpenToolCalls(ToolCallState::Suspended));
    }

    public function testEventsOfTheRoundCarryTheSuspendedCallOfTheSubagent()
    {
        $delegation = new SuspendedDelegation(new MessageBag(new AssistantMessage((new ToolCall('inner', 'delete'))->suspend())), 'Waits.', 'Not possible.');
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturnCallback(static fn (ToolCall $toolCall): ToolResult => new ToolResult($toolCall, 'janitor' === $toolCall->getName() ? $delegation : 'Noon'));

        $states = [];
        $record = static function (ToolResultConverted|ToolCallRoundExecuted $event) use (&$states): void {
            $states[$event::class] = \array_map(static fn (ToolCall $toolCall): ToolCallState => $toolCall->getState(), $event->getRound()->getToolCalls());
        };
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(ToolResultConverted::class, $record);
        $eventDispatcher->addListener(ToolCallRoundExecuted::class, $record);

        $this->createAgent('agent', [new ToolCallResult([new ToolCall('outer', 'janitor'), new ToolCall('clock', 'clock')])], $toolbox, $eventDispatcher, null)->call('Clean up')->getResult();

        $expected = [ToolCallState::Suspended, ToolCallState::Requested];
        $this->assertSame([ToolResultConverted::class => $expected, ToolCallRoundExecuted::class => $expected], $states);
    }

    private function approve(ToolCall $outer, string $innerId): ToolCall
    {
        $delegation = $outer->getDelegation();
        $this->assertInstanceOf(MessageBag::class, $delegation);

        foreach ($delegation->getOpenToolCalls(ToolCallState::Suspended) as $inner) {
            if ($innerId === $inner->getId()) {
                return $outer->withDelegation($delegation->withToolCall($inner->approve()));
            }
        }

        $this->fail(\sprintf('The subagent does not wait for a decision on "%s".', $innerId));
    }

    private function answer(MessageBag $messages): ?string
    {
        foreach ($messages->getMessages() as $message) {
            if ($message instanceof ToolCallMessage) {
                return $message->asText();
            }
        }

        return null;
    }

    /**
     * An agent whose calls of the tool "delete" need approval.
     *
     * @param list<ResultInterface> $results
     */
    private function janitor(array $results, ?MessageStoreInterface $store = null, ?\Closure $onModelRequest = null): AgentInterface
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturnCallback(function (ToolCall $toolCall): ToolResult {
            $this->deleted[] = $toolCall->getArguments();

            return new ToolResult($toolCall, 'Deleted.');
        });

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(ToolCallRequested::class, static function (ToolCallRequested $event): void {
            $event->suspend();
        });

        if (null !== $onModelRequest) {
            $eventDispatcher->addListener(PreModelRequest::class, $onModelRequest);
        }

        return $this->createAgent('janitor', $results, $toolbox, $eventDispatcher, $store);
    }

    /**
     * @param list<ResultInterface> $results
     */
    private function agent(AgentInterface $agent, array $results, ?MessageStoreInterface $store = null, string $name = 'agent'): AgentInterface
    {
        $subagent = new Subagent($agent);
        $toolbox = new Toolbox([$subagent], (new MemoryToolFactory())->addTool($subagent, $agent->getName(), 'A subagent'));

        return $this->createAgent($name, $results, $toolbox, null, $store);
    }

    /**
     * @param list<ResultInterface> $results
     */
    private function createAgent(string $name, array $results, ToolboxInterface $toolbox, ?EventDispatcher $eventDispatcher, ?MessageStoreInterface $store): AgentInterface
    {
        $platform = MockPlatformFactory::createPlatform(static function () use (&$results): ResultInterface {
            return array_shift($results) ?? throw new \LogicException('Unexpected model request.');
        });

        return new Agent($platform, 'gpt-4', [], [], $name, $toolbox, null, 50, false, $eventDispatcher, new ToolResultConverter(), $store);
    }
}
