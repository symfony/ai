<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Execution;

use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;

/**
 * The messages injected into a running execution that the model hasn't received yet.
 *
 * The runner hands them to the model at the next round boundary: after the tool calls of a round were
 * executed, or after the final answer, in which case the model gets another round to react. A message
 * never goes into a request that was already sent.
 *
 * @internal
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class PendingInjections
{
    /**
     * @var array<string, UserMessage> keyed by message id
     */
    private array $pending = [];

    /**
     * @var array<string, true> keyed by message id
     */
    private array $received = [];

    private ?ExecutionInterface $delegate = null;

    /**
     * @return bool false if the delegated agent doesn't take the message
     */
    public function add(string|UserMessage $message): bool
    {
        if (null !== $this->delegate) {
            return $this->delegate->inject($message);
        }

        $message = \is_string($message) ? Message::ofUser($message) : $message;
        $id = $message->getId()->toRfc4122();
        if (!isset($this->received[$id])) {
            $this->pending[$id] = $message;
        }

        return true;
    }

    /**
     * Hands the messages to the execution of a delegated agent, the ones it refuses stay pending.
     */
    public function forward(ExecutionInterface $execution): ExecutionInterface
    {
        $this->delegate = $execution;
        $this->pending = array_filter($this->pending, static fn (UserMessage $message): bool => !$execution->inject($message));

        return $execution;
    }

    /**
     * The pending messages to append to the conversation, a resent one can already be part of it.
     *
     * @return list<UserMessage>
     */
    public function getMissingIn(MessageBag $conversation): array
    {
        return array_values(array_diff_key($this->pending, self::ids($conversation)));
    }

    /**
     * The model answered the request with the given conversation, its messages are not pending anymore.
     */
    public function confirm(MessageBag $conversation): void
    {
        // a branch of the conversation doesn't have all of the received messages anymore
        $this->received += self::ids($conversation);
        $this->pending = array_diff_key($this->pending, $this->received);
    }

    /**
     * @return list<UserMessage>
     */
    public function getPending(): array
    {
        return [...$this->delegate?->getPendingMessages() ?? [], ...array_values($this->pending)];
    }

    /**
     * @return array<string, true>
     */
    private static function ids(MessageBag $conversation): array
    {
        $ids = [];
        foreach ($conversation->getMessages() as $message) {
            $ids[$message->getId()->toRfc4122()] = true;
        }

        return $ids;
    }
}
