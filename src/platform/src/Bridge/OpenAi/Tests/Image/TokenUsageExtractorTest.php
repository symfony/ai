<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\OpenAi\Tests\Image;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\OpenAi\Image\TokenUsageExtractor;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

final class TokenUsageExtractorTest extends TestCase
{
    public function testItReturnsNullWithoutUsageData()
    {
        $extractor = new TokenUsageExtractor();

        $this->assertNull($extractor->extract(new InMemoryRawResult(['data' => [['b64_json' => 'aW1hZ2U=']]])));
    }

    public function testItReturnsNullWhenUsageIsNull()
    {
        $extractor = new TokenUsageExtractor();

        $this->assertNull($extractor->extract(new InMemoryRawResult(['data' => [['b64_json' => 'aW1hZ2U=']], 'usage' => null])));
    }

    public function testItExtractsTokenUsage()
    {
        $extractor = new TokenUsageExtractor();
        $result = new InMemoryRawResult([
            'data' => [['b64_json' => 'aW1hZ2U=']],
            'usage' => [
                'input_tokens' => 13,
                'input_tokens_details' => ['image_tokens' => 0, 'text_tokens' => 13],
                'output_tokens' => 824,
                'output_tokens_details' => ['image_tokens' => 824, 'text_tokens' => 0],
                'total_tokens' => 837,
            ],
        ]);

        $tokenUsage = $extractor->extract($result);

        $this->assertInstanceOf(TokenUsage::class, $tokenUsage);
        $this->assertSame(13, $tokenUsage->getPromptTokens());
        $this->assertSame(824, $tokenUsage->getCompletionTokens());
        $this->assertSame(837, $tokenUsage->getTotalTokens());
    }
}
