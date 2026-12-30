<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\ModelCatalog;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RetryableExceptionInterface;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Exception\TransportException;
use Symfony\AI\Platform\ModelCatalog\ApiExceptionConverter;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ApiExceptionConverterTest extends TestCase
{
    /**
     * @param class-string<\Throwable> $expected
     */
    #[DataProvider('provideFailures')]
    public function testConvertsTheExceptionOfTheHttpClient(HttpClientInterface $httpClient, string $expected, string $message, bool $retryable)
    {
        $exception = $this->requestModels($httpClient);
        $converted = (new ApiExceptionConverter())->convert($exception, 'Acme');

        $this->assertSame($expected, $converted::class);
        $this->assertStringContainsString($message, $converted->getMessage());
        $this->assertSame($retryable, $converted instanceof RetryableExceptionInterface);
        $this->assertSame($exception, $converted->getPrevious());
    }

    /**
     * @return iterable<string, array{HttpClientInterface, class-string<\Throwable>, string, bool}>
     */
    public static function provideFailures(): iterable
    {
        yield 'invalid URL' => [HttpClient::create(), InvalidArgumentException::class, 'Cannot send the request to the Acme API: "Invalid URL', false];
        yield 'lost connection' => [self::client(new MockResponse('', ['error' => 'Connection refused'])), TransportException::class, 'Cannot connect to the Acme API: "Connection refused".', true];
        yield 'malformed response' => [self::client(new MockResponse('<html>')), RuntimeException::class, 'The Acme API returned a malformed response.', false];
        yield 'unauthorized' => [self::client(new JsonMockResponse(['error' => 'Invalid key'], ['http_code' => 401])), RuntimeException::class, 'Cannot retrieve models from the Acme API: HTTP 401 returned for "https://example.com/models": Invalid key', false];
        yield 'wrong endpoint' => [self::client(new MockResponse('', ['http_code' => 404])), RuntimeException::class, 'HTTP 404 returned for "https://example.com/models".', false];
        yield 'rate limit' => [self::client(new MockResponse('', ['http_code' => 429])), RateLimitExceededException::class, 'HTTP 429 returned', true];
        yield 'server error' => [self::client(new MockResponse('', ['http_code' => 503])), ServerException::class, 'HTTP 503 returned', true];
    }

    public function testKeepsTheTimeToWaitOfARateLimit()
    {
        $exception = $this->requestModels(self::client(new MockResponse('', ['http_code' => 429, 'response_headers' => ['retry-after' => '30']])));
        $converted = (new ApiExceptionConverter())->convert($exception, 'Acme');

        $this->assertInstanceOf(RateLimitExceededException::class, $converted);
        $this->assertSame(30, $converted->getRetryAfter());
    }

    private static function client(MockResponse $response): MockHttpClient
    {
        return new MockHttpClient($response, 'https://example.com');
    }

    private function requestModels(HttpClientInterface $httpClient): HttpClientExceptionInterface
    {
        try {
            $httpClient->request('GET', 'models')->toArray();
        } catch (HttpClientExceptionInterface $exception) {
            return $exception;
        }

        $this->fail('The request should fail.');
    }
}
