<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Ollama\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Ollama\TokenUsageExtractor;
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
            'model' => 'foo',
            'response' => 'Hello World!',
            'done' => true,
            'prompt_eval_count' => 10,
            'eval_count' => 10,
        ]);

        $tokenUsage = $extractor->extract($result);

        $this->assertInstanceOf(TokenUsage::class, $tokenUsage);
        $this->assertSame(10, $tokenUsage->getPromptTokens());
        $this->assertSame(10, $tokenUsage->getCompletionTokens());
        $this->assertSame(20, $tokenUsage->getTotalTokens());
        $this->assertNull($tokenUsage->getCachedTokens());
        $this->assertSame('foo', $tokenUsage->getModel());
    }

    public function testItExtractsEmbeddingTokenUsage()
    {
        $extractor = new TokenUsageExtractor();
        $result = new InMemoryRawResult([
            'model' => 'qwen3-embedding:0.6b',
            'embeddings' => [[0.1, 0.2], [0.3, 0.4]],
            'prompt_eval_count' => 7,
        ]);

        $tokenUsage = $extractor->extract($result);

        $this->assertInstanceOf(TokenUsage::class, $tokenUsage);
        $this->assertSame(7, $tokenUsage->getPromptTokens());
        $this->assertNull($tokenUsage->getCompletionTokens());
        $this->assertSame('qwen3-embedding:0.6b', $tokenUsage->getModel());
    }

    public function testItExtractsCachedPromptTokens()
    {
        $extractor = new TokenUsageExtractor();
        $result = new InMemoryRawResult([
            'model' => 'foo',
            'response' => 'Hello World!',
            'done' => true,
            'prompt_eval_count' => 40,
            'prompt_eval_cached_count' => 32,
            'eval_count' => 10,
        ]);

        $tokenUsage = $extractor->extract($result);

        $this->assertInstanceOf(TokenUsage::class, $tokenUsage);
        $this->assertSame(40, $tokenUsage->getPromptTokens());
        $this->assertSame(32, $tokenUsage->getCachedTokens());
    }

    public function testItExtractsTokenUsageFromStreamResult()
    {
        $extractor = new TokenUsageExtractor();

        $tokenUsage = $extractor->extract(new InMemoryRawResult(), ['stream' => true]);

        $this->assertNull($tokenUsage);
    }
}
