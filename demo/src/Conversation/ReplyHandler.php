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

use Psr\Container\ContainerInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\Role;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Uid\UuidV7;
use Twig\Environment;

/**
 * Replies in the worker with the responder of the chat and pushes its progress to the browser, as Turbo Streams via Mercure.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsMessageHandler]
final class ReplyHandler
{
    public function __construct(
        #[Autowire(service: 'ai.message_store.cache.shared_conversations')]
        private readonly MessageStoreInterface $messageStore,
        #[AutowireLocator(ResponderInterface::class)]
        private readonly ContainerInterface $responders,
        private readonly HubInterface $hub,
        private readonly Environment $twig,
        #[Autowire('%kernel.debug%')]
        private readonly bool $debug,
    ) {
    }

    public function __invoke(Reply $reply): void
    {
        $id = UuidV7::fromString($reply->conversationId);

        try {
            $messages = $this->messageStore->load($id);

            // A redelivered message finds its question answered already
            if (Conversations::isAnswered($messages)) {
                return;
            }

            $this->publish($reply, '_reply.html.twig', 'picked_up');

            $responder = $this->responders->get($reply->chat);
            \assert($responder instanceof ResponderInterface);

            $messages = $responder->respond(new Turn($messages, $reply->options, fn (string $block, array $context) => $this->publish($reply, $reply->chat.'/_reply.html.twig', $block, $context)));
            $this->messageStore->save($messages);

            $this->publish($reply, $reply->chat.'/_reply.html.twig', 'finished', ['message' => $messages->latestAs(Role::Assistant), 'question' => $messages->latestAs(Role::User), 'waiting' => Conversations::getWaitingToolCalls($messages)]);
        } catch (\Throwable $exception) {
            $this->fail($reply, $id, $exception);
        }
    }

    /**
     * Ends the reply with an apology the browser shows as failure, retrying would reply twice.
     */
    private function fail(Reply $reply, UuidV7 $id, \Throwable $exception): never
    {
        try {
            $messages = $this->messageStore->load($id);

            // continues after the tool results the agent stored before failing, unless only publishing the answer failed
            if (!Conversations::isAnswered($messages)) {
                $messages = $messages->with(Message::ofAssistant('Sorry, something went wrong. Please try again.'));
                $this->messageStore->save($messages);
            }

            $this->publish($reply, '_reply.html.twig', 'failed', [
                'message' => $messages->latestAs(Role::Assistant),
                'error' => $this->debug ? $exception->getMessage() : null,
            ]);
        } catch (\Throwable $failure) {
            throw new UnrecoverableMessageHandlingException(\sprintf('"%s", and failing it too: "%s".', $exception->getMessage(), $failure->getMessage()), previous: $exception);
        }

        throw new UnrecoverableMessageHandlingException($exception->getMessage(), previous: $exception);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function publish(Reply $reply, string $template, string $block, array $context = []): void
    {
        $html = $this->twig->load($template)->renderBlock($block, ['conversation' => $reply->conversationId] + $context);

        $this->hub->publish(new Update($reply->topic, $html));
    }
}
