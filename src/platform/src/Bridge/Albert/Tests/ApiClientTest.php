<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Albert\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Albert\ApiClient;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\TransportException;
use Symfony\AI\Platform\Model;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ApiClientTest extends TestCase
{
    #[DataProvider('provideBaseUrls')]
    public function testGetModelsRequestsVersionedModelsEndpoint(string $baseUrl)
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): JsonMockResponse {
            $this->assertSame('GET', $method);
            $this->assertSame('https://albert.example.com/v1/models', $url);

            return new JsonMockResponse([
                'data' => [
                    ['id' => 'albert-large'],
                    ['id' => 'albert-small'],
                ],
            ]);
        });

        $apiClient = new ApiClient($baseUrl, 'test-key', $httpClient);
        $models = $apiClient->getModels();

        $this->assertCount(2, $models);
        $this->assertContainsOnlyInstancesOf(Model::class, $models);
        $this->assertSame('albert-large', $models[0]->getName());
        $this->assertSame('albert-small', $models[1]->getName());
    }

    public static function provideBaseUrls(): \Iterator
    {
        yield 'base url without version' => ['https://albert.example.com'];
        yield 'base url with trailing slash' => ['https://albert.example.com/'];
    }

    /**
     * @param class-string<\Throwable> $expected
     */
    #[DataProvider('provideFailedResponses')]
    public function testExceptionOfTheHttpClientIsConverted(MockResponse $response, string $expected, string $message)
    {
        $apiClient = new ApiClient('https://albert.example.com', 'test-key', new MockHttpClient($response));

        $this->expectException($expected);
        $this->expectExceptionMessage($message);

        $apiClient->getModels();
    }

    /**
     * @return iterable<string, array{MockResponse, class-string<\Throwable>, string}>
     */
    public static function provideFailedResponses(): iterable
    {
        yield 'error status' => [new MockResponse('', ['http_code' => 401]), RuntimeException::class, 'Cannot retrieve models from the Albert API'];
        yield 'invalid JSON' => [new MockResponse('<html>'), RuntimeException::class, 'The Albert API returned a malformed response.'];
        yield 'lost connection' => [new MockResponse('', ['error' => 'Connection refused']), TransportException::class, 'Cannot connect to the Albert API'];
    }

    public function testInvalidUrlThrowsInvalidArgumentException()
    {
        $apiClient = new ApiClient('albert.example.com', 'test-key', new MockHttpClient([], null));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot send the request to the Albert API: "Invalid URL');

        $apiClient->getModels();
    }
}
