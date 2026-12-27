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

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Exception\ConflictException;
use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Agent\Exception\LogicException;
use Symfony\AI\Agent\Execution\Event\PreModelRequest;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessor\SystemPromptInputProcessor;
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\Agent\MessageStore\ConversationChain;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Agent\Toolbox\Event\ToolCallsExecuted;
use Symfony\AI\Agent\Toolbox\Event\ToolCallsRequested;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Message\ToolCallStatus;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Uid\Uuid;

final class BranchTest extends TestCase
{
    /**
     * @var list<list<string|null>>
     */
    private array $requests = [];

    private InMemoryMessageStore $store;
    private EventDispatcher $eventDispatcher;
    private ?ExecutionInterface $running = null;

    protected function setUp(): void
    {
        $this->requests = [];
        $this->store = new InMemoryMessageStore();
        $this->eventDispatcher = new EventDispatcher();
    }

    public function testTheRunContinuesInTheBranchAndTheParentStaysAsItIs()
    {
        $this->compactOnce();
        $id = Uuid::v7();

        $execution = $this->agent()->call(MessageBag::forId($id, 'First'));

        $this->assertSame('Answer 2', $execution->getContent());
        $this->assertSame([['First'], ['Summary']], $this->requests);

        $parent = $this->store->load($id);
        $branch = $execution->getMessages();
        $this->assertCount(3, $parent);
        $this->assertTrue($branch->getId()->equals($parent->getContinuation()));
        $this->assertTrue($id->equals($branch->getParent()?->getConversationId()));
        $this->assertSame($branch, $this->store->load($branch->getId()));
        $this->assertSame(['Summary', 'Answer 2'], $this->texts($branch));
    }

    public function testTheAgentFollowsTheContinuationOfTheKnownId()
    {
        $this->compactOnce();
        $agent = $this->agent();
        $id = Uuid::v7();
        $agent->call(MessageBag::forId($id, 'First'))->getResult();

        $agent->call(MessageBag::forId($id, 'Second'))->getResult();

        $this->assertSame(['Summary', 'Answer 2', 'Second'], $this->requests[2]);
        $this->assertCount(3, $this->store->load($id));
    }

    public function testPassingTheParentAgainDoesNotBringItsMessagesBack()
    {
        $this->compactOnce();
        $agent = $this->agent();
        $id = Uuid::v7();
        $agent->call(MessageBag::forId($id, 'First'))->getResult();

        $agent->call($this->store->load($id)->with(Message::ofUser('Second')))->getResult();

        $this->assertSame(['Summary', 'Answer 2', 'Second'], $this->requests[2]);
    }

    public function testMessagesOfInputProcessorsAreNotStoredInTheBranch()
    {
        $this->compactOnce();
        $agent = $this->agent([new SystemPromptInputProcessor('Be brief.')]);
        $id = Uuid::v7();

        $branch = $agent->call(MessageBag::forId($id, 'First'))->getMessages();
        $agent->call(MessageBag::forId($id, 'Second'))->getResult();

        $this->assertSame(['Be brief.', 'Summary'], $this->requests[1]);
        $this->assertNull($branch->getSystemMessage());
        $this->assertSame(['Be brief.', 'Summary', 'Answer 2', 'Second'], $this->requests[2]);
    }

    public function testItBranchesBeforeTheFirstRequestOfATurn()
    {
        $agent = $this->agent();
        $id = Uuid::v7();
        $agent->call(MessageBag::forId($id, 'First'))->getResult();
        $this->eventDispatcher->addListener(PreModelRequest::class, fn (PreModelRequest $event) => $this->compact($event));

        $execution = $agent->call(MessageBag::forId($id, 'Second'));

        $this->assertSame('Answer 3', $execution->getContent());
        $this->assertSame(['Summary'], $this->requests[2]);
        $this->assertSame(['Summary', 'Answer 3'], $this->texts($execution->getMessages()));
        $this->assertSame(['First', null, null, 'Answer 2', 'Second'], $this->texts($this->store->load($id)));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testMessageInjectedBeforeTheBranchIsNotInjectedAgain(bool $stream)
    {
        $this->eventDispatcher->addListener(ToolCallsExecuted::class, function (): void {
            $this->running?->inject('Injected');
        });
        $covered = [];
        $this->eventDispatcher->addListener(PreModelRequest::class, function (PreModelRequest $event) use (&$covered): void {
            $covered[] = $this->texts($event->getMessages());
        }, 10);
        $this->compactOnce();

        $this->running = $this->agent()->call('First', ['stream' => $stream]);
        $this->running->getResult();

        $this->assertSame(['First', null, null, 'Injected'], $covered[1]);
        $this->assertSame([['First'], ['Summary']], $this->requests);
        $this->assertSame([], $this->running->getPendingMessages());
    }

    public function testMessageInjectedWhileBranchingReachesTheModel()
    {
        $this->compactOnce();
        $this->eventDispatcher->addListener(PreModelRequest::class, function (PreModelRequest $event): void {
            if (null !== $event->getBranch() && 1 === \count($this->requests)) {
                $this->running?->inject('Injected');
            }
        }, -10);

        $this->running = $this->agent()->call('First');
        $this->running->getResult();

        $this->assertSame(['Summary', 'Answer 2', 'Injected'], $this->requests[2]);
        $this->assertSame([], $this->running->getPendingMessages());
    }

    public function testItBranchesWithoutMessageStore()
    {
        $this->compactOnce();

        $messages = $this->agent([], false)->call('First')->getMessages();

        $this->assertSame(['Summary', 'Answer 2'], $this->texts($messages));
        $this->assertNotNull($messages->getParent());
    }

    public function testItBranchesAfterTheRoundThatResumesSuspendedToolCalls()
    {
        $this->eventDispatcher->addListener(ToolCallsRequested::class, static function (ToolCallsRequested $event): void {
            foreach ($event->getToolCalls() as $toolCall) {
                $event->suspend($toolCall);
            }
        });
        $this->compactOnce();
        $agent = $this->agent();
        $execution = $agent->call('First');
        $execution->getResult();
        $conversation = $execution->getMessages();

        $execution = $agent->call($conversation->withToolCall($execution->getPendingToolCalls()[0]->approve()));

        $this->assertSame(['Summary', 'Answer 2'], $this->texts($execution->getMessages()));
        $this->assertNotNull($this->store->load($conversation->getId())->getContinuation());
    }

    public function testAContinuedConversationTakesNoOtherMessages()
    {
        $messages = new MessageBag(Message::ofUser('First'));
        $this->store->save($messages);
        $this->store->save($messages->withContinuation(Uuid::v7()));

        $this->expectException(ConflictException::class);

        $this->store->save($messages->with(Message::ofUser('Second')));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheBranchStoresTheOriginalOfAMessageReplacedByAnInputProcessor(bool $keepId)
    {
        $agent = $this->agent([$this->addContext($keepId)]);
        $id = Uuid::v7();
        $agent->call(MessageBag::forId($id, 'First'))->getResult();
        $this->eventDispatcher->addListener(PreModelRequest::class, fn (PreModelRequest $event) => $this->compact($event, 1));

        $branch = $agent->call(MessageBag::forId($id, 'Second'))->getMessages();

        $this->assertSame(['Summary', 'Second +context'], $this->requests[2]);
        $this->assertSame(['Summary', 'Second', 'Answer 3'], $this->texts($branch));
        $this->assertSame(['Summary', 'Second', 'Answer 3'], $this->texts($this->store->load($branch->getId())));
    }

    public function testTheBranchDoesNotBringBackAReplacedMessageTheListenerDropped()
    {
        $this->compactOnce();

        $branch = $this->agent([$this->addContext(false)])->call('First')->getMessages();

        $this->assertSame(['Summary', 'Answer 2'], $this->texts($branch));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheBranchStoresAllOriginalSystemMessages(bool $merged)
    {
        $this->compactOnce();
        $processor = $this->processor(static fn (MessageBag $messages): MessageBag => $merged
            ? $messages->withSystemMessage(Message::forSystem($messages->getSystemMessage()?->getContent().' Remember this.'))
            : $messages);

        $branch = $this->agent([$processor])->call(new MessageBag(Message::forSystem('Rule one.'), Message::forSystem('Rule two.'), Message::ofUser('First')))->getMessages();

        $this->assertSame("Rule one.\n\nRule two.", $branch->getSystemMessage()?->getContent());
    }

    public function testTheBranchDoesNotRepeatASystemMessageTheProcessorKept()
    {
        $this->eventDispatcher->addListener(PreModelRequest::class, static function (PreModelRequest $event): void {
            $messages = $event->getMessages();
            if (null === $messages->getParent()) {
                $all = $messages->getMessages();
                $event->continueIn($messages->branch($all[2]->getId(), $all[0], $all[1], Message::ofUser('Summary')));
            }
        });
        $processor = $this->processor(static fn (MessageBag $messages): MessageBag => $messages->replace($messages->getMessages()[0]->getId(), Message::forSystem('Rule one. Remember this.')));

        $branch = $this->agent([$processor])->call(new MessageBag(Message::forSystem('Rule one.'), Message::forSystem('Rule two.'), Message::ofUser('First')))->getMessages();

        $this->assertSame("Rule one.\n\nRule two.", $branch->getSystemMessage()?->getContent());
    }

    public function testTheBranchStoresTheOriginalSystemMessageOfATrimmedRequest()
    {
        $this->compactOnce();
        $processor = $this->processor(static fn (MessageBag $messages): MessageBag => new MessageBag(Message::forSystem('Be brief. Remember this.'), $messages->latestAs(Role::User)));

        $branch = $this->agent([$processor])->call(new MessageBag(Message::forSystem('Be brief.'), Message::ofUser('Old'), Message::ofAssistant('Old answer'), Message::ofUser('First')))->getMessages();

        $this->assertSame(['Be brief. Remember this.', 'Summary'], $this->requests[1]);
        $this->assertSame('Be brief.', $branch->getSystemMessage()?->getContent());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAConversationCompactedTwiceContinuesInItsLatestBranch(bool $passMessages)
    {
        $agent = $this->agent();
        $id = Uuid::v7();
        $agent->call(MessageBag::forId($id, 'First'))->getResult();
        $this->eventDispatcher->addListener(PreModelRequest::class, $compact = fn (PreModelRequest $event) => $this->compact($event));
        $agent->call(MessageBag::forId($id, 'Second'))->getResult();
        $agent->call(MessageBag::forId($id, 'Third'))->getResult();
        $this->eventDispatcher->removeListener(PreModelRequest::class, $compact);

        $input = $passMessages ? $this->store->load($id)->with(Message::ofUser('Fourth')) : MessageBag::forId($id, 'Fourth');
        $agent->call($input)->getResult();

        $this->assertSame(['Summary', 'Answer 4', 'Fourth'], $this->requests[4]);
    }

    public function testAToolCallSuspendedInTheBranchIsDecidedWithTheIdOfTheParent()
    {
        $this->eventDispatcher->addListener(PreModelRequest::class, function (PreModelRequest $event): void {
            if ([] === $this->requests) {
                $this->compact($event);
            }
        });
        $this->eventDispatcher->addListener(ToolCallsRequested::class, static function (ToolCallsRequested $event): void {
            foreach ($event->getToolCalls() as $toolCall) {
                $event->suspend($toolCall);
            }
        });
        $agent = $this->agent();
        $id = Uuid::v7();
        $agent->call(MessageBag::forId($id, 'First'))->getResult();

        $conversation = ConversationChain::latest($this->store, $id);
        [$toolCall] = $conversation->getToolCalls(ToolCallStatus::AwaitingDecision);
        $this->store->save($conversation->withToolCall($toolCall->approve()));

        $this->assertSame('Answer 2', $agent->call(MessageBag::forId($id))->getContent());
    }

    public function testAMessageTheBranchKeptCanNotBeDecidedAgain()
    {
        $this->eventDispatcher->addListener(ToolCallsRequested::class, static function (ToolCallsRequested $event): void {
            foreach ($event->getToolCalls() as $toolCall) {
                $event->suspend($toolCall);
            }
        });
        $this->compactOnce(2);
        $agent = $this->agent();
        $execution = $agent->call('First');
        $execution->getResult();
        $conversation = $execution->getMessages();
        $toolCall = $execution->getPendingToolCalls()[0];
        $agent->call($conversation->withToolCall($toolCall->approve()))->getResult();

        $this->expectException(InvalidArgumentException::class);

        $agent->call($conversation->withToolCall($toolCall->reject('Too late.')))->getResult();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCancelingWhileBranchingStoresNoBranchAndSendsNoRequest(bool $stream)
    {
        $this->compactOnce();
        $this->eventDispatcher->addListener(PreModelRequest::class, function (PreModelRequest $event): void {
            if (null !== $event->getBranch()) {
                $this->running?->cancel();
            }
        }, -10);
        $id = Uuid::v7();

        $this->running = $this->agent()->call(MessageBag::forId($id, 'First'), ['stream' => $stream]);
        foreach ($this->running as $update) {
        }

        $this->assertCount(1, $this->requests);
        $this->assertNull($this->store->load($id)->getContinuation());
    }

    public function testAConflictWhileBranchingLeavesNoBranchBehind()
    {
        $id = Uuid::v7();
        $branch = null;
        $this->compactOnce();
        $this->eventDispatcher->addListener(PreModelRequest::class, function (PreModelRequest $event) use ($id, &$branch): void {
            if (null !== $branch = $event->getBranch()) {
                $this->store->save($this->store->load($id)->with(Message::ofUser('From another process')));
            }
        }, -10);

        try {
            $this->agent()->call(MessageBag::forId($id, 'First'))->getResult();
            $this->fail('The parent changed in the meantime.');
        } catch (ConflictException) {
        }

        $this->assertInstanceOf(MessageBag::class, $branch);
        $this->assertCount(0, $this->store->load($branch->getId()));
        $this->assertCount(4, $this->store->load($id));
    }

    public function testTheEventRefusesAnUnrelatedConversation()
    {
        $event = new PreModelRequest(new MessageBag());

        $this->expectException(LogicException::class);

        $event->continueIn(new MessageBag());
    }

    private function compactOnce(int $kept = 0): void
    {
        $compacted = false;
        $this->eventDispatcher->addListener(PreModelRequest::class, function (PreModelRequest $event) use (&$compacted, $kept): void {
            if (!$compacted && [] !== $this->requests) {
                $compacted = true;
                $this->compact($event, $kept);
            }
        });
    }

    private function compact(PreModelRequest $event, int $kept = 0): void
    {
        $messages = $event->getMessages();
        $all = $messages->getMessages();

        $event->continueIn($messages->branch($all[array_key_last($all)]->getId(), ...array_filter([
            $messages->getSystemMessage(),
            Message::ofUser('Summary'),
        ]), ...\array_slice($all, \count($all) - $kept)));
    }

    private function addContext(bool $keepId): InputProcessorInterface
    {
        return $this->processor(static function (MessageBag $messages) use ($keepId): MessageBag {
            $question = $messages->latestAs(Role::User);
            $replacement = Message::ofUser($question->asText().' +context');

            return $messages->replace($question->getId(), $keepId ? $replacement->withId($question->getId()) : $replacement);
        });
    }

    /**
     * @param \Closure(MessageBag): MessageBag $process
     */
    private function processor(\Closure $process): InputProcessorInterface
    {
        return new class($process) implements InputProcessorInterface {
            public function __construct(
                private readonly \Closure $process,
            ) {
            }

            public function processInput(Input $input): void
            {
                $input->setMessageBag(($this->process)($input->getMessageBag()));
            }
        };
    }

    /**
     * @param list<InputProcessorInterface> $inputProcessors
     */
    private function agent(array $inputProcessors = [], bool $stored = true): Agent
    {
        $platform = MockPlatformFactory::createPlatform(function ($model, array $input): ResultInterface {
            $this->requests[] = array_column($input['messages'], 'content');

            return 1 === \count($this->requests)
                ? new ToolCallResult([new ToolCall('call_1', 'lookup')])
                : new TextResult(\sprintf('Answer %d', \count($this->requests)));
        });
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturnCallback(static fn (ToolCall $toolCall): ToolResult => new ToolResult($toolCall, 'found it'));

        return new Agent($platform, 'gpt-4', $inputProcessors, [], 'agent', $toolbox, null, 50, false, $this->eventDispatcher, new ToolResultConverter(), $stored ? $this->store : null);
    }

    /**
     * @return list<string|null>
     */
    private function texts(MessageBag $messages): array
    {
        return array_map(static fn (MessageInterface $message): ?string => $message instanceof UserMessage || $message instanceof AssistantMessage ? $message->asText() : null, $messages->getMessages());
    }
}
