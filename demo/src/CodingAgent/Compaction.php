<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\CodingAgent;

use Symfony\AI\Agent\Execution\Event\PreModelRequest;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Continues a conversation that got too long in a branch, which starts with a summary of the older messages.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsEventListener]
final class Compaction
{
    private const MAX_TOKENS = 30_000;
    private const BYTES_PER_TOKEN = 4;
    private const KEPT_ROUNDS = 2;
    private const MODEL = 'gpt-6-luna';

    public function __construct(
        #[Autowire(service: 'ai.platform.openai')]
        private readonly PlatformInterface $platform,
        // lazy, since the event is dispatched for the agents of the web demos too
        #[Autowire(lazy: true)]
        private readonly Screen $screen,
    ) {
    }

    public function __invoke(PreModelRequest $event): void
    {
        if ('coding' !== $event->getAgentName()) {
            return;
        }

        $messages = $event->getMessages();
        [$older, $recent] = $this->split($messages);

        if (\count($older) < 2 || $this->usedTokens($messages) < self::MAX_TOKENS) {
            return;
        }

        $this->screen->print('Compacting the conversation ...', 'magenta');

        $summary = $this->platform->invoke(self::MODEL, new MessageBag(
            Message::forSystem('Summarize the transcript of a coding agent, so that it can continue without it. Keep the requests of the user, decisions, findings, touched files and open steps.'),
            Message::ofUser(implode(\PHP_EOL, \array_map($this->describe(...), $older))),
        ))->asText();

        $event->continueIn($messages->branch($older[array_key_last($older)]->getId(), ...array_filter([
            $messages->getSystemMessage(),
            Message::ofUser('Summary of the work so far: '.$summary),
            ...$recent,
        ])));
    }

    /**
     * The tokens of the last request and its answer, plus an estimate for the messages added since, e.g. tool results.
     */
    private function usedTokens(MessageBag $messages): int
    {
        $added = 0;
        foreach (array_reverse($messages->getMessages()) as $message) {
            $usage = $message instanceof AssistantMessage ? $message->getMetadata()->get('token_usage') : null;
            if ($usage instanceof TokenUsageInterface) {
                return $usage->getPromptTokens() + $usage->getCompletionTokens() + $added;
            }

            $added += intdiv(\strlen($this->describe($message)), self::BYTES_PER_TOKEN);
        }

        return $added;
    }

    /**
     * @return array{list<MessageInterface>, list<MessageInterface>} the messages to summarize and the ones to keep
     */
    private function split(MessageBag $messages): array
    {
        $messages = $messages->withoutSystemMessage()->getMessages();
        // cutting right before an assistant message keeps its tool calls and their results together
        $rounds = array_keys(array_filter($messages, static fn (MessageInterface $message): bool => $message instanceof AssistantMessage));
        $cut = $rounds[\count($rounds) - self::KEPT_ROUNDS] ?? 0;

        return [\array_slice($messages, 0, $cut), \array_slice($messages, $cut)];
    }

    private function describe(MessageInterface $message): string
    {
        if ($message instanceof ToolCallMessage) {
            return \sprintf('Result of %s: %s', $message->getToolCall()->getName(), $message->asText());
        }

        if ($message instanceof AssistantMessage) {
            $toolCalls = \array_map(static fn (ToolCall $toolCall): string => $toolCall->getName().json_encode($toolCall->getArguments()), $message->getToolCalls());

            return \sprintf('Agent: %s %s', $message->asText(), implode(', ', $toolCalls));
        }

        return 'User: '.($message instanceof UserMessage ? $message->asText() : '');
    }
}
