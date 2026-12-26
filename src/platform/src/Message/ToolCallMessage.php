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
use Symfony\AI\Platform\Metadata\MetadataAwareTrait;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Uid\Uuid;

/**
 * @author Denis Zunke <denis.zunke@gmail.com>
 */
final class ToolCallMessage implements MessageInterface
{
    use IdentifierAwareTrait;
    use MetadataAwareTrait;

    /**
     * @var ContentInterface[]
     */
    private readonly array $content;

    private ?int $position = null;

    public function __construct(
        private readonly ToolCall $toolCall,
        ContentInterface ...$content,
    ) {
        $this->id = Uuid::v7();
        $this->content = $content;
    }

    public function getRole(): Role
    {
        return Role::ToolCall;
    }

    public function getToolCall(): ToolCall
    {
        return $this->toolCall;
    }

    /**
     * The position of the answered tool call in the assistant message this answer follows, null if only its id links them.
     */
    public function getPosition(): ?int
    {
        return $this->position;
    }

    /**
     * @throws InvalidArgumentException if the position is negative
     */
    public function withPosition(int $position): self
    {
        if ($position < 0) {
            throw new InvalidArgumentException(\sprintf('The position of a tool call cannot be negative, %d given.', $position));
        }

        $message = new self($this->toolCall, ...$this->content);
        $message->id = $this->id;
        $message->position = $position;
        $message->getMetadata()->set($this->getMetadata()->all());

        return $message;
    }

    /**
     * @return ContentInterface[]
     */
    public function getContent(): array
    {
        return $this->content;
    }

    public function asText(): ?string
    {
        $textParts = [];
        foreach ($this->content as $content) {
            if ($content instanceof Text) {
                $textParts[] = $content->getText();
            }
        }

        if ([] === $textParts) {
            return null;
        }

        return implode(' ', $textParts);
    }
}
