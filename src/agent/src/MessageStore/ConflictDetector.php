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

use Symfony\AI\Agent\Exception\ConflictException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\ToolCallStatus;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;

/**
 * Detects messages that were saved in the meantime, using the id of the last stored message as version.
 *
 * Approving or rejecting a suspended tool call changes a stored message in place, so the version also covers the
 * state and the decision of the tool calls, and a tool call decided in the meantime conflicts. The same goes for the
 * branch that continues the conversation, after which it takes no other messages.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ConflictDetector
{
    /**
     * @throws ConflictException if the messages don't start with the stored ones, or change a stored tool call other
     *                           than by approving, rejecting or fulfilling a suspended one, starting an approved one,
     *                           or rejecting or fulfilling a started one, each only while it is unanswered in the round
     *                           the stored messages end with
     */
    public static function assertContinues(MessageBag $stored, MessageBag $messages): void
    {
        $storedIds = array_map(self::id(...), $stored->getMessages());
        $ids = array_map(self::id(...), \array_slice($messages->getMessages(), 0, \count($storedIds)));

        if ($storedIds !== $ids) {
            throw ConflictException::forMessages($messages);
        }

        $continuation = $stored->getContinuation();
        if (null !== $continuation && (!$continuation->equals($messages->getContinuation()) || \count($stored) !== \count($messages))) {
            throw ConflictException::forMessages($messages);
        }

        $round = $stored->getToolCallRound();
        $toolCalls = self::toolCalls($messages, true);
        foreach ($stored->getMessages() as $message) {
            if (!$message instanceof AssistantMessage) {
                continue;
            }

            foreach ($message->getToolCalls() as $position => $storedToolCall) {
                $toolCall = $toolCalls[self::id($message).'#'.$position] ?? $storedToolCall;
                if (self::decision($toolCall) === self::decision($storedToolCall)) {
                    continue;
                }

                // an answered tool call, or one of an earlier round, is history
                if (null === $round || $message !== $round->getAssistantMessage() || ToolCallStatus::Answered === $round->getStatus($position)
                    || !self::isTransition($storedToolCall, $toolCall)) {
                    throw ConflictException::forMessages($messages);
                }
            }
        }
    }

    /**
     * @return string the id of the last message, or an empty string without messages; a hash of 36 characters once
     *                tool calls of the messages carry a state or a branch continues them
     */
    public static function version(MessageBag $messages): string
    {
        $all = $messages->getMessages();
        if ([] === $all) {
            return '';
        }

        $version = self::id($all[array_key_last($all)]);

        $toolCalls = self::toolCalls($messages);
        $continuation = $messages->getContinuation();
        if ([] === $toolCalls && null === $continuation) {
            return $version;
        }

        $fingerprint = $version.(null === $continuation ? '' : '>'.$continuation->toRfc4122());
        foreach ($toolCalls as $key => $toolCall) {
            $fingerprint .= '|'.$key.'='.self::decision($toolCall);
        }

        return substr(hash('sha256', $fingerprint), 0, 36);
    }

    private static function isTransition(ToolCall $stored, ToolCall $toolCall): bool
    {
        if ($toolCall->getState() === $stored->getState() && $toolCall->getStartToken() === $stored->getStartToken()) {
            return false;
        }

        $answered = \in_array($toolCall->getState(), [ToolCallState::Rejected, ToolCallState::Fulfilled], true);

        return match (true) {
            $stored->isSuspended() => $toolCall->isApproved() || $answered,
            $stored->isStarted() => $answered,
            $stored->isApproved() => $toolCall->isStarted() && $toolCall->getArguments() === $stored->getArguments(),
            default => false,
        };
    }

    /**
     * @return array<string, ToolCall> keyed by message id and position, since providers like Ollama reuse tool call
     *                                 ids across rounds; only the ones that are not just requested by default
     */
    private static function toolCalls(MessageBag $messages, bool $withRequested = false): array
    {
        $toolCalls = [];
        foreach ($messages->getMessages() as $message) {
            if (!$message instanceof AssistantMessage) {
                continue;
            }

            foreach ($message->getToolCalls() as $position => $toolCall) {
                if ($withRequested || ToolCallState::Requested !== $toolCall->getState()) {
                    $toolCalls[self::id($message).'#'.$position] = $toolCall;
                }
            }
        }

        return $toolCalls;
    }

    private static function decision(ToolCall $toolCall): string
    {
        return $toolCall->getState()->value.':'.$toolCall->getStartToken().':'.hash('xxh128', serialize([$toolCall->getArguments(), $toolCall->getReason(), $toolCall->getContent()]));
    }

    private static function id(MessageInterface $message): string
    {
        return $message->getId()->toRfc4122();
    }
}
