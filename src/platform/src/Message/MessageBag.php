<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Message;

use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Metadata\MetadataAwareTrait;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\TimeBasedUidInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @implements \IteratorAggregate<int, MessageInterface>
 */
class MessageBag implements \Countable, \IteratorAggregate
{
    use MetadataAwareTrait;

    private AbstractUid&TimeBasedUidInterface $id;

    /**
     * @var list<MessageInterface>
     */
    private array $messages;

    public function __construct(MessageInterface ...$messages)
    {
        $this->messages = array_values($messages);
        $this->id = Uuid::v7();
    }

    public function __clone()
    {
        if (null !== $this->metadata) {
            $this->metadata = clone $this->metadata;
        }
    }

    public function getId(): AbstractUid&TimeBasedUidInterface
    {
        return $this->id;
    }

    /**
     * @param MessageInterface|string ...$messages strings are user messages
     */
    public static function forId(AbstractUid&TimeBasedUidInterface $id, MessageInterface|string ...$messages): self
    {
        $bag = new self(...array_map(
            static fn (MessageInterface|string $message): MessageInterface => \is_string($message) ? Message::ofUser($message) : $message,
            $messages,
        ));
        $bag->id = $id;

        return $bag;
    }

    public function withId(AbstractUid&TimeBasedUidInterface $id): static
    {
        $messages = clone $this;
        $messages->id = $id;

        return $messages;
    }

    /**
     * @return list<MessageInterface>
     */
    public function getMessages(): array
    {
        return $this->messages;
    }

    public function getSystemMessage(string $separator = \PHP_EOL.\PHP_EOL): ?SystemMessage
    {
        $systemMessages = [];
        foreach ($this->messages as $message) {
            if ($message instanceof SystemMessage) {
                $systemMessages[] = $message;
            }
        }

        if ([] === $systemMessages) {
            return null;
        }

        if (1 === \count($systemMessages)) {
            return $systemMessages[0];
        }

        $content = implode($separator, array_map(
            static fn (SystemMessage $message): string => (string) $message->getContent(),
            $systemMessages,
        ));

        return new SystemMessage($content);
    }

    public function getUserMessage(): ?UserMessage
    {
        foreach ($this->messages as $message) {
            if ($message instanceof UserMessage) {
                return $message;
            }
        }

        return null;
    }

    public function with(MessageInterface $message): self
    {
        $messages = clone $this;
        $messages->messages[] = $message;

        return $messages;
    }

    public function merge(self $messageBag): self
    {
        $messages = clone $this;
        $messages->messages = array_merge($messages->messages, $messageBag->getMessages());

        return $messages;
    }

    /**
     * The tool calls the conversation waits for a decision on, see {@see ToolCall::isSuspended()}.
     *
     * @return list<ToolCall>
     */
    public function getSuspendedToolCalls(): array
    {
        return array_values(array_filter($this->getPendingToolCalls(), static fn (ToolCall $toolCall): bool => $toolCall->isSuspended()));
    }

    /**
     * The tool call with the given id, in the state of the latest assistant message carrying it.
     */
    public function getToolCall(string $id): ?ToolCall
    {
        foreach (array_reverse($this->messages) as $message) {
            if (!$message instanceof AssistantMessage) {
                continue;
            }

            foreach ($message->getToolCalls() as $toolCall) {
                if ($id === $toolCall->getId()) {
                    return $toolCall;
                }
            }
        }

        return null;
    }

    /**
     * The unanswered tool calls of the last assistant message, as long as only tool messages follow it.
     *
     * @return list<ToolCall>
     */
    public function getPendingToolCalls(): array
    {
        $answered = [];
        foreach (array_reverse($this->messages) as $message) {
            if ($message instanceof ToolCallMessage) {
                $answered[$message->getToolCall()->getId()] = true;

                continue;
            }

            if (!$message instanceof AssistantMessage) {
                return [];
            }

            return array_values(array_filter($message->getToolCalls(), static fn (ToolCall $toolCall): bool => !isset($answered[$toolCall->getId()])));
        }

        return [];
    }

    /**
     * A copy of this bag answering the tool calls that a later message left behind unanswered, with their default
     * content, since platforms reject a conversation with an unanswered tool call before a later message.
     */
    public function withAnsweredToolCalls(): self
    {
        $messages = [];
        $answered = [];
        $toolCalls = [];
        foreach ($this->messages as $message) {
            if ($message instanceof ToolCallMessage) {
                $answered[$message->getToolCall()->getId()] = true;
                $messages[] = $message;

                continue;
            }

            foreach ($toolCalls as $toolCall) {
                if (!isset($answered[$toolCall->getId()])) {
                    $messages[] = Message::ofToolCall($toolCall, $toolCall->getDefaultContent());
                }
            }

            $toolCalls = $message instanceof AssistantMessage ? $message->getToolCalls() : [];
            $messages[] = $message;
        }

        if (\count($messages) === \count($this->messages)) {
            return $this;
        }

        $bag = clone $this;
        $bag->messages = $messages;

        return $bag;
    }

    /**
     * A copy of this bag with the tool call of the same id replaced by the given one, e.g. to approve it.
     *
     * @throws InvalidArgumentException if no assistant message has a tool call with the id of the given one
     */
    public function withToolCall(ToolCall $toolCall): self
    {
        foreach (array_reverse($this->messages) as $message) {
            if (!$message instanceof AssistantMessage) {
                continue;
            }

            foreach ($message->getToolCalls() as $part) {
                if ($part->getId() === $toolCall->getId()) {
                    return $this->replace($message->getId(), $message->withToolCall($toolCall));
                }
            }
        }

        throw new InvalidArgumentException(\sprintf('No assistant message has a tool call with id "%s".', $toolCall->getId()));
    }

    public function replace(AbstractUid&TimeBasedUidInterface $uuid, MessageInterface $newMessage): self
    {
        $position = null;
        foreach ($this->messages as $index => $message) {
            if (!$message->getId()->equals($uuid)) {
                continue;
            }

            if (null !== $position) {
                throw new InvalidArgumentException(\sprintf('More than one message found for Uuid: "%s".', $uuid->toRfc4122()));
            }

            $position = $index;
        }

        if (null === $position) {
            throw new InvalidArgumentException(\sprintf('No message found for Uuid: "%s".', $uuid->toRfc4122()));
        }

        $messages = clone $this;
        $messages->messages[$position] = $newMessage;

        return $messages;
    }

    public function withoutSystemMessage(): self
    {
        $messages = clone $this;
        $messages->messages = [];
        foreach ($this->messages as $message) {
            if (!$message instanceof SystemMessage) {
                $messages->messages[] = $message;
            }
        }

        return $messages;
    }

    /**
     * Clones the MessageBag without tool-call messages and tool-call-only assistant messages,
     * leaving only the conversational messages (user input and assistant messages carrying text).
     */
    public function withoutToolMessages(): self
    {
        $messages = clone $this;
        $messages->messages = [];
        foreach ($this->messages as $message) {
            if ($message instanceof ToolCallMessage) {
                continue;
            }

            if ($message instanceof AssistantMessage && null === $message->asText()) {
                continue;
            }

            $messages->messages[] = $message;
        }

        return $messages;
    }

    /**
     * Clones the MessageBag without previous system message and prepends the given one.
     */
    public function withSystemMessage(SystemMessage $message): self
    {
        $messages = $this->withoutSystemMessage();
        array_unshift($messages->messages, $message);

        return $messages;
    }

    /**
     * @return ($role is Role::User ? UserMessage : ($role is Role::Assistant ? AssistantMessage : ($role is Role::System ? SystemMessage : ToolCallMessage)))
     *
     * @throws InvalidArgumentException
     */
    public function latestAs(Role $role): MessageInterface
    {
        $class = match ($role) {
            Role::User => UserMessage::class,
            Role::Assistant => AssistantMessage::class,
            Role::System => SystemMessage::class,
            Role::ToolCall => ToolCallMessage::class,
        };

        for ($index = \count($this->messages) - 1; $index >= 0; --$index) {
            if ($this->messages[$index] instanceof $class) {
                return $this->messages[$index];
            }
        }

        throw new InvalidArgumentException(\sprintf('No message found for role "%s".', $role->name));
    }

    public function isLastMessageFrom(Role $role): bool
    {
        if ([] === $this->messages) {
            return false;
        }

        return $this->messages[\count($this->messages) - 1]->getRole() === $role;
    }

    public function containsAudio(): bool
    {
        foreach ($this->messages as $message) {
            if ($message instanceof UserMessage && $message->hasAudioContent()) {
                return true;
            }
        }

        return false;
    }

    public function containsImage(): bool
    {
        foreach ($this->messages as $message) {
            if ($message instanceof UserMessage && $message->hasImageContent()) {
                return true;
            }
        }

        return false;
    }

    public function count(): int
    {
        return \count($this->messages);
    }

    /**
     * @return \ArrayIterator<int, MessageInterface>
     */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->messages);
    }
}
