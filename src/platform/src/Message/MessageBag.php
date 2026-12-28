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
use Symfony\AI\Platform\Result\ToolCallState;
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

    private ?BranchPoint $parent = null;

    private (AbstractUid&TimeBasedUidInterface)|null $continuation = null;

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
     * A new conversation with its own id and the given messages, continuing this one after the message with the given id,
     * or starting before its first message with null.
     *
     * @throws InvalidArgumentException if no message has the given id
     */
    public function branch((AbstractUid&TimeBasedUidInterface)|null $after, MessageInterface ...$messages): self
    {
        $ids = array_map(static fn (MessageInterface $message): string => $message->getId()->toRfc4122(), $this->messages);
        if (null !== $after && !\in_array($after->toRfc4122(), $ids, true)) {
            throw new InvalidArgumentException(\sprintf('No message found for Uuid: "%s".', $after->toRfc4122()));
        }

        $branch = (new self(...$messages))->withParent(new BranchPoint($this->id, $after));
        $branch->getMetadata()->set($this->getMetadata()->all());

        return $branch;
    }

    /**
     * Where this conversation branched from another one, null if it didn't.
     */
    public function getParent(): ?BranchPoint
    {
        return $this->parent;
    }

    public function withParent(BranchPoint $parent): self
    {
        $messages = clone $this;
        $messages->parent = $parent;

        return $messages;
    }

    /**
     * The id of the branch that took over this conversation, null if none did.
     */
    public function getContinuation(): (AbstractUid&TimeBasedUidInterface)|null
    {
        return $this->continuation;
    }

    public function withContinuation(AbstractUid&TimeBasedUidInterface $id): self
    {
        $messages = clone $this;
        $messages->continuation = $id;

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
     * The round of tool calls the conversation ends with: the last assistant message, as long as it asks for tool
     * calls and only tool call messages follow it.
     */
    public function getToolCallRound(): ?ToolCallRound
    {
        $answers = [];
        foreach (array_reverse($this->messages) as $message) {
            if ($message instanceof ToolCallMessage) {
                array_unshift($answers, $message);

                continue;
            }

            if (!$message instanceof AssistantMessage || !$message->hasToolCalls()) {
                return null;
            }

            return new ToolCallRound($message, ...$answers);
        }

        return null;
    }

    /**
     * The tool calls of the round the conversation ends with, see {@see self::getToolCallRound()}.
     *
     * @return list<ToolCall> the tool calls with one of the given statuses, or all of them
     */
    public function getToolCalls(ToolCallStatus ...$statuses): array
    {
        return $this->getToolCallRound()?->getToolCalls(...$statuses) ?? [];
    }

    /**
     * A copy of this bag answering the tool calls that a later message left behind unanswered, with their default
     * content, since platforms reject a conversation with an unanswered tool call before a later message.
     */
    public function withAnsweredToolCalls(): self
    {
        $messages = [];
        $assistantMessage = null;
        $answers = [];
        foreach ($this->messages as $message) {
            if ($message instanceof ToolCallMessage) {
                $answers[] = $message;
                $messages[] = $message;

                continue;
            }

            if (null !== $assistantMessage) {
                $round = new ToolCallRound($assistantMessage, ...$answers);
                foreach ($round->getToolCalls(ToolCallStatus::Open, ToolCallStatus::AwaitingDecision, ToolCallStatus::Ready, ToolCallStatus::Unfinished) as $toolCall) {
                    $messages[] = Message::ofToolCall($toolCall, self::leftBehindAnswer($toolCall));
                }
            }

            $assistantMessage = $message instanceof AssistantMessage && $message->hasToolCalls() ? $message : null;
            $answers = [];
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
     * @throws InvalidArgumentException if no assistant message has a tool call with the id of the given one, or the latest one has several
     */
    public function withToolCall(ToolCall $toolCall): self
    {
        foreach (array_reverse($this->messages) as $message) {
            if (!$message instanceof AssistantMessage) {
                continue;
            }

            $toolCalls = $message->getToolCalls();
            $positions = array_keys(array_filter($toolCalls, static fn (ToolCall $part): bool => $part->getId() === $toolCall->getId()));
            if ([] === $positions) {
                continue;
            }

            if (\count($positions) > 1) {
                throw new InvalidArgumentException(\sprintf('The assistant message has %d tool calls with id "%s", replace them with AssistantMessage::withToolCalls() instead.', \count($positions), $toolCall->getId()));
            }

            $toolCalls[$positions[0]] = $toolCall;

            return $this->replace($message->getId(), $message->withToolCalls(...$toolCalls));
        }

        throw new InvalidArgumentException(\sprintf('No assistant message has a tool call with id "%s".', $toolCall->getId()));
    }

    /**
     * A copy of this bag with decisions on the tool calls the conversation waits for, also in the conversations of
     * its subagents.
     *
     * The callback gets each suspended or unfinished tool call and the call of the subagent it belongs to, if any. It
     * returns the approved, rejected or fulfilled tool call, or the unchanged one to leave it undecided.
     *
     * @param callable(ToolCall, ToolCall|null): ToolCall $decide
     */
    public function withDecidedToolCalls(callable $decide): self
    {
        return $this->decideToolCalls($decide, null);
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

    private static function leftBehindAnswer(ToolCall $toolCall): string
    {
        return match ($toolCall->getState()) {
            ToolCallState::Requested => 'The tool call was not answered.',
            ToolCallState::Suspended => 'The tool call was suspended and neither approved nor rejected.',
            ToolCallState::Approved => $toolCall->isStarted() ? 'The tool call was started, but its result is unknown.' : 'The tool call was approved, but not executed.',
            ToolCallState::Rejected => $toolCall->getReason() ?? 'The tool call was rejected.',
            ToolCallState::Fulfilled => $toolCall->getContent() ?? '',
        };
    }

    /**
     * @param callable(ToolCall, ToolCall|null): ToolCall $decide
     */
    private function decideToolCalls(callable $decide, ?ToolCall $parent): self
    {
        $round = $this->getToolCallRound();
        if (null === $round) {
            return $this;
        }

        $message = $round->getAssistantMessage();
        // by position, since ids can repeat
        $toolCalls = array_values($message->getToolCalls());
        foreach ($toolCalls as $position => $toolCall) {
            if (!\in_array($round->getStatus($position), [ToolCallStatus::AwaitingDecision, ToolCallStatus::Unfinished], true)) {
                continue;
            }

            $delegation = $toolCall->getDelegation();
            $toolCalls[$position] = $toolCall->isSuspended() && null !== $delegation
                ? $toolCall->withDelegation($delegation->decideToolCalls($decide, $toolCall))
                : $decide($toolCall, $parent);
        }

        return $this->replace($message->getId(), $message->withToolCalls(...$toolCalls));
    }
}
