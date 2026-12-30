<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\HuggingFace\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\HuggingFace\ApiClient;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\TransportException;
use Symfony\AI\Platform\Model;
use Symfony\Component\HttpClient\Exception\TransportException as HttpClientTransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class ApiClientTest extends TestCase
{
    #[TestDox('Returns array of Model objects when API responds with model data')]
    public function testModelsWithProviderAndTask()
    {
        $responseData = [
            ['id' => 'model-1'],
            ['id' => 'model-2'],
            ['id' => 'model-3'],
        ];

        $httpClient = new MockHttpClient(new JsonMockResponse($responseData));
        $apiClient = new ApiClient($httpClient);

        $models = $apiClient->getModels('test-provider', 'text-generation');

        $this->assertCount(3, $models);
        $this->assertInstanceOf(Model::class, $models[0]);
        $this->assertSame('model-1', $models[0]->getName());
        $this->assertSame('model-2', $models[1]->getName());
        $this->assertSame('model-3', $models[2]->getName());
    }

    #[TestDox('Handles null provider and task parameters correctly')]
    public function testModelsWithNullProviderAndTask()
    {
        $responseData = [
            ['id' => 'model-1'],
            ['id' => 'model-2'],
        ];

        $httpClient = new MockHttpClient(new JsonMockResponse($responseData));
        $apiClient = new ApiClient($httpClient);

        $models = $apiClient->getModels();

        $this->assertCount(2, $models);
        $this->assertInstanceOf(Model::class, $models[0]);
        $this->assertSame('model-1', $models[0]->getName());
        $this->assertSame('model-2', $models[1]->getName());
    }

    #[TestDox('Returns empty array when API responds with no models')]
    public function testModelsWithEmptyResponse()
    {
        $responseData = [];

        $httpClient = new MockHttpClient(new JsonMockResponse($responseData));
        $apiClient = new ApiClient($httpClient);

        $models = $apiClient->getModels('test-provider', 'text-generation');

        $this->assertCount(0, $models);
    }

    #[TestDox('Sends correct HTTP request with provider and task parameters')]
    public function testModelsRequestParameters()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('GET', $method);
            $this->assertStringStartsWith('https://huggingface.co/api/models', $url);
            $this->assertArrayHasKey('query', $options);
            $this->assertSame('test-provider', $options['query']['inference_provider']);
            $this->assertSame('text-generation', $options['query']['pipeline_tag']);

            return new JsonMockResponse([]);
        });

        $apiClient = new ApiClient($httpClient);
        $apiClient->getModels('test-provider', 'text-generation');
    }

    #[TestDox('Sends correct HTTP request with null provider and task parameters')]
    public function testModelsRequestParametersWithNullValues()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('GET', $method);
            $this->assertStringStartsWith('https://huggingface.co/api/models', $url);
            $this->assertArrayHasKey('query', $options);
            $this->assertNull($options['query']['inference_provider']);
            $this->assertNull($options['query']['pipeline_tag']);

            return new JsonMockResponse([]);
        });

        $apiClient = new ApiClient($httpClient);
        $apiClient->getModels();
    }

    public function testListModelsFollowsPaginationUpToTheLimit()
    {
        $requests = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$requests): JsonMockResponse {
            $requests[] = $url;

            if (1 === \count($requests)) {
                return new JsonMockResponse([['id' => 'model-1'], ['id' => 'model-2']], [
                    'response_headers' => ['Link' => '<https://huggingface.co/api/models?cursor=abc>; rel="next"'],
                ]);
            }

            return new JsonMockResponse([['id' => 'model-3'], ['id' => 'model-4']], [
                'response_headers' => ['Link' => '<https://huggingface.co/api/models?cursor=def>; rel="next"'],
            ]);
        });

        $models = iterator_to_array((new ApiClient($httpClient))->listModels(['pipeline_tag' => 'text-ranking'], 3), false);

        $this->assertSame(['model-1', 'model-2', 'model-3'], array_column($models, 'id'));
        $this->assertCount(2, $requests);
        $this->assertStringContainsString('inference_provider=all', $requests[0]);
        $this->assertStringContainsString('pipeline_tag=text-ranking', $requests[0]);
        $this->assertStringContainsString('expand[0]=pipeline_tag&expand[1]=inferenceProviderMapping', $requests[0]);
        $this->assertSame('https://huggingface.co/api/models?cursor=abc', $requests[1]);
    }

    public function testListModelsStopsOnTheLastPage()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([['id' => 'model-1']], ['response_headers' => ['Link' => '<https://huggingface.co/api/models?cursor=abc>; rel="next"']]),
            new JsonMockResponse([['id' => 'model-2']]),
        ]);

        $models = iterator_to_array((new ApiClient($httpClient))->listModels(), false);

        $this->assertSame(['model-1', 'model-2'], array_column($models, 'id'));
    }

    public function testFindModelReturnsTheExactMatchOfTheSearch()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            ['id' => 'Qwen/Qwen3-32B-AWQ'],
            ['id' => 'Qwen/Qwen3-32B', 'pipeline_tag' => 'text-generation'],
        ]));

        $this->assertSame(['id' => 'Qwen/Qwen3-32B', 'pipeline_tag' => 'text-generation'], (new ApiClient($httpClient))->findModel('Qwen/Qwen3-32B'));
    }

    public function testFindModelReturnsNullWithoutExactMatch()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([['id' => 'Qwen/Qwen3-32B-AWQ']]));

        $this->assertNull((new ApiClient($httpClient))->findModel('Qwen/Qwen3-32B'));
    }

    public function testFindModelSearchesTheFirstPageOnly()
    {
        $requests = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$requests): JsonMockResponse {
            $requests[] = $url;

            return new JsonMockResponse(array_fill(0, 1000, ['id' => 'Qwen/Qwen3-32B-AWQ']), [
                'response_headers' => ['Link' => '<https://huggingface.co/api/models?cursor=abc>; rel="next"'],
            ]);
        });

        $this->assertNull((new ApiClient($httpClient))->findModel('Qwen'));
        $this->assertCount(1, $requests);
        $this->assertStringContainsString('limit=1000', $requests[0]);
    }

    public function testListChatModelsIndexesTheRouterModelsById()
    {
        $requests = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$requests): JsonMockResponse {
            $requests[] = $url;

            return new JsonMockResponse(['data' => [
                ['id' => 'openai/gpt-oss-120b', 'providers' => [['provider' => 'cerebras', 'status' => 'live', 'supports_tools' => true]]],
                ['id' => 'Qwen/Qwen3-32B', 'providers' => []],
            ]]);
        });

        $chatModels = (new ApiClient($httpClient))->listChatModels();

        $this->assertSame(['openai/gpt-oss-120b', 'Qwen/Qwen3-32B'], array_keys($chatModels));
        $this->assertSame([['provider' => 'cerebras', 'status' => 'live', 'supports_tools' => true]], $chatModels['openai/gpt-oss-120b']['providers']);
        $this->assertSame(['https://router.huggingface.co/v1/models'], $requests);
    }

    public function testGetChatModelReturnsTheRouterModel()
    {
        $requests = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$requests): JsonMockResponse {
            $requests[] = $url;

            return new JsonMockResponse(['data' => ['id' => 'openai/gpt-oss-120b', 'providers' => []]]);
        });

        $this->assertSame(['id' => 'openai/gpt-oss-120b', 'providers' => []], (new ApiClient($httpClient))->getChatModel('openai/gpt-oss-120b'));
        $this->assertSame(['https://router.huggingface.co/v1/models/openai/gpt-oss-120b'], $requests);
    }

    public function testGetChatModelReturnsNullForModelTheRouterDoesNotServe()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(['error' => 'Chat completion model not found'], ['http_code' => 404]));

        $this->assertNull((new ApiClient($httpClient))->getChatModel('BAAI/bge-small-en-v1.5'));
    }

    public function testGetChatModelThrowsOnError()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(['error' => 'Rate limit reached'], ['http_code' => 429]));

        $this->expectException(RateLimitExceededException::class);
        $this->expectExceptionMessage('Cannot retrieve models from the Hugging Face API: HTTP 429 returned for "https://router.huggingface.co/v1/models/openai/gpt-oss-120b": Rate limit reached');

        (new ApiClient($httpClient))->getChatModel('openai/gpt-oss-120b');
    }

    public function testSendsTheAccessToken()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertContains('Authorization: Bearer hf_test', $options['headers']);

            return new JsonMockResponse([]);
        });

        (new ApiClient($httpClient, 'hf_test'))->getModels();
    }

    #[DataProvider('requestProvider')]
    public function testThrowsTransportExceptionWhenTheConnectionIsLost(\Closure $request)
    {
        $body = static function (): \Generator {
            yield '[';
            throw new HttpClientTransportException('Connection reset by peer');
        };

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Cannot connect to the Hugging Face API: "Connection reset by peer".');

        $request(new ApiClient(new MockHttpClient(new MockResponse($body()))));
    }

    /**
     * @return iterable<string, array{\Closure(ApiClient): mixed}>
     */
    public static function requestProvider(): iterable
    {
        yield 'getModel' => [static fn (ApiClient $client) => $client->getModel('acme/model')];
        yield 'getModels' => [static fn (ApiClient $client) => $client->getModels()];
        yield 'findModel' => [static fn (ApiClient $client) => $client->findModel('acme/model')];
        yield 'listChatModels' => [static fn (ApiClient $client) => $client->listChatModels()];
        yield 'getChatModel' => [static fn (ApiClient $client) => $client->getChatModel('acme/model')];
    }

    public function testMalformedResponseThrowsRuntimeException()
    {
        $apiClient = new ApiClient(new MockHttpClient(new MockResponse('<html>'), 'https://example.com'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The Hugging Face API returned a malformed response.');

        $apiClient->getModels();
    }
}
