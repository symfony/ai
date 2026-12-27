<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\Session\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Bridge\Session\MessageStore;
use Symfony\AI\Agent\Exception\ConflictException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\Uuid;

final class MessageStoreTest extends TestCase
{
    private Session $session;
    private RequestStack $requestStack;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($this->session);
        $this->requestStack = new RequestStack([$request]);
    }

    public function testLoadReturnsAnEmptyBagWithTheGivenId()
    {
        $id = Uuid::v7();

        $messages = (new MessageStore($this->requestStack))->load($id);

        $this->assertCount(0, $messages);
        $this->assertTrue($id->equals($messages->getId()));
    }

    public function testSavedConversationsAreLoadedByTheirId()
    {
        $store = new MessageStore($this->requestStack, 'chat');
        $first = new MessageBag(Message::ofUser('Hello'));
        $second = new MessageBag(Message::ofUser('Bonjour'));
        $continued = $first->with(Message::ofAssistant('Hi'));

        $store->save($first);
        $store->save($second);
        $store->save($continued);

        $this->assertEquals($continued, $store->load($first->getId()));
        $this->assertEquals($second, $store->load($second->getId()));
        $this->assertCount(2, $this->session->get('chat'));
    }

    public function testSavingDivergingMessagesConflicts()
    {
        $store = new MessageStore($this->requestStack);
        $messages = new MessageBag(Message::ofUser('Hello'));
        $store->save($messages->with(Message::ofAssistant('Hi')));

        $this->expectException(ConflictException::class);

        $store->save($messages->with(Message::ofAssistant('Hey')));
    }

    public function testDeleteRemovesOnlyTheGivenConversation()
    {
        $store = new MessageStore($this->requestStack);
        $first = new MessageBag(Message::ofUser('Hello'));
        $second = new MessageBag(Message::ofUser('Bonjour'));
        $store->save($first);
        $store->save($second);

        $store->delete($first->getId());

        $this->assertCount(0, $store->load($first->getId()));
        $this->assertCount(1, $store->load($second->getId()));
    }

    public function testDeleteRemovesTheBranchOfTheConversationToo()
    {
        $store = new MessageStore($this->requestStack);
        $messages = new MessageBag(Message::ofUser('Hello'));
        $branch = $messages->branch($messages->getMessages()[0]->getId(), Message::ofUser('Summary'));
        $messages = $messages->withContinuation($branch->getId());
        $store->save($branch);
        $store->save($messages);

        $store->delete($messages->getId());

        $this->assertCount(0, $store->load($messages->getId()));
        $this->assertCount(0, $store->load($branch->getId()));
    }

    public function testDecidedToolCallIsSavedOverItsSuspendedCopy()
    {
        $store = new MessageStore($this->requestStack);
        $toolCall = (new ToolCall('call_1', 'delete_file', ['path' => 'notes.txt']))->suspend('Needs approval.');
        $suspended = new MessageBag(Message::ofUser('Delete notes.txt'), new AssistantMessage($toolCall));
        $approved = $suspended->withToolCall($toolCall->approve());

        $store->save($suspended);
        $this->assertToolCallState(ToolCallState::Suspended, 'Needs approval.', $store->load($suspended->getId()));

        $store->save($approved);
        $store->save($approved->with(Message::ofToolCall($toolCall->approve(), 'Deleted')));

        $loaded = $store->load($suspended->getId());
        $this->assertCount(3, $loaded);
        $this->assertToolCallState(ToolCallState::Approved, null, $loaded);
    }

    public function testDecisionTakenInTheMeantimeConflicts()
    {
        $store = new MessageStore($this->requestStack);
        $toolCall = (new ToolCall('call_1', 'delete_file', ['path' => 'notes.txt']))->suspend();
        $suspended = new MessageBag(Message::ofUser('Delete notes.txt'), new AssistantMessage($toolCall));

        $store->save($suspended);
        $store->save($suspended->withToolCall($toolCall->approve()));

        $this->expectException(ConflictException::class);

        $store->save($suspended->withToolCall($toolCall->reject('Keep it.')));
    }

    private function assertToolCallState(ToolCallState $state, ?string $reason, MessageBag $messages): void
    {
        $assistantMessage = $messages->getMessages()[1];
        $this->assertInstanceOf(AssistantMessage::class, $assistantMessage);
        $this->assertSame($state, $assistantMessage->getToolCalls()[0]->getState());
        $this->assertSame($reason, $assistantMessage->getToolCalls()[0]->getReason());
    }
}
