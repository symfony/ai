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

/**
 * Dispatched by the agent after it executed the tool calls of a model round, before the messages answering them join
 * the conversation, so a listener can rewrite the content the model gets, e.g. to mark it as untrusted or to redact it.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolResultsConverted
{
    /**
     * @var list<ToolResult>
     */
    private array $toolResults;

    /**
     * @var list<string>
     */
    private array $contents;

    /**
     * @param list<ToolResult> $toolResults
     * @param list<string>     $contents    the tool results converted for the model, in the same order
     *
     * @throws InvalidArgumentException if the number of contents differs from the number of tool results
     */
    public function __construct(array $toolResults, array $contents)
    {
        if (\count($toolResults) !== \count($contents)) {
            throw new InvalidArgumentException(\sprintf('Expected one content per tool result, got %d contents for %d tool results.', \count($contents), \count($toolResults)));
        }

        $this->toolResults = array_values($toolResults);
        $this->contents = array_values($contents);
    }

    /**
     * @return list<ToolResult>
     */
    public function getToolResults(): array
    {
        return $this->toolResults;
    }

    /**
     * The tool result, converted for the model.
     */
    public function getContent(ToolResult $toolResult): string
    {
        return $this->contents[$this->position($toolResult)];
    }

    public function setContent(ToolResult $toolResult, string $content): void
    {
        $this->contents[$this->position($toolResult)] = $content;
    }

    /**
     * @return list<string> in the order of the tool results
     */
    public function getContents(): array
    {
        return $this->contents;
    }

    private function position(ToolResult $toolResult): int
    {
        foreach ($this->toolResults as $i => $current) {
            if ($current === $toolResult) {
                return $i;
            }
        }

        throw new InvalidArgumentException(\sprintf('The round has no such result of tool "%s".', $toolResult->getToolCall()->getName()));
    }
}
