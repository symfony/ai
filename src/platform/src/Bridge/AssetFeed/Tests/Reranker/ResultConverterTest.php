<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\AssetFeed\Tests\Reranker;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\AssetFeed\Reranker;
use Symfony\AI\Platform\Bridge\AssetFeed\Reranker\ResultConverter;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author Nikolai Vysotskyi <36617970+nikolai-vysotskyi@users.noreply.github.com>
 */
final class ResultConverterTest extends TestCase
{
    public function testItSupportsTheRerankerModel()
    {
        $this->assertTrue((new ResultConverter())->supports(new Reranker('assetfeed/assetfeed-rerank-v1')));
    }

    public function testItConvertsTheResults()
    {
        $result = (new ResultConverter())->convert($this->createResult('{"results":[{"index":2,"relevance_score":0.91},{"index":0,"relevance_score":0.12}]}'));

        $entries = $result->getContent();
        $this->assertCount(2, $entries);
        $this->assertSame(2, $entries[0]->getIndex());
        $this->assertSame(0.91, $entries[0]->getScore());
        $this->assertSame(0, $entries[1]->getIndex());
        $this->assertSame(0.12, $entries[1]->getScore());
    }

    public function testItThrowsWhenTheResponseHasNoResults()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Response does not contain reranking results.');

        (new ResultConverter())->convert($this->createResult('{"invalid":true}'));
    }

    public function testItMapsAnInvalidKeyToAnAuthenticationException()
    {
        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid API key');

        (new ResultConverter())->convert($this->createResult('{"error":{"message":"Invalid API key"}}', 401));
    }

    public function testItReportsMissingCredits()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 402 returned');

        (new ResultConverter())->convert($this->createResult('{"message":"Not enough credits"}', 402));
    }

    private function createResult(string $body, int $status = 200): RawHttpResult
    {
        $response = (new MockHttpClient(new MockResponse($body, ['http_code' => $status])))->request('POST', 'https://api.assetfeed.com/api/v1/models/rerank');

        return new RawHttpResult($response);
    }
}
