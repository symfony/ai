<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Bedrock\Tests;

use AsyncAws\Core\Credentials\Credentials;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Bedrock\BedrockClient;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Exception\TransportException;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException as HttpClientInvalidArgumentException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class BedrockClientTest extends TestCase
{
    public function testItListsTheFoundationModels()
    {
        $httpClient = new MockHttpClient(new MockResponse('{"modelSummaries": [{"modelId": "amazon.nova-lite-v1:0"}]}'));

        $this->assertSame([['modelId' => 'amazon.nova-lite-v1:0']], $this->createClient($httpClient)->listFoundationModels());
    }

    /**
     * @param \Closure(): MockResponse $response
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('provideFailures')]
    public function testItOnlyThrowsExceptionsOfThePlatform(\Closure $response, string $exception)
    {
        $httpClient = new MockHttpClient($response, 'https://example.com');

        $this->expectException($exception);

        $this->createClient($httpClient)->listFoundationModels();
    }

    /**
     * @return iterable<string, array{\Closure(): MockResponse, class-string<\Throwable>}>
     */
    public static function provideFailures(): iterable
    {
        yield 'invalid request' => [static fn () => throw new HttpClientInvalidArgumentException('Invalid URL.'), InvalidArgumentException::class];
        yield 'connection failed' => [static fn () => new MockResponse('', ['error' => 'Connection refused']), TransportException::class];
        yield 'invalid credentials' => [static fn () => new MockResponse('{}', ['http_code' => 403]), RuntimeException::class];
        yield 'not authorized' => [static fn () => new MockResponse('{}', ['http_code' => 401]), AuthenticationException::class];
        yield 'rate limit' => [static fn () => new MockResponse('{}', ['http_code' => 429]), RateLimitExceededException::class];
        yield 'server error' => [static fn () => new MockResponse('{}', ['http_code' => 503]), ServerException::class];
        yield 'invalid JSON' => [static fn () => new MockResponse('{', ['response_headers' => ['content-type: application/json']]), RuntimeException::class];
    }

    private function createClient(MockHttpClient $httpClient): BedrockClient
    {
        return new BedrockClient(['region' => 'us-east-1'], new Credentials('key', 'secret'), $httpClient);
    }
}
