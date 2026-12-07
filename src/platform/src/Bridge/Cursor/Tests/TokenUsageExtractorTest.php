<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Cursor\TokenUsageExtractor;
use Symfony\AI\Platform\Result\InMemoryRawResult;

final class TokenUsageExtractorTest extends TestCase
{
    public function testExtractsTheUsageOfTheResult()
    {
        $usage = (new TokenUsageExtractor())->extract(new InMemoryRawResult(['usage' => [
            'inputTokens' => 10,
            'outputTokens' => 4,
            'reasoningTokens' => 3,
            'cacheReadTokens' => 2,
            'cacheWriteTokens' => 1,
        ]]));

        $this->assertNotNull($usage);
        $this->assertSame(10, $usage->getPromptTokens());
        $this->assertSame(4, $usage->getCompletionTokens());
        $this->assertSame(3, $usage->getThinkingTokens());
        $this->assertSame(2, $usage->getCacheReadTokens());
        $this->assertSame(1, $usage->getCacheCreationTokens());
    }

    public function testReturnsNothingWhenStreamingOrWithoutUsage()
    {
        $extractor = new TokenUsageExtractor();

        $this->assertNull($extractor->extract(new InMemoryRawResult(['usage' => []]), ['stream' => true]));
        $this->assertNull($extractor->extract(new InMemoryRawResult()));
    }
}
