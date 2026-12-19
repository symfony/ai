<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Bedrock\Tests\Meta;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Bedrock\Meta\TokenUsageExtractor;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

final class TokenUsageExtractorTest extends TestCase
{
    public function testItExtractsTokenUsage()
    {
        $tokenUsage = (new TokenUsageExtractor())->extract(new InMemoryRawResult([
            'generation' => 'Hello from Llama!',
            'prompt_token_count' => 10,
            'generation_token_count' => 5,
        ]));

        $this->assertInstanceOf(TokenUsage::class, $tokenUsage);
        $this->assertSame(10, $tokenUsage->getPromptTokens());
        $this->assertSame(5, $tokenUsage->getCompletionTokens());
        $this->assertNull($tokenUsage->getTotalTokens());
    }

    public function testItReturnsNullWithoutTokenCounts()
    {
        $tokenUsage = (new TokenUsageExtractor())->extract(new InMemoryRawResult([
            'generation' => 'Hello from Llama!',
        ]));

        $this->assertNull($tokenUsage);
    }

    public function testItExtractsPartialTokenUsage()
    {
        $tokenUsage = (new TokenUsageExtractor())->extract(new InMemoryRawResult([
            'prompt_token_count' => 10,
        ]));

        $this->assertInstanceOf(TokenUsage::class, $tokenUsage);
        $this->assertSame(10, $tokenUsage->getPromptTokens());
        $this->assertNull($tokenUsage->getCompletionTokens());
    }
}
