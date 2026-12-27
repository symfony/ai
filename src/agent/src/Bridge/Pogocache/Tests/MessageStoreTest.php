<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\Pogocache\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Bridge\Pogocache\MessageStore;
use Symfony\AI\Agent\Exception\ConflictException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\AI\Platform\Serializer\MessageBagNormalizer;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;

final class MessageStoreTest extends TestCase
{
    public function testLoadReturnsAnEmptyBagWithTheGivenId()
    {
        $id = Uuid::v7();
        $httpClient = new MockHttpClient(static function (string $method, string $url) use ($id): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame('http://127.0.0.1:9401/chat:'.$id->toRfc4122(), $url);

            return new MockResponse('Not Found', ['http_code' => 404]);
        });

        $messages = $this->store($httpClient)->load($id);

        $this->assertCount(0, $messages);
        $this->assertTrue($id->equals($messages->getId()));
    }

    public function testLoadDeserializesTheStoredConversation()
    {
        $messages = new MessageBag(Message::ofUser('Hello'), Message::ofAssistant('Hi'));
        $payload = $this->serializer()->serialize($messages, 'json');

        $loaded = $this->store(new MockHttpClient([new MockResponse($payload)]))->load($messages->getId());

        $this->assertSame($payload, $this->serializer()->serialize($loaded, 'json'));
    }

    public function testNewConversationIsCreatedOnlyIfAbsent()
    {
        $messages = new MessageBag(Message::ofUser('Hello'));
        $httpClient = new MockHttpClient([
            new MockResponse('Not Found', ['http_code' => 404]),
            function (string $method, string $url, array $options) use ($messages): MockResponse {
                $this->assertSame('PUT', $method);
                $this->assertSame('http://127.0.0.1:9401/chat:'.$messages->getId()->toRfc4122().'?nx=1', $url);
                $this->assertSame($this->serializer()->serialize($messages, 'json'), $options['body']);

                return new MockResponse('Stored');
            },
        ]);

        $this->store($httpClient)->save($messages);

        $this->assertSame(2, $httpClient->getRequestsCount());
    }

    public function testStoredEmptyConversationIsContinuedWithoutCreatingItAgain()
    {
        $empty = new MessageBag();
        $messages = $empty->with(Message::ofUser('Hello'));
        $httpClient = new MockHttpClient([
            new MockResponse($this->serializer()->serialize($empty, 'json')),
            function (string $method, string $url): MockResponse {
                $this->assertSame('PUT', $method);
                $this->assertStringNotContainsString('nx=1', $url);

                return new MockResponse('Stored');
            },
        ]);

        $this->store($httpClient)->save($messages);

        $this->assertSame(2, $httpClient->getRequestsCount());
    }

    public function testCreatingAConversationCreatedInTheMeantimeConflicts()
    {
        $httpClient = new MockHttpClient([
            new MockResponse('Not Found', ['http_code' => 404]),
            new MockResponse('Not Found', ['http_code' => 404]),
        ]);

        $this->expectException(ConflictException::class);

        $this->store($httpClient)->save(new MessageBag(Message::ofUser('Hello')));
    }

    public function testSaveConflictsWhenTheMessagesDiverge()
    {
        $messages = new MessageBag(Message::ofUser('Hello'));
        $httpClient = new MockHttpClient([
            new MockResponse($this->serializer()->serialize($messages->with(Message::ofAssistant('Hi')), 'json')),
        ]);

        $this->expectException(ConflictException::class);

        $this->store($httpClient)->save($messages->with(Message::ofAssistant('Hey')));
    }

    public function testDeleteRemovesTheKeysOfTheConversationAndItsBranch()
    {
        $messages = new MessageBag(Message::ofUser('Hello'));
        $branch = $messages->branch($messages->getMessages()[0]->getId(), Message::ofUser('Summary'));
        $messages = $messages->withContinuation($branch->getId());
        $requests = [];
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$requests, $messages, $branch): MockResponse {
            $requests[] = $method.' '.$url;

            return new MockResponse(match (\count($requests)) {
                1 => $this->serializer()->serialize($messages, 'json'),
                2 => $this->serializer()->serialize($branch, 'json'),
                default => 'Deleted',
            });
        });

        $this->store($httpClient)->delete($messages->getId());

        $url = 'http://127.0.0.1:9401/chat:'.$messages->getId()->toRfc4122();
        $branchUrl = 'http://127.0.0.1:9401/chat:'.$branch->getId()->toRfc4122();
        $this->assertSame(['GET '.$url, 'GET '.$branchUrl, 'DELETE '.$branchUrl, 'DELETE '.$url], $requests);
    }

    public function testDeletingAMissingConversationSucceeds()
    {
        $httpClient = new MockHttpClient([
            new MockResponse('Not Found', ['http_code' => 404]),
            new MockResponse('Not Found', ['http_code' => 404]),
        ]);

        $this->store($httpClient)->delete(Uuid::v7());

        $this->assertSame(2, $httpClient->getRequestsCount());
    }

    #[DataProvider('providePasswords')]
    public function testPasswordIsSentAsABearerToken(string $password)
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($password): MockResponse {
            $this->assertStringNotContainsString('auth=', $url);
            $this->assertContains('Authorization: Bearer '.$password, $options['headers']);

            return new MockResponse('Not Found', ['http_code' => 404]);
        });

        (new MessageStore($httpClient, 'http://127.0.0.1:9401', $password, 'chat'))->load(Uuid::v7());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providePasswords(): iterable
    {
        yield 'plain' => ['secret'];
        yield 'with a space' => ['my secret'];
    }

    public function testFailedRequestDoesNotExposeThePassword()
    {
        $httpClient = new MockHttpClient([new MockResponse('Internal Server Error', ['http_code' => 500])]);

        try {
            $this->store($httpClient)->load(Uuid::v7());
            $this->fail('Loading the conversation should have failed.');
        } catch (ServerExceptionInterface $e) {
            $this->assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    public function testLoadKeepsTheStateOfTheToolCalls()
    {
        $toolCall = (new ToolCall('call_1', 'delete_file', ['path' => 'notes.txt']))->suspend('Needs approval.');
        $suspended = new MessageBag(Message::ofUser('Delete notes.txt'), new AssistantMessage($toolCall));

        $this->assertSuspendedToolCall($this->store(new MockHttpClient([new MockResponse($this->serializer()->serialize($suspended, 'json'))]))->load($suspended->getId()));
    }

    public function testDecisionOnASuspendedToolCallIsSaved()
    {
        $toolCall = (new ToolCall('call_1', 'delete_file', ['path' => 'notes.txt']))->suspend('Needs approval.');
        $suspended = new MessageBag(Message::ofUser('Delete notes.txt'), new AssistantMessage($toolCall));
        $approved = $suspended->withToolCall($toolCall->approve());
        $httpClient = new MockHttpClient([
            new MockResponse($this->serializer()->serialize($suspended, 'json')),
            function (string $method, string $url, array $options) use ($approved): MockResponse {
                $this->assertSame('PUT', $method);
                $this->assertStringNotContainsString('nx=1', $url);
                $this->assertSame($this->serializer()->serialize($approved, 'json'), $options['body']);

                return new MockResponse('Stored');
            },
        ]);

        $this->store($httpClient)->save($approved);

        $this->assertSame(2, $httpClient->getRequestsCount());
    }

    public function testDecisionTakenInTheMeantimeConflicts()
    {
        $toolCall = (new ToolCall('call_1', 'delete_file', ['path' => 'notes.txt']))->suspend('Needs approval.');
        $suspended = new MessageBag(Message::ofUser('Delete notes.txt'), new AssistantMessage($toolCall));
        $approved = $suspended->withToolCall($toolCall->approve());
        $httpClient = new MockHttpClient([
            new MockResponse($this->serializer()->serialize($approved, 'json')),
        ]);

        $this->expectException(ConflictException::class);

        $this->store($httpClient)->save($suspended->withToolCall($toolCall->reject('Keep it.')));
    }

    private function store(MockHttpClient $httpClient): MessageStore
    {
        return new MessageStore($httpClient, 'http://127.0.0.1:9401', 'secret', 'chat');
    }

    private function serializer(): Serializer
    {
        return new Serializer([new MessageBagNormalizer()], [new JsonEncoder()]);
    }

    private function assertSuspendedToolCall(MessageBag $messages): void
    {
        $assistantMessage = $messages->getMessages()[1];
        $this->assertInstanceOf(AssistantMessage::class, $assistantMessage);
        $this->assertSame(ToolCallState::Suspended, $assistantMessage->getToolCalls()[0]->getState());
        $this->assertSame('Needs approval.', $assistantMessage->getToolCalls()[0]->getReason());
    }
}
