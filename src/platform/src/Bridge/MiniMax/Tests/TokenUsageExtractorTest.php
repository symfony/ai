<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\MiniMax\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\MiniMax\TokenUsageExtractor;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

final class TokenUsageExtractorTest extends TestCase
{
    public function testItHandlesStreamResponsesWithoutProcessing()
    {
        $extractor = new TokenUsageExtractor();

        $this->assertNull($extractor->extract(new InMemoryRawResult(), ['stream' => true]));
    }

    public function testItDoesNothingWithoutUsageData()
    {
        $extractor = new TokenUsageExtractor();

        $this->assertNull($extractor->extract(new InMemoryRawResult(['some' => 'data'])));
    }

    public function testItExtractsTokenUsage()
    {
        $extractor = new TokenUsageExtractor();
        $result = new InMemoryRawResult([
            'model' => 'MiniMax-M3',
            'usage' => [
                'prompt_tokens' => 10,
                'completion_tokens' => 20,
                'total_tokens' => 30,
            ],
        ]);

        $tokenUsage = $extractor->extract($result);

        $this->assertInstanceOf(TokenUsage::class, $tokenUsage);
        $this->assertSame(10, $tokenUsage->getPromptTokens());
        $this->assertSame(20, $tokenUsage->getCompletionTokens());
        $this->assertSame(30, $tokenUsage->getTotalTokens());
        $this->assertSame('MiniMax-M3', $tokenUsage->getModel());
    }

    public function testItExtractsThinkingAndCachedTokens()
    {
        $tokenUsage = (new TokenUsageExtractor())->extractFromArray([
            'prompt_tokens' => 220,
            'prompt_tokens_details' => ['cached_tokens' => 128],
            'completion_tokens' => 146,
            'completion_tokens_details' => ['reasoning_tokens' => 137],
            'total_tokens' => 366,
        ]);

        $this->assertSame(146, $tokenUsage->getCompletionTokens());
        $this->assertSame(137, $tokenUsage->getThinkingTokens());
        $this->assertSame(128, $tokenUsage->getCachedTokens());
    }

    public function testItHandlesMissingUsageFields()
    {
        $extractor = new TokenUsageExtractor();
        $result = new InMemoryRawResult([
            'usage' => [
                'prompt_tokens' => 10,
            ],
        ]);

        $tokenUsage = $extractor->extract($result);

        $this->assertInstanceOf(TokenUsage::class, $tokenUsage);
        $this->assertSame(10, $tokenUsage->getPromptTokens());
        $this->assertNull($tokenUsage->getCompletionTokens());
        $this->assertNull($tokenUsage->getThinkingTokens());
        $this->assertNull($tokenUsage->getCachedTokens());
        $this->assertNull($tokenUsage->getTotalTokens());
        $this->assertNull($tokenUsage->getModel());
    }

    public function testItExtractsTokenUsageFromUsageArray()
    {
        $extractor = new TokenUsageExtractor();

        $tokenUsage = $extractor->extractFromArray([
            'prompt_tokens' => 10,
            'completion_tokens' => 20,
            'total_tokens' => 30,
        ]);

        $this->assertSame(10, $tokenUsage->getPromptTokens());
        $this->assertSame(20, $tokenUsage->getCompletionTokens());
        $this->assertSame(30, $tokenUsage->getTotalTokens());
    }
}
