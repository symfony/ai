<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Bedrock\Meta;

use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;

final class TokenUsageExtractor implements TokenUsageExtractorInterface
{
    public function extract(RawResultInterface $rawResult, array $options = []): ?TokenUsage
    {
        $data = $rawResult->getData();
        $promptTokens = $data['prompt_token_count'] ?? null;
        $completionTokens = $data['generation_token_count'] ?? null;

        if (null === $promptTokens && null === $completionTokens) {
            return null;
        }

        return new TokenUsage(
            promptTokens: $promptTokens,
            completionTokens: $completionTokens,
        );
    }
}
