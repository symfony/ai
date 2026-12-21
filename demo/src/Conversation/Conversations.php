<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Conversation;

use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Keeps the current conversation of each chat in the session and hands its replies to the worker, see {@see ReplyHandler}.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class Conversations
{
    public function __construct(
        private readonly RequestStack $requestStack,
        #[Autowire(service: 'ai.message_store.cache.shared_conversations')]
        private readonly MessageStoreInterface $messageStore,
        private readonly MessageBusInterface $bus,
    ) {
    }

    /**
     * Stays the same after a reset, since the browser keeps its subscription to the topic.
     */
    public function getTopic(string $chat): string
    {
        return $this->remember($chat.'-topic', static fn (): string => 'https://symfony.com/ai/demo/'.$chat.'/'.Uuid::v4()->toRfc4122());
    }

    public function getId(string $chat): UuidV7
    {
        return UuidV7::fromString($this->remember($chat.'-conversation', static fn (): string => (new UuidV7())->toRfc4122()));
    }

    public function load(string $chat): MessageBag
    {
        return $this->messageStore->load($this->getId($chat));
    }

    public function isReplying(string $chat): bool
    {
        $messages = $this->load($chat);

        return [] !== $messages->getMessages() && !self::isAnswered($messages) && [] === $messages->getSuspendedToolCalls();
    }

    /**
     * The agent stores its tool rounds while it runs, only a final answer ends the reply.
     */
    public static function isAnswered(MessageBag $messages): bool
    {
        $last = array_last($messages->getMessages());

        return $last instanceof AssistantMessage && !$last->hasToolCalls();
    }

    /**
     * Stores the decision on a suspended tool call, and hands the reply to the worker once every call is decided.
     */
    public function decide(string $chat, string $toolCallId, bool $approve): void
    {
        $messages = $this->load($chat);
        $toolCall = $messages->getToolCall($toolCallId);

        // decided already, e.g. by a second click
        if (null === $toolCall || !$toolCall->isSuspended()) {
            return;
        }

        $messages = $messages->withToolCall($approve ? $toolCall->approve() : $toolCall->reject('The user rejected the tool call.'));
        $this->messageStore->save($messages);

        if ([] === $messages->getSuspendedToolCalls()) {
            $this->bus->dispatch(new Reply($chat, $messages->getId()->toRfc4122(), $this->getTopic($chat)));
        }
    }

    /**
     * @param array<string, mixed> $options for the responder of the chat
     */
    public function ask(string $chat, UserMessage $message, array $options = []): void
    {
        if ($this->isReplying($chat)) {
            return;
        }

        $messages = $this->load($chat)->with($message);

        $this->messageStore->save($messages);
        $this->bus->dispatch(new Reply($chat, $messages->getId()->toRfc4122(), $this->getTopic($chat), $options));
    }

    public function reset(string $chat): void
    {
        $this->messageStore->delete($this->getId($chat));
        $this->requestStack->getSession()->remove($chat.'-conversation');
    }

    /**
     * @param \Closure(): string $create
     */
    private function remember(string $key, \Closure $create): string
    {
        $session = $this->requestStack->getSession();

        if (!$session->has($key)) {
            $session->set($key, $create());
        }

        return $session->get($key);
    }
}
