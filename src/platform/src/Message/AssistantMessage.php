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
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Metadata\MetadataAwareTrait;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Uid\Uuid;

/**
 * @author Denis Zunke <denis.zunke@gmail.com>
 */
final class AssistantMessage implements MessageInterface
{
    use IdentifierAwareTrait;
    use MetadataAwareTrait;

    /**
     * @var ContentInterface[]
     */
    private readonly array $content;

    private ?int $toolRound = null;

    public function __construct(ContentInterface ...$content)
    {
        $this->content = $content;
        $this->id = Uuid::v7();
    }

    public function getRole(): Role
    {
        return Role::Assistant;
    }

    /**
     * @return ContentInterface[]
     */
    public function getContent(): array
    {
        return $this->content;
    }

    public function hasToolCalls(): bool
    {
        foreach ($this->content as $part) {
            if ($part instanceof ToolCall) {
                return true;
            }
        }

        return false;
    }

    /**
     * A copy of this message, keeping its id, with its tool calls replaced by the given ones in the same order.
     *
     * @throws InvalidArgumentException if the number of tool calls differs from the message's
     */
    public function withToolCalls(ToolCall ...$toolCalls): self
    {
        $toolCalls = array_values($toolCalls);
        if (\count($toolCalls) !== \count($this->getToolCalls())) {
            throw new InvalidArgumentException(\sprintf('The message has %d tool calls, %d given.', \count($this->getToolCalls()), \count($toolCalls)));
        }

        $i = 0;
        $content = [];
        foreach ($this->content as $part) {
            $content[] = $part instanceof ToolCall ? $toolCalls[$i++] : $part;
        }

        return $this->withContent($content);
    }

    /**
     * @return positive-int|null the number of the tool calling round within its turn, if the agent asked for tool calls with this message
     */
    public function getToolRound(): ?int
    {
        return $this->toolRound;
    }

    /**
     * @param positive-int $toolRound
     */
    public function withToolRound(int $toolRound): self
    {
        if ($toolRound < 1) {
            throw new InvalidArgumentException(\sprintf('The tool round must be at least 1, %d given.', $toolRound));
        }

        $message = $this->withContent($this->content);
        $message->toolRound = $toolRound;

        return $message;
    }

    /**
     * @return ToolCall[]
     */
    public function getToolCalls(): array
    {
        $parts = [];
        foreach ($this->content as $part) {
            if ($part instanceof ToolCall) {
                $parts[] = $part;
            }
        }

        return $parts;
    }

    public function hasThinking(): bool
    {
        foreach ($this->content as $part) {
            if ($part instanceof Thinking) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Thinking[]
     */
    public function getThinking(): array
    {
        $parts = [];
        foreach ($this->content as $part) {
            if ($part instanceof Thinking) {
                $parts[] = $part;
            }
        }

        return $parts;
    }

    public function asText(): ?string
    {
        $textParts = [];
        foreach ($this->content as $part) {
            if ($part instanceof Text) {
                $textParts[] = $part->getText();
            }
        }

        if ([] === $textParts) {
            return null;
        }

        return implode('', $textParts);
    }

    /**
     * @param ContentInterface[] $content
     */
    private function withContent(array $content): self
    {
        $message = new self(...$content);
        $message->id = $this->id;
        $message->toolRound = $this->toolRound;
        $message->getMetadata()->set($this->getMetadata()->all());

        return $message;
    }
}
