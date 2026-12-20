<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Toolbox\Event;

use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Dispatched by the agent after it executed the tool calls of a model round, before the messages answering them join
 * the conversation, so a listener can rewrite the content the model gets, e.g. to mark it as untrusted or to redact it.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolResultsConverted
{
    /**
     * @param list<ToolCall>   $toolCalls
     * @param list<ToolResult> $toolResults one per tool call, in the same order
     * @param list<string>     $contents    the tool results converted for the model, in the same order
     * @param MessageBag       $messages    the conversation the tool call messages join
     */
    public function __construct(
        private readonly array $toolCalls,
        private readonly array $toolResults,
        private array $contents,
        private readonly MessageBag $messages,
    ) {
    }

    /**
     * @return list<ToolCall>
     */
    public function getToolCalls(): array
    {
        return $this->toolCalls;
    }

    public function getToolResult(ToolCall $toolCall): ToolResult
    {
        return $this->toolResults[$this->position($toolCall)];
    }

    /**
     * The tool result of the call, converted for the model.
     */
    public function getContent(ToolCall $toolCall): string
    {
        return $this->contents[$this->position($toolCall)];
    }

    public function setContent(ToolCall $toolCall, string $content): void
    {
        $this->contents[$this->position($toolCall)] = $content;
    }

    /**
     * @return list<string> in the order of the tool calls
     */
    public function getContents(): array
    {
        return $this->contents;
    }

    public function getMessages(): MessageBag
    {
        return $this->messages;
    }

    private function position(ToolCall $toolCall): int
    {
        // matched by identity first, since providers like Gemini before 3.0 leave the ids empty
        foreach ($this->toolCalls as $i => $current) {
            if ($current === $toolCall) {
                return $i;
            }
        }

        foreach ($this->toolCalls as $i => $current) {
            if ('' !== $toolCall->getId() && $current->getId() === $toolCall->getId()) {
                return $i;
            }
        }

        throw new InvalidArgumentException(\sprintf('The round has no call of tool "%s" with id "%s".', $toolCall->getName(), $toolCall->getId()));
    }
}
