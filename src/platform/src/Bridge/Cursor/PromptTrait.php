<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor;

use Symfony\AI\Platform\Exception\InvalidArgumentException;

/**
 * What the CLI and the API have in common: both take a single text and no tools.
 *
 * @internal
 *
 * @author Gumbraise
 */
trait PromptTrait
{
    /**
     * @param array<string|int, mixed>|string $payload
     * @param array<string, mixed>            $options
     */
    private function buildPrompt(array|string $payload, array $options): string
    {
        if ([] !== ($options['tools'] ?? [])) {
            throw new InvalidArgumentException('Cursor does not support tool calling.');
        }

        if (isset($options['response_format'])) {
            throw new InvalidArgumentException('Cursor does not support structured output.');
        }

        if (\is_string($payload)) {
            $payload = ['prompt' => $payload];
        }

        if (!\is_string($payload['prompt'] ?? null) || '' === $payload['prompt']) {
            throw new InvalidArgumentException('Cursor needs a non-empty prompt: pass a string or a MessageBag ending with a user message.');
        }

        $parts = [];

        if ([] !== ($payload['instructions'] ?? [])) {
            $parts[] = "Instructions:\n".implode("\n", $payload['instructions']);
        }

        // A resumed session already holds its history.
        if (!isset($options['session_id']) && [] !== ($payload['history'] ?? [])) {
            $parts[] = "Previous messages of this conversation:\n".implode("\n", $payload['history']);
        }

        $parts[] = $payload['prompt'];

        return implode("\n\n", $parts);
    }
}
