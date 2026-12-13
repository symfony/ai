<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Bedrock\Nova;

use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class TokenUsageExtractor implements TokenUsageExtractorInterface
{
    public function extract(RawResultInterface $rawResult, array $options = []): ?TokenUsage
    {
        $usage = $rawResult->getData()['usage'] ?? null;

        if (null === $usage) {
            return null;
        }

        // InvokeModel names the cache fields differently than the Converse API
        $cacheCreationTokens = $usage['cacheWriteInputTokenCount'] ?? null;
        $cacheReadTokens = $usage['cacheReadInputTokenCount'] ?? null;

        $cachedTokens = null;
        if (null !== $cacheCreationTokens || null !== $cacheReadTokens) {
            $cachedTokens = ($cacheCreationTokens ?? 0) + ($cacheReadTokens ?? 0);
        }

        return new TokenUsage(
            promptTokens: $usage['inputTokens'] ?? null,
            completionTokens: $usage['outputTokens'] ?? null,
            cachedTokens: $cachedTokens,
            cacheCreationTokens: $cacheCreationTokens,
            cacheReadTokens: $cacheReadTokens,
            totalTokens: $usage['totalTokens'] ?? null,
        );
    }
}
