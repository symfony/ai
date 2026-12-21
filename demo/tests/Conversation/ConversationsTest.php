<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Conversation;

use App\Conversation\Conversations;
use App\Conversation\Reply;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ConversationsTest extends TestCase
{
    private InMemoryMessageStore $store;

    /**
     * @var list<object>
     */
    private array $dispatched = [];

    private Conversations $conversations;

    protected function setUp(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();

        $request = new Request();
        $request->setSession($session);

        $requestStack = new RequestStack();
        $requestStack->push($request);

        $this->store = new InMemoryMessageStore();

        $bus = new class($this->dispatched) implements MessageBusInterface {
            /**
             * @param list<object> $dispatched
             */
            public function __construct(private array &$dispatched)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->dispatched[] = $message;

                return Envelope::wrap($message, $stamps);
            }
        };

        $this->conversations = new Conversations($requestStack, $this->store, $bus);
    }

    public function testQuestionIsStoredAndHandedToTheWorker()
    {
        $this->conversations->ask('chat', Message::ofUser('Hello'));

        $this->assertCount(1, $this->conversations->load('chat'));
        $this->assertTrue($this->conversations->isReplying('chat'));
        $this->assertCount(1, $this->dispatched);
        $this->assertInstanceOf(Reply::class, $this->dispatched[0]);
    }

    public function testStoredToolRoundIsStillReplying()
    {
        $this->conversations->ask('chat', Message::ofUser('Who created PHP?'));
        $toolCall = new ToolCall('call_1', 'wikipedia_search', ['query' => 'PHP']);
        $this->store->save($this->conversations->load('chat')
            ->with(Message::ofAssistant($toolCall))
            ->with(Message::ofToolCall($toolCall, 'PHP was created by Rasmus Lerdorf.')));

        $this->assertTrue($this->conversations->isReplying('chat'));

        $this->conversations->ask('chat', Message::ofUser('And when?'));

        $this->assertCount(3, $this->conversations->load('chat'));
        $this->assertCount(1, $this->dispatched);
    }

    public function testAnswerEndsTheReply()
    {
        $this->conversations->ask('chat', Message::ofUser('Who created PHP?'));
        $this->store->save($this->conversations->load('chat')->with(Message::ofAssistant('Rasmus Lerdorf.')));

        $this->assertFalse($this->conversations->isReplying('chat'));

        $this->conversations->ask('chat', Message::ofUser('And when?'));

        $this->assertCount(3, $this->conversations->load('chat'));
        $this->assertCount(2, $this->dispatched);
    }

    public function testSuspendedToolCallsWaitForADecision()
    {
        $this->conversations->ask('chat', Message::ofUser('Put Inception on my watchlist'));
        $this->suspend(new ToolCall('call_1', 'add_to_watchlist', ['id' => 1]));

        $this->assertFalse($this->conversations->isReplying('chat'));
        $this->assertCount(1, $this->conversations->load('chat')->getSuspendedToolCalls());
    }

    public function testReplyIsHandedToTheWorkerOnceEveryToolCallIsDecided()
    {
        $this->conversations->ask('chat', Message::ofUser('Put Inception and Tenet on my watchlist'));
        $this->suspend(new ToolCall('call_1', 'add_to_watchlist', ['id' => 1]), new ToolCall('call_2', 'add_to_watchlist', ['id' => 2]));

        $this->conversations->decide('chat', 'call_1', true);

        $this->assertCount(1, $this->dispatched);
        $this->assertFalse($this->conversations->isReplying('chat'));

        $this->conversations->decide('chat', 'call_2', false);

        $this->assertCount(2, $this->dispatched);
        $this->assertTrue($this->conversations->isReplying('chat'));

        [$approved, $rejected] = $this->conversations->load('chat')->getPendingToolCalls();
        $this->assertTrue($approved->isApproved());
        $this->assertTrue($rejected->isRejected());
        $this->assertSame('The user rejected the tool call.', $rejected->getReason());
    }

    public function testDecidedToolCallIsNotDecidedAgain()
    {
        $this->conversations->ask('chat', Message::ofUser('Put Inception on my watchlist'));
        $this->suspend(new ToolCall('call_1', 'add_to_watchlist', ['id' => 1]));

        $this->conversations->decide('chat', 'call_1', true);
        $this->conversations->decide('chat', 'call_1', false);

        $this->assertCount(2, $this->dispatched);
        $this->assertTrue($this->conversations->load('chat')->getToolCall('call_1')?->isApproved());
    }

    private function suspend(ToolCall ...$toolCalls): void
    {
        $suspended = array_map(static fn (ToolCall $toolCall): ToolCall => $toolCall->suspend('The tool call needs approval.'), $toolCalls);

        $this->store->save($this->conversations->load('chat')->with(Message::ofAssistant(...$suspended)));
    }
}
