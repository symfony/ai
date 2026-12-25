<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\MessageStore;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Exception\ConflictException;
use Symfony\AI\Agent\InputProcessor\SystemPromptInputProcessor;
use Symfony\AI\Agent\Memory\Memory;
use Symfony\AI\Agent\Memory\MemoryInputProcessor;
use Symfony\AI\Agent\Memory\MemoryProviderInterface;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Agent\MessageStore\TraceableMessageStore;
use Symfony\AI\Agent\Toolbox\Event\ToolCallsExecuted;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Uid\Uuid;

final class StatefulAgentTest extends TestCase
{
    public function testItContinuesTheStoredConversation()
    {
        $requests = [];
        $platform = MockPlatformFactory::createPlatform(static function (Model $model, array $input) use (&$requests): ResultInterface {
            $requests[] = array_column($input['messages'], 'content');

            return new TextResult(\sprintf('Answer %d', \count($requests)));
        });
        $store = new InMemoryMessageStore();
        $agent = new Agent($platform, 'gpt-4', [new SystemPromptInputProcessor('Be brief.')], [], 'agent', null, null, 50, false, null, new ToolResultConverter(), $store);
        $id = Uuid::v7();

        $agent->call(MessageBag::forId($id, 'First'))->getResult();
        $messages = $agent->call(MessageBag::forId($id, 'Second'))->getMessages();

        $this->assertSame([
            ['Be brief.', 'First'],
            ['Be brief.', 'First', 'Answer 1', 'Second'],
        ], $requests);
        $this->assertSame($messages, $store->load($id));
        $this->assertCount(4, $messages);
        $this->assertNull($messages->getSystemMessage());
    }

    public function testPassingTheWholeConversationDoesNotDuplicateIt()
    {
        $store = new InMemoryMessageStore();
        $agent = new Agent(MockPlatformFactory::createPlatform('Hi'), 'gpt-4', [], [], 'agent', null, null, 50, false, null, new ToolResultConverter(), $store);

        $messages = $agent->call(new MessageBag(Message::ofUser('Hello')))->getMessages();
        $messages = $agent->call($messages->with(Message::ofUser('Hello again')))->getMessages();

        $this->assertSame(
            [UserMessage::class, AssistantMessage::class, UserMessage::class, AssistantMessage::class],
            array_map(get_class(...), $store->load($messages->getId())->getMessages()),
        );
    }

    public function testItKeepsTheMetadataOfTheGivenMessages()
    {
        $store = new InMemoryMessageStore();
        $agent = new Agent(MockPlatformFactory::createPlatform('Hi'), 'gpt-4', [], [], 'agent', null, null, 50, false, null, new ToolResultConverter(), $store);
        $messages = new MessageBag(Message::ofUser('Hello'));
        $messages->getMetadata()->add('user', 'alice');

        $agent->call($messages)->getResult();

        $this->assertSame('alice', $store->load($messages->getId())->getMetadata()->get('user'));
    }

    public function testPassingTheWholeConversationDoesNotAggregateItsMetadataAgain()
    {
        $store = new InMemoryMessageStore();
        $agent = new Agent(MockPlatformFactory::createPlatform('Hi'), 'gpt-4', [], [], 'agent', null, null, 50, false, null, new ToolResultConverter(), $store);
        $messages = new MessageBag(Message::ofUser('Hello'));
        $messages->getMetadata()->add('token_usage', new TokenUsage(10));

        $messages = $agent->call($messages)->getMessages();
        $agent->call($messages->with(Message::ofUser('Hello again')))->getResult();

        $this->assertSame(10, $store->load($messages->getId())->getMetadata()->get('token_usage')->getPromptTokens());
    }

    public function testItSavesTheInputAndEveryToolRoundBeforeTheAnswer()
    {
        $toolCall = new ToolCall('call_1', 'clock');
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturn(new ToolResult($toolCall, '12:00'));

        $platform = MockPlatformFactory::createPlatform(static function (Model $model, array $input): ResultInterface {
            if (1 === \count($input['messages'])) {
                return new ToolCallResult([new ToolCall('call_1', 'clock')]);
            }

            throw new \LogicException('The model is unavailable.');
        });
        $store = new InMemoryMessageStore();
        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', $toolbox, null, 50, false, null, new ToolResultConverter(), $store);
        $messages = new MessageBag(Message::ofUser('What time is it?'));

        try {
            $agent->call($messages)->getResult();
            $this->fail('The second model request is expected to fail.');
        } catch (\LogicException) {
        }

        $this->assertSame(
            [UserMessage::class, AssistantMessage::class, ToolCallMessage::class],
            array_map(get_class(...), $store->load($messages->getId())->getMessages()),
        );
    }

    public function testShorteningAToolResultPreservesRetrievedMemory()
    {
        $provider = $this->createMock(MemoryProviderInterface::class);
        $provider->expects($this->once())->method('load')->willReturn([new Memory('Use UTC.')]);
        $call = new ToolCall('call_1', 'clock');
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturn(new ToolResult($call, 'Verbose clock output'));
        $requests = [];
        $platform = MockPlatformFactory::createPlatform(static function (Model $model, array $input) use (&$requests, $call): ResultInterface {
            $requests[] = $input['messages'];

            return 1 === \count($requests) ? new ToolCallResult([$call]) : new TextResult('Noon.');
        });
        $events = new EventDispatcher();
        $events->addListener(ToolCallsExecuted::class, static function (ToolCallsExecuted $event) use ($call) {
            $bag = $event->getMessages();
            $id = array_last($bag->getMessages())->getId();
            $event->setMessages($bag->replace($id, Message::ofToolCall($call, '12:00')->withId($id)));
        });
        $agent = new Agent($platform, 'gpt-4', [new MemoryInputProcessor([$provider])], [], 'agent', $toolbox, null, 50, false, $events);
        $instructions = [Message::forSystem('Be brief.'), Message::forSystem('Use the clock.')];
        $input = (new MessageBag(...$instructions))->with(Message::ofUser('What time is it?'));
        $conversation = $agent->call($input)->getMessages();

        $this->assertSame($requests[0][0], $requests[1][0]);
        $this->assertStringContainsString('Use UTC.', $requests[1][0]['content']);
        $this->assertSame('12:00', $requests[1][3]['content']);
        $this->assertSame($instructions, \array_slice($conversation->getMessages(), 0, 2));
    }

    public function testReplacingTheContinuationSurvivesReload()
    {
        $call = new ToolCall('call_1', 'clock');
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturn(new ToolResult($call, '12:00'));
        $requests = [];
        $platform = MockPlatformFactory::createPlatform(static function (Model $model, array $input) use (&$requests, $call): ResultInterface {
            $requests[] = array_column($input['messages'], 'content');

            return 1 === \count($requests) ? new ToolCallResult([$call]) : new TextResult('Noon.');
        });
        $events = new EventDispatcher();
        $events->addListener(ToolCallsExecuted::class, function (ToolCallsExecuted $event) {
            $this->assertSame('clock', $event->getAgentName());
            $this->assertInstanceOf(ToolCallMessage::class, $event->getMessages()->getMessages()[2]);
            $event->setMessages(new MessageBag(Message::ofUser('Clock reported noon.')));
        });
        $store = new TraceableMessageStore(new InMemoryMessageStore(), new MockClock());
        $agent = new Agent($platform, 'gpt-4', [new SystemPromptInputProcessor('Be brief.')], [], 'clock', $toolbox, null, 50, false, $events, new ToolResultConverter(), $store);
        $input = new MessageBag(Message::ofUser('What time is it?'));
        $conversation = $agent->call($input)->getMessages();

        $agent->call(MessageBag::forId($input->getId(), 'Continue'))->getResult();

        $this->assertSame([
            ['Be brief.', 'What time is it?'],
            ['Be brief.', 'Clock reported noon.'],
            ['Be brief.', 'Clock reported noon.', 'Noon.', 'Continue'],
        ], $requests);
        $this->assertCount(2, $conversation);
        $this->assertNull($store->load($input->getId())->getSystemMessage());

        $this->expectException(ConflictException::class);
        $agent->call($input)->getResult();
    }

    public function testItFailsWhenTheConversationChangedDuringTheRun()
    {
        $store = new InMemoryMessageStore();
        $messages = new MessageBag(Message::ofUser('Hello'));
        $platform = MockPlatformFactory::createPlatform(static function () use ($store, $messages): ResultInterface {
            $store->save($store->load($messages->getId())->with(Message::ofUser('Concurrent')));

            return new TextResult('Hi');
        });
        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', null, null, 50, false, null, new ToolResultConverter(), $store);

        $this->expectException(ConflictException::class);

        $agent->call($messages)->getResult();
    }
}
