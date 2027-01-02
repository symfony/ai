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

use App\Conversation\Reply;
use App\Conversation\ReplyHandler;
use App\Conversation\ResponderInterface;
use App\Conversation\Turn;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\Role;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Uid\UuidV7;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class ReplyHandlerTest extends TestCase
{
    private const CONVERSATION_ID = '019a1b2c-3d4e-7f00-8a00-000000000001';
    private const TOPIC = 'https://symfony.com/ai/demo/chat/topic-1';

    /**
     * @var list<Update>
     */
    private array $published = [];

    private InMemoryMessageStore $store;

    private ?string $failPublishing = null;

    protected function setUp(): void
    {
        $this->store = new InMemoryMessageStore();
    }

    public function testResponderRepliesAndEveryBlockIsPublishedToTheTopic()
    {
        $this->conversationWith(Message::ofUser('Hello'));

        $this->createHandler(static function (Turn $turn): MessageBag {
            $turn->publish('progress', ['text' => 'thinking']);

            return $turn->messages->with(Message::ofAssistant('Hi there!'));
        })(new Reply('chat', self::CONVERSATION_ID, self::TOPIC));

        $this->assertSame([
            'picked up',
            'progress: thinking',
            'finished: Hello - Hi there!',
        ], \array_map(static fn (Update $update): string => $update->getData(), $this->published));

        foreach ($this->published as $update) {
            $this->assertSame([self::TOPIC], $update->getTopics());
        }

        $this->assertSame('Hi there!', $this->load()->latestAs(Role::Assistant)->asText());
    }

    public function testOptionsAreHandedToTheResponder()
    {
        $this->conversationWith(Message::ofUser('Hello'));

        $this->createHandler(function (Turn $turn): MessageBag {
            $this->assertSame(['tools' => ['clock']], $turn->options);

            return $turn->messages->with(Message::ofAssistant('Hi there!'));
        })(new Reply('chat', self::CONVERSATION_ID, self::TOPIC, ['tools' => ['clock']]));
    }

    public function testAnsweredQuestionIsNotAnsweredAgain()
    {
        $this->conversationWith(Message::ofUser('Hello'), Message::ofAssistant('Hi there!'));

        $this->createHandler(static function (): never {
            throw new \LogicException('The responder must not be called.');
        })(new Reply('chat', self::CONVERSATION_ID, self::TOPIC));

        $this->assertSame([], $this->published);
        $this->assertCount(2, $this->load());
    }

    public function testFailedReplyEndsWithAnApologyAndIsNotRetried()
    {
        $this->conversationWith(Message::ofUser('Hello'));

        try {
            $this->createHandler(static function (): never {
                throw new RuntimeException('The model is down.');
            })(new Reply('chat', self::CONVERSATION_ID, self::TOPIC));
            $this->fail('The failure must not be retried.');
        } catch (UnrecoverableMessageHandlingException $exception) {
            $this->assertSame('The model is down.', $exception->getMessage());
        }

        $this->assertSame(['picked up', 'failed: Sorry, something went wrong. Please try again. (The model is down.)'], $this->publishedData());
        $this->assertInstanceOf(AssistantMessage::class, $this->load()->getMessages()[1]);
    }

    public function testFailureHidesTheReasonWithoutDebug()
    {
        $this->conversationWith(Message::ofUser('Hello'));

        try {
            $this->createHandler(static function (): never {
                throw new RuntimeException('The model is down.');
            }, false)(new Reply('chat', self::CONVERSATION_ID, self::TOPIC));
        } catch (UnrecoverableMessageHandlingException) {
        }

        $this->assertSame(['picked up', 'failed: Sorry, something went wrong. Please try again. ()'], $this->publishedData());
    }

    public function testStoredAnswerIsKeptIfPublishingItFails()
    {
        $this->conversationWith(Message::ofUser('Hello'));
        $this->failPublishing = 'finished';

        try {
            $this->createHandler(static fn (Turn $turn): MessageBag => $turn->messages->with(Message::ofAssistant('Hi there!')))(new Reply('chat', self::CONVERSATION_ID, self::TOPIC));
            $this->fail('The failure must not be retried.');
        } catch (UnrecoverableMessageHandlingException $exception) {
            $this->assertSame('The hub is down.', $exception->getMessage());
        }

        $this->assertSame(['picked up', 'failed: Hi there! (The hub is down.)'], $this->publishedData());
        $this->assertCount(2, $this->load());
    }

    private function conversationWith(MessageInterface ...$messages): void
    {
        $this->store->save(MessageBag::forId(UuidV7::fromString(self::CONVERSATION_ID), ...$messages));
    }

    /**
     * @return list<string>
     */
    private function publishedData(): array
    {
        return \array_map(static fn (Update $update): string => $update->getData(), $this->published);
    }

    private function load(): MessageBag
    {
        return $this->store->load(UuidV7::fromString(self::CONVERSATION_ID));
    }

    /**
     * @param \Closure(Turn): MessageBag $respond
     */
    private function createHandler(\Closure $respond, bool $debug = true): ReplyHandler
    {
        $responder = new class($respond) implements ResponderInterface {
            public function __construct(
                private readonly \Closure $respond,
            ) {
            }

            public function respond(Turn $turn): MessageBag
            {
                return ($this->respond)($turn);
            }
        };

        $hub = new MockHub('https://hub.example.com/.well-known/mercure', new StaticTokenProvider('token'), function (Update $update): string {
            if (null !== $this->failPublishing && str_starts_with($update->getData(), $this->failPublishing)) {
                throw new RuntimeException('The hub is down.');
            }

            $this->published[] = $update;

            return 'id';
        });

        $twig = new Environment(new ArrayLoader([
            '_reply.html.twig' => <<<'TWIG'
                {% block picked_up %}picked up{% endblock %}
                {% block failed %}failed: {{ message.asText }} ({{ error }}){% endblock %}
                TWIG,
            'chat/_reply.html.twig' => <<<'TWIG'
                {% block progress %}progress: {{ text }}{% endblock %}
                {% block finished %}finished: {{ question.asText }} - {{ message.asText }}{% endblock %}
                TWIG,
        ]), ['autoescape' => false]);

        return new ReplyHandler($this->store, new ServiceLocator(['chat' => static fn (): ResponderInterface => $responder]), $hub, $twig, $debug);
    }
}
