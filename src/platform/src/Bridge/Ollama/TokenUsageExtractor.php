<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Ollama;

use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 */
final class TokenUsageExtractor implements TokenUsageExtractorInterface
{
    public function extract(RawResultInterface $rawResult, array $options = []): ?TokenUsageInterface
    {
        if ($options['stream'] ?? false) {
            // Streams have to be handled manually as the tokens are part of the streamed chunks
            return null;
        }

        $payload = $rawResult->getData();

        if (!isset($payload['prompt_eval_count']) || (!isset($payload['eval_count']) && !isset($payload['embeddings']))) {
            return null;
        }

        return new TokenUsage(
            promptTokens: $payload['prompt_eval_count'],
            completionTokens: $payload['eval_count'] ?? null,
            cachedTokens: $payload['prompt_eval_cached_count'] ?? null,
            totalTokens: $payload['prompt_eval_count'] + $payload['eval_count'],
            model: $payload['model'] ?? null,
        );
    }
}
