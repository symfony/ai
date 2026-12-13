<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Bedrock\Tests\Nova;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Bedrock\Nova\TokenUsageExtractor;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class TokenUsageExtractorTest extends TestCase
{
    public function testItLeavesCacheTokensNullWithoutCacheFields()
    {
        $tokenUsage = (new TokenUsageExtractor())->extract(new InMemoryRawResult([
            'usage' => ['inputTokens' => 3, 'outputTokens' => 10],
        ]));

        $this->assertInstanceOf(TokenUsage::class, $tokenUsage);
        $this->assertSame(3, $tokenUsage->getPromptTokens());
        $this->assertSame(10, $tokenUsage->getCompletionTokens());
        $this->assertNull($tokenUsage->getCachedTokens());
        $this->assertNull($tokenUsage->getCacheCreationTokens());
        $this->assertNull($tokenUsage->getCacheReadTokens());
    }

    public function testItExtractsCacheReadTokensOnly()
    {
        $tokenUsage = (new TokenUsageExtractor())->extract(new InMemoryRawResult([
            'usage' => ['inputTokens' => 3, 'outputTokens' => 10, 'cacheReadInputTokenCount' => 5],
        ]));

        $this->assertInstanceOf(TokenUsage::class, $tokenUsage);
        $this->assertSame(3, $tokenUsage->getPromptTokens());
        $this->assertSame(10, $tokenUsage->getCompletionTokens());
        $this->assertSame(5, $tokenUsage->getCachedTokens());
        $this->assertNull($tokenUsage->getCacheCreationTokens());
        $this->assertSame(5, $tokenUsage->getCacheReadTokens());
    }

    public function testItExtractsCacheCreationTokensOnly()
    {
        $tokenUsage = (new TokenUsageExtractor())->extract(new InMemoryRawResult([
            'usage' => ['inputTokens' => 3, 'outputTokens' => 10, 'cacheWriteInputTokenCount' => 7],
        ]));

        $this->assertInstanceOf(TokenUsage::class, $tokenUsage);
        $this->assertSame(3, $tokenUsage->getPromptTokens());
        $this->assertSame(10, $tokenUsage->getCompletionTokens());
        $this->assertSame(7, $tokenUsage->getCachedTokens());
        $this->assertSame(7, $tokenUsage->getCacheCreationTokens());
        $this->assertNull($tokenUsage->getCacheReadTokens());
    }
}
