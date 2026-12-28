<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\MessageStore;

use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\ToolCallRound;
use Symfony\AI\Platform\Message\ToolCallStatus;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;

/**
 * Continues a stored conversation with the given messages. The stored messages win, except for the decisions of the
 * given messages: approving, rejecting or fulfilling a suspended tool call, and rejecting or fulfilling a started one.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @internal
 */
final class StoredConversation
{
    /**
     * Loads the conversation of the given messages, or the branch that took it over, and continues it with them.
     *
     * @throws InvalidArgumentException see {@see self::continue()}
     */
    public static function load(MessageStoreInterface $store, MessageBag $input): MessageBag
    {
        $stored = $store->load($input->getId());
        $leftBehind = [];
        while (null !== $continuation = $stored->getContinuation()) {
            foreach ($stored->getMessages() as $message) {
                $leftBehind[$message->getId()->toRfc4122()] = true;
            }

            $stored = $store->load($continuation);
        }

        if ([] !== $leftBehind) {
            // the branch replaced these messages, e.g. with a summary, so a caller passing them again must not bring them back
            $keptIds = array_flip(array_map(static fn (MessageInterface $message): string => $message->getId()->toRfc4122(), $stored->getMessages()));
            $messages = MessageBag::forId($stored->getId(), ...array_filter(
                $input->getMessages(),
                static fn (MessageInterface $message): bool => !isset($leftBehind[$id = $message->getId()->toRfc4122()]) || isset($keptIds[$id]),
            ));
            $messages->getMetadata()->set($input->getMetadata()->all());
            $input = $messages;
        }

        return self::continue($stored, $input);
    }

    /**
     * Returns the stored conversation with the decisions on its tool calls, followed by the given messages it doesn't
     * have yet.
     *
     * @throws InvalidArgumentException if a tool call got approved, rejected or fulfilled that is not suspended, or started and unanswered, in the stored conversation,
     *                                  or the given messages end with a tool call the stored conversation doesn't have and that is not just requested
     */
    public static function continue(MessageBag $stored, MessageBag $input): MessageBag
    {
        $storedIds = array_flip(array_map(static fn (MessageInterface $message): string => $message->getId()->toRfc4122(), $stored->getMessages()));

        $messages = self::takeOverDecisions($stored, $input)->merge(new MessageBag(...array_filter(
            $input->getMessages(),
            static fn (MessageInterface $message): bool => !isset($storedIds[$message->getId()->toRfc4122()]),
        )));
        $messages->getMetadata()->set(array_replace($stored->getMetadata()->all(), $input->getMetadata()->all()));

        if (null === $messages->getParent() && null !== $parent = $input->getParent()) {
            $messages = $messages->withParent($parent);
        }

        self::assertNoNewDecisions($messages, $storedIds);

        return $messages;
    }

    private static function takeOverDecisions(MessageBag $stored, MessageBag $input): MessageBag
    {
        $storedRound = $stored->getToolCallRound();
        $messages = $stored;
        foreach ($input->getMessages() as $message) {
            if ($message instanceof AssistantMessage) {
                $messages = self::withDecisions($messages, $message, $storedRound);
            }
        }

        return $messages;
    }

    /**
     * The agent executes or answers the pending tool calls on resume, so their decisions must come from the store.
     *
     * @param array<string, int> $storedIds
     */
    private static function assertNoNewDecisions(MessageBag $messages, array $storedIds): void
    {
        $round = $messages->getToolCallRound();
        if (null === $round || isset($storedIds[$round->getAssistantMessage()->getId()->toRfc4122()])) {
            return;
        }

        foreach ($round->getToolCalls(ToolCallStatus::AwaitingDecision, ToolCallStatus::Ready, ToolCallStatus::Unfinished) as $toolCall) {
            throw new InvalidArgumentException(\sprintf('The tool call "%s" with id "%s" is "%s", but not part of the stored conversation, only a stored suspended tool call can be decided.', $toolCall->getName(), $toolCall->getId(), $toolCall->getState()->value));
        }
    }

    private static function withDecisions(MessageBag $stored, AssistantMessage $message, ?ToolCallRound $storedRound): MessageBag
    {
        $storedMessage = null;
        foreach ($stored->getMessages() as $candidate) {
            if ($candidate->getId()->equals($message->getId())) {
                $storedMessage = $candidate;
            }
        }

        if (!$storedMessage instanceof AssistantMessage) {
            return $stored;
        }

        // matched by position, since providers like Gemini before 3.0 leave the ids empty
        $storedToolCalls = $storedMessage->getToolCalls();
        $toolCalls = array_values($message->getToolCalls());
        if (\count($toolCalls) !== \count($storedToolCalls)) {
            throw new InvalidArgumentException(\sprintf('The message "%s" has %d tool calls in the stored conversation, but %d given.', $message->getId()->toRfc4122(), \count($storedToolCalls), \count($toolCalls)));
        }

        $isStoredRound = null !== $storedRound && $storedRound->getAssistantMessage()->getId()->equals($storedMessage->getId());
        $decided = $storedToolCalls;
        foreach ($toolCalls as $position => $toolCall) {
            $storedToolCall = $storedToolCalls[$position];

            // only the decisions within the conversation of the subagent count, never the state the given call claims
            if ($storedToolCall->isSuspended() && null !== $storedToolCall->getDelegation() && null !== $toolCall->getDelegation() && ($toolCall->isSuspended() || $toolCall->isApproved())) {
                $delegation = self::takeOverDecisions($storedToolCall->getDelegation(), $toolCall->getDelegation());
                if ($delegation === $storedToolCall->getDelegation()) {
                    continue;
                }

                if (!$isStoredRound || ToolCallStatus::AwaitingDecision !== $storedRound->getStatus($position)) {
                    throw self::undecidable($toolCall);
                }

                $decided[$position] = $storedToolCall->withDelegation($delegation);

                continue;
            }

            $isDecision = \in_array($toolCall->getState(), [ToolCallState::Approved, ToolCallState::Rejected, ToolCallState::Fulfilled], true);

            if ($storedToolCall->getState() === $toolCall->getState() || !$isDecision) {
                continue;
            }

            // an unfinished call may or may not have run, so it can only be answered, never run again
            $status = $isStoredRound ? $storedRound->getStatus($position) : ToolCallStatus::Answered;
            $isDecidable = ToolCallStatus::AwaitingDecision === $status || (ToolCallStatus::Unfinished === $status && !$toolCall->isApproved());

            if ($toolCall->isApproved() && (null !== $storedToolCall->getDelegation() || null !== $toolCall->getDelegation())) {
                $isDecidable = false;
            }

            if (!$isDecidable || $storedToolCall->getName() !== $toolCall->getName() || $storedToolCall->getId() !== $toolCall->getId()) {
                throw self::undecidable($toolCall);
            }

            $decided[$position] = $toolCall;
        }

        return $decided === $storedToolCalls ? $stored : $stored->replace($storedMessage->getId(), $storedMessage->withToolCalls(...$decided));
    }

    private static function undecidable(ToolCall $toolCall): InvalidArgumentException
    {
        return new InvalidArgumentException(\sprintf('The tool call "%s" with id "%s" can only be approved, rejected or fulfilled while it is suspended.', $toolCall->getName(), $toolCall->getId()));
    }
}
