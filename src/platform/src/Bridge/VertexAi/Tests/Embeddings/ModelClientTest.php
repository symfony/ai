<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\VertexAi\Tests\Embeddings;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\VertexAi\Embeddings\Model;
use Symfony\AI\Platform\Bridge\VertexAi\Embeddings\ModelClient;
use Symfony\AI\Platform\Bridge\VertexAi\Embeddings\TaskType;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class ModelClientTest extends TestCase
{
    public function testItGeneratesTheEmbeddingSuccessfully()
    {
        $expectedResponse = [
            'predictions' => [
                ['embeddings' => ['values' => [0.3, 0.4, 0.4]]],
            ],
        ];
        $httpClient = new MockHttpClient(new JsonMockResponse($expectedResponse));

        $client = new ModelClient($httpClient, 'global', 'test');

        $model = new Model('gemini-embedding-001', [], ['outputDimensionality' => 1536, 'task_type' => TaskType::CLASSIFICATION]);

        $result = $client->request($model, 'test payload');

        $this->assertSame($expectedResponse, $result->getData());
        $this->assertSame(
            'https://aiplatform.googleapis.com/v1/projects/test/locations/global/publishers/google/models/gemini-embedding-001:predict',
            $result->getObject()->getInfo()['url'],
        );
    }

    public function testItUsesTheRegionalEndpointForARegionalLocation()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) {
            $this->assertSame(
                'https://europe-west1-aiplatform.googleapis.com/v1/projects/test/locations/europe-west1/publishers/google/models/gemini-embedding-001:predict',
                $url,
            );

            return new JsonMockResponse(['predictions' => []]);
        });

        $client = new ModelClient($httpClient, 'europe-west1', 'test');
        $client->request(new Model('gemini-embedding-001'), 'test payload');
    }

    public function testItUsesTheResidencyEndpointForAJurisdictionalLocation()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) {
            $this->assertSame(
                'https://aiplatform.us.rep.googleapis.com/v1/projects/test/locations/us/publishers/google/models/gemini-embedding-001:predict',
                $url,
            );

            return new JsonMockResponse(['predictions' => []]);
        });

        $client = new ModelClient($httpClient, 'us', 'test');
        $client->request(new Model('gemini-embedding-001'), 'test payload');
    }

    public function testItUsesTheGlobalHostWhenNoLocationIsProvided()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) {
            $this->assertStringStartsWith(
                'https://aiplatform.googleapis.com/v1/publishers/google/models/gemini-embedding-001:predict',
                $url,
            );

            return new JsonMockResponse(['predictions' => []]);
        });

        $client = new ModelClient($httpClient, null, null, 'test-key');
        $client->request(new Model('gemini-embedding-001'), 'test payload');
    }

    public function testItSendsTheApiKeyAsHeaderInsteadOfInTheUrl()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) {
            $this->assertStringNotContainsString('test-key', $url);
            $this->assertContains('x-goog-api-key: test-key', $options['headers']);

            return new JsonMockResponse(['predictions' => []]);
        });

        $client = new ModelClient($httpClient, 'eu', 'test', 'test-key');
        $client->request(new Model('gemini-embedding-001'), 'test payload');
    }

    public function testItUsesTheGlobalEndpointWhenTheProjectIdIsMissing()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) {
            $this->assertSame(
                'https://aiplatform.googleapis.com/v1/publishers/google/models/gemini-embedding-001:predict',
                $url,
            );

            return new JsonMockResponse(['predictions' => []]);
        });

        $client = new ModelClient($httpClient, 'europe-west1');
        $client->request(new Model('gemini-embedding-001'), 'test payload');
    }

    public function testHttpOptionsAreSentWithTheRequest()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) {
            $this->assertSame(30.0, $options['max_duration']);
            $this->assertSame('{"instances":[{"content":"test payload","title":null,"task_type":"RETRIEVAL_QUERY"}]}', $options['body']);

            return new JsonMockResponse(['predictions' => []]);
        });

        $client = new ModelClient($httpClient, 'global', 'test');
        $client->request(new Model('gemini-embedding-001'), 'test payload', ['http_options' => ['max_duration' => 30, 'body' => 'overridden']]);
    }

    public function testMalformedUtf8InTheTextDoesNotAbortTheRequest()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('Content-Type: application/json', $options['normalized_headers']['content-type'][0]);
            $this->assertStringContainsString('broken \ufffd text', $options['body']);

            return new JsonMockResponse(['predictions' => []]);
        });

        (new ModelClient($httpClient, 'global', 'test'))->request(new Model('gemini-embedding-001'), "broken \xB1 text");

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItThrowsOnAnInvalidLocation()
    {
        $client = new ModelClient(new MockHttpClient(), 'evil.com/europe-west1', 'test');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid location "evil.com/europe-west1". Valid options are "global", "eu", "us", or a region like "europe-west1".');

        $client->request(new Model('gemini-embedding-001'), 'test payload');
    }
}
