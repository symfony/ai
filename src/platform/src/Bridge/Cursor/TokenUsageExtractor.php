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

use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

/**
 * @author Gumbraise
 */
final class TokenUsageExtractor implements TokenUsageExtractorInterface
{
    public function extract(RawResultInterface $rawResult, array $options = []): ?TokenUsageInterface
    {
        // When streaming, the usage is yielded at the end of the stream.
        if ($options['stream'] ?? false) {
            return null;
        }

        $usage = $rawResult->getData()['usage'] ?? null;

        return \is_array($usage) ? self::fromUsage($usage) : null;
    }

    /**
     * @param array<string, mixed> $usage The "usage" field of a "result" event
     */
    public static function fromUsage(array $usage): TokenUsage
    {
        return new TokenUsage(
            promptTokens: $usage['inputTokens'] ?? null,
            completionTokens: $usage['outputTokens'] ?? null,
            thinkingTokens: $usage['reasoningTokens'] ?? null,
            cacheCreationTokens: $usage['cacheWriteTokens'] ?? null,
            cacheReadTokens: $usage['cacheReadTokens'] ?? null,
        );
    }
}
