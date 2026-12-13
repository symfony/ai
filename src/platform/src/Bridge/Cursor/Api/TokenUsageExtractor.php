<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor\Api;

use Symfony\AI\Platform\Bridge\Cursor\TokenUsageExtractor as CliTokenUsageExtractor;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

/**
 * The API reports the usage of a run on a separate endpoint.
 *
 * @author Gumbraise
 */
final class TokenUsageExtractor implements TokenUsageExtractorInterface
{
    public function extract(RawResultInterface $rawResult, array $options = []): ?TokenUsageInterface
    {
        // When streaming, the usage is yielded at the end of the stream.
        if (($options['stream'] ?? false) || !$rawResult instanceof RawApiResult) {
            return null;
        }

        $usage = $rawResult->getUsage();

        return [] === $usage ? null : CliTokenUsageExtractor::fromUsage($usage);
    }
}
