<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\AssetFeed\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\AssetFeed\AssetFeed;
use Symfony\AI\Platform\Bridge\AssetFeed\ResultConverter;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author Nikolai Vysotskyi <36617970+nikolai-vysotskyi@users.noreply.github.com>
 */
final class ResultConverterTest extends TestCase
{
    public function testItSupportsTheEmbeddingModel()
    {
        $this->assertTrue((new ResultConverter())->supports(new AssetFeed('assetfeed/assetfeed-embed-v1')));
    }

    public function testItConvertsVectorsInInputOrder()
    {
        $result = (new ResultConverter())->convert($this->createResult('{"data":[{"index":1,"embedding":[0.3,0.4]},{"index":0,"embedding":[0.1,0.2]}]}'));

        $this->assertInstanceOf(VectorResult::class, $result);
        $vectors = $result->getContent();
        $this->assertCount(2, $vectors);
        $this->assertSame([0.1, 0.2], $vectors[0]->getData());
        $this->assertSame([0.3, 0.4], $vectors[1]->getData());
    }

    public function testItThrowsWhenTheResponseHasNoData()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Response does not contain embedding data.');

        (new ResultConverter())->convert($this->createResult('{"invalid":true}'));
    }

    public function testItMapsAnInvalidKeyToAnAuthenticationException()
    {
        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid API key');

        (new ResultConverter())->convert($this->createResult('{"error":{"message":"Invalid API key"}}', 401));
    }

    public function testItMapsRateLimitingToARateLimitException()
    {
        $this->expectException(RateLimitExceededException::class);

        (new ResultConverter())->convert($this->createResult('{"message":"Too many requests"}', 429));
    }

    public function testItReportsMissingCredits()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 402 returned');
        $this->expectExceptionMessage('Not enough credits');

        (new ResultConverter())->convert($this->createResult('{"message":"Not enough credits"}', 402));
    }

    private function createResult(string $body, int $status = 200): RawHttpResult
    {
        $response = (new MockHttpClient(new MockResponse($body, ['http_code' => $status])))->request('POST', 'https://api.assetfeed.com/api/v1/models/embeddings');

        return new RawHttpResult($response);
    }
}
