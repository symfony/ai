<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor\Contract;

use Symfony\AI\Platform\Bridge\Cursor\Cursor;
use Symfony\AI\Platform\Contract\Normalizer\ModelContractNormalizer;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Model;

/**
 * Splits a conversation into a prompt, instructions and history: the CLI only takes one text.
 *
 * @author Gumbraise
 */
final class MessageBagNormalizer extends ModelContractNormalizer
{
    /**
     * @param MessageBag $data
     *
     * @return array{prompt: string, instructions: list<string>, history: list<string>}
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        $messages = $data->getMessages();
        $last = array_pop($messages);

        if (!$last instanceof UserMessage) {
            throw new InvalidArgumentException('The last message sent to Cursor must be a user message.');
        }

        $instructions = [];
        $history = [];
        foreach ($messages as $message) {
            if ($message instanceof SystemMessage) {
                $instructions[] = (string) $message->getContent();
            } elseif ($message instanceof UserMessage) {
                $history[] = 'User: '.$this->extractText($message);
            } elseif ($message instanceof AssistantMessage && !$message->hasToolCalls()) {
                $history[] = 'Assistant: '.$message->asText();
            } else {
                throw new InvalidArgumentException('Cursor does not support tool calling.');
            }
        }

        return [
            'prompt' => $this->extractText($last),
            'instructions' => $instructions,
            'history' => $history,
        ];
    }

    protected function supportedDataClass(): string
    {
        return MessageBag::class;
    }

    protected function supportsModel(Model $model): bool
    {
        return $model instanceof Cursor;
    }

    private function extractText(UserMessage $message): string
    {
        $parts = [];
        foreach ($message->getContent() as $content) {
            if (!$content instanceof Text) {
                throw new InvalidArgumentException(\sprintf('Cursor only accepts text content, got "%s".', get_debug_type($content)));
            }

            $parts[] = $content->getText();
        }

        return implode("\n", $parts);
    }
}
