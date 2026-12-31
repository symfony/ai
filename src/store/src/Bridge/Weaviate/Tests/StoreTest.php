<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Weaviate\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Bridge\Weaviate\Store;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\RuntimeException;
use Symfony\AI\Store\Query\HybridQuery;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\TextQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class StoreTest extends TestCase
{
    public function testStoreCannotSetupWithExtraOptions()
    {
        $store = new Store(new MockHttpClient(), 'test');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');
        $this->expectExceptionCode(0);
        $store->setup([
            'foo' => 'bar',
        ]);
    }

    public function testRemoveRejectsOptions()
    {
        $store = new Store(new MockHttpClient(), 'test');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->remove('id', ['foo' => 'bar']);
    }

    public function testClearRejectsOptions()
    {
        $store = new Store(new MockHttpClient(), 'test');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->clear(['foo' => 'bar']);
    }

    public function testStoreCannotSetupOnInvalidResponse()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'error' => [
                    'message' => 'foo',
                ],
            ], [
                'http_code' => 422,
            ]),
        ], 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 422 returned for "http://127.0.0.1:8080/v1/schema"');
        $this->expectExceptionCode(422);
        $store->setup();
    }

    public function testStoreCanSetup()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'classes' => [],
            ], [
                'http_code' => 200,
            ]),
            new JsonMockResponse([
                'class' => 'test',
            ], [
                'http_code' => 200,
            ]),
        ], 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $store->setup();

        $this->assertSame(2, $httpClient->getRequestsCount());
    }

    public function testStoreSetupSkipsWhenCollectionExists()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'classes' => [
                    ['class' => 'test'],
                ],
            ], [
                'http_code' => 200,
            ]),
        ], 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $store->setup();

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testStoreSetupSkipsWhenCollectionExistsCaseInsensitive()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'classes' => [
                    ['class' => 'Test'],
                ],
            ], [
                'http_code' => 200,
            ]),
        ], 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $store->setup();

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testStoreCannotDropOnInvalidResponse()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'error' => [
                    'message' => 'foo',
                ],
            ], [
                'http_code' => 422,
            ]),
        ], 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 422 returned for "http://127.0.0.1:8080/v1/schema/test"');
        $this->expectExceptionCode(422);
        $store->drop();
    }

    public function testStoreCanDrop()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([], [
                'http_code' => 200,
            ]),
        ], 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $store->drop();

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testStoreCannotAddOnInvalidResponse()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'error' => [
                    'message' => 'foo',
                ],
            ], [
                'http_code' => 422,
            ]),
        ], 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 422 returned for "http://127.0.0.1:8080/v1/batch/objects"');
        $this->expectExceptionCode(422);
        $store->add([new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2, 0.3]))]);
    }

    public function testStoreCanAdd()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'objects' => [
                    [
                        'class' => 'test',
                        'id' => Uuid::v4()->toRfc4122(),
                        'vector' => [0.1, 0.2, 0.3],
                    ],
                ],
            ], [
                'http_code' => 200,
            ]),
        ], 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $store->add([new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2, 0.3]))]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testStoreCannotAddWhenAnObjectFailed()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            [
                'class' => 'test',
                'id' => 'a2a1b0a6-7f04-4d4b-9f0c-4b8d1c7e8f10',
                'result' => ['status' => 'SUCCESS'],
            ],
            [
                'class' => 'test',
                'id' => 'f15f7662-5a00-42d9-852f-8f2070183967',
                'result' => [
                    'errors' => ['error' => [['message' => 'Validate vector index for f15f7662-5a00-42d9-852f-8f2070183967: new node has a vector with length 4. Existing nodes have vectors with length 3: vector dimensions do not match the index dimensions']]],
                    'status' => 'FAILED',
                ],
            ],
        ], ['http_code' => 200]), 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to add 1 of 2 object(s) to the "test" collection, first error for object "f15f7662-5a00-42d9-852f-8f2070183967": Validate vector index for f15f7662-5a00-42d9-852f-8f2070183967: new node has a vector with length 4. Existing nodes have vectors with length 3: vector dimensions do not match the index dimensions.');

        $store->add([
            new VectorDocument(Uuid::fromString('a2a1b0a6-7f04-4d4b-9f0c-4b8d1c7e8f10'), new Vector([0.1, 0.2, 0.3])),
            new VectorDocument(Uuid::fromString('f15f7662-5a00-42d9-852f-8f2070183967'), new Vector([0.1, 0.2, 0.3, 0.4])),
        ]);
    }

    public function testStoreCannotQueryOnInvalidResponse()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'error' => [
                    'message' => 'foo',
                ],
            ], [
                'http_code' => 422,
            ]),
        ], 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 422 returned for "http://127.0.0.1:8080/v1/graphql"');
        $this->expectExceptionCode(422);
        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));
    }

    public function testStoreCanQuery()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    'Get' => [
                        'Test' => [
                            [
                                'uuid' => Uuid::v4()->toRfc4122(),
                                'vector' => [0.1, 0.2, 0.3],
                                '_metadata' => json_encode(['foo' => 'bar']),
                            ],
                            [
                                'uuid' => Uuid::v4()->toRfc4122(),
                                'vector' => [0.1, 0.2, 0.3],
                                '_metadata' => json_encode(['foo' => 'bar']),
                            ],
                        ],
                    ],
                ],
            ], [
                'http_code' => 200,
            ]),
        ], 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertCount(2, $results);
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testStoreCanClear()
    {
        $requestedMethod = null;
        $requestedUrl = null;
        $requestedBody = null;
        $httpClient = new MockHttpClient([
            static function (string $method, string $url, array $options) use (&$requestedMethod, &$requestedUrl, &$requestedBody): JsonMockResponse {
                $requestedMethod = $method;
                $requestedUrl = $url;
                $requestedBody = $options['body'];

                return new JsonMockResponse([
                    'results' => ['matches' => 2, 'successful' => 2, 'failed' => 0],
                ], ['http_code' => 200]);
            },
            new JsonMockResponse([
                'results' => ['matches' => 0, 'successful' => 0, 'failed' => 0],
            ], ['http_code' => 200]),
        ], 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $store->clear();

        $this->assertSame('DELETE', $requestedMethod);
        $this->assertSame('http://127.0.0.1:8080/v1/batch/objects', $requestedUrl);
        $this->assertSame([
            'match' => [
                'class' => 'test',
                'where' => [
                    'path' => ['id'],
                    'operator' => 'Like',
                    'valueText' => '*',
                ],
            ],
        ], json_decode((string) $requestedBody, true));
        $this->assertSame(2, $httpClient->getRequestsCount());
    }

    public function testStoreClearsBeyondTheBatchDeleteLimit()
    {
        // Weaviate only deletes up to QUERY_MAXIMUM_RESULTS objects per call, so clear() has to repeat
        // the batch delete until nothing matches anymore - otherwise documents would silently remain.
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'results' => ['matches' => 11000, 'successful' => 10000, 'failed' => 0],
            ], ['http_code' => 200]),
            new JsonMockResponse([
                'results' => ['matches' => 1000, 'successful' => 1000, 'failed' => 0],
            ], ['http_code' => 200]),
            new JsonMockResponse([
                'results' => ['matches' => 0, 'successful' => 0, 'failed' => 0],
            ], ['http_code' => 200]),
        ], 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $store->clear();

        $this->assertSame(3, $httpClient->getRequestsCount());
    }

    public function testStoreCannotClearWithFailedDeletes()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'results' => ['matches' => 2, 'successful' => 1, 'failed' => 1],
        ], ['http_code' => 200]), 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to delete 1 object(s) while clearing the "test" collection.');

        $store->clear();
    }

    public function testStoreCanFind()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('GET', $method);
            $this->assertSame('http://127.0.0.1:8080/v1/objects/test/123e4567-e89b-12d3-a456-426614174000', $url);
            $this->assertArrayNotHasKey('body', $options);

            return new JsonMockResponse([
                'class' => 'test',
                'id' => '123e4567-e89b-12d3-a456-426614174000',
                'properties' => [
                    'uuid' => '123e4567-e89b-12d3-a456-426614174000',
                    'vector' => [0.1, 0.2, 0.3],
                    '_metadata' => json_encode(['foo' => 'bar']),
                ],
            ], [
                'http_code' => 200,
            ]);
        }, 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $document = $store->find('123e4567-e89b-12d3-a456-426614174000');

        $this->assertNotNull($document);
        $this->assertSame('123e4567-e89b-12d3-a456-426614174000', $document->getId());
        $this->assertSame([0.1, 0.2, 0.3], $document->getVector()->getData());
        $this->assertSame(['foo' => 'bar'], $document->getMetadata()->getArrayCopy());
        $this->assertNull($document->getScore());
    }

    public function testStoreReturnsNullWhenFindingAnUnknownDocument()
    {
        $schemaResponse = new JsonMockResponse(['class' => 'test']);
        $httpClient = new MockHttpClient([
            new MockResponse('', ['http_code' => 404]),
            $schemaResponse,
        ], 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $this->assertNull($store->find('123e4567-e89b-12d3-a456-426614174000'));
        $this->assertSame('http://127.0.0.1:8080/v1/schema/test', $schemaResponse->getRequestUrl());
    }

    public function testStoreCannotFindInAnUndefinedCollection()
    {
        $httpClient = new MockHttpClient([
            new MockResponse('', ['http_code' => 404]),
            new MockResponse('', ['http_code' => 404]),
        ], 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 404 returned for "http://127.0.0.1:8080/v1/schema/test"');

        $store->find('123e4567-e89b-12d3-a456-426614174000');
    }

    public function testStoreReturnsNullWhenFindingAnIdThatIsNotAUuid()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'code' => 601,
                'message' => 'id in path must be of type uuid: "foo"',
            ], [
                'http_code' => 422,
            ]),
        ], 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $this->assertNull($store->find('foo'));
    }

    public function testStoreCannotFindOnInvalidResponse()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'error' => [['message' => 'has multi-tenancy enabled, but request was without tenant']],
            ], [
                'http_code' => 422,
            ]),
        ], 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 422 returned for "http://127.0.0.1:8080/v1/objects/test/123e4567-e89b-12d3-a456-426614174000"');
        $this->expectExceptionCode(422);
        $store->find('123e4567-e89b-12d3-a456-426614174000');
    }

    public function testStoreCanQuerySimilarDocuments()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'class' => 'test',
                'id' => '123e4567-e89b-12d3-a456-426614174000',
                'properties' => [
                    'uuid' => '123e4567-e89b-12d3-a456-426614174000',
                    'vector' => [0.1, 0.2, 0.3],
                    '_metadata' => json_encode([]),
                ],
            ], [
                'http_code' => 200,
            ]),
            function (string $method, string $url, array $options): JsonMockResponse {
                $this->assertSame('http://127.0.0.1:8080/v1/graphql', $url);
                $this->assertStringContainsString('vector: [0.1, 0.2, 0.3]', $options['body']);
                $this->assertStringContainsString('limit: 2', $options['body']);

                return new JsonMockResponse([
                    'data' => [
                        'Get' => [
                            'Test' => [
                                [
                                    'uuid' => '123e4567-e89b-12d3-a456-426614174000',
                                    'vector' => [0.1, 0.2, 0.3],
                                    '_metadata' => json_encode([]),
                                ],
                                [
                                    'uuid' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479',
                                    'vector' => [0.2, 0.1, 0.3],
                                    '_metadata' => json_encode([]),
                                ],
                            ],
                        ],
                    ],
                ], [
                    'http_code' => 200,
                ]);
            },
        ], 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $documents = iterator_to_array($store->query(new SimilarQuery('123e4567-e89b-12d3-a456-426614174000'), ['limit' => 1]), false);

        $this->assertSame(2, $httpClient->getRequestsCount());
        $this->assertCount(1, $documents);
        $this->assertSame('f47ac10b-58cc-4372-a567-0e02b2c3d479', $documents[0]->getId());
    }

    public function testStoreSupportsVectorQuery()
    {
        $store = new Store(new MockHttpClient(), 'http://localhost:8080');
        $this->assertTrue($store->supports(VectorQuery::class));
        $this->assertTrue($store->supports(SimilarQuery::class));
    }

    public function testStoreDoesNotSupportTextQuery()
    {
        $store = new Store(new MockHttpClient(), 'http://localhost:8080');
        $this->assertFalse($store->supports(TextQuery::class));
    }

    public function testStoreDoesNotSupportHybridQuery()
    {
        $store = new Store(new MockHttpClient(), 'http://localhost:8080');
        $this->assertFalse($store->supports(HybridQuery::class));
    }

    public function testCountReturnsDocumentCount()
    {
        $response = new JsonMockResponse(['data' => ['Aggregate' => ['Test' => [['meta' => ['count' => 42]]]]]]);
        $httpClient = new MockHttpClient($response, 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $this->assertSame(42, $store->count());
        $this->assertSame(1, $httpClient->getRequestsCount());
        $this->assertStringContainsString('Test {', json_decode($response->getRequestOptions()['body'], true)['query']);
    }

    public function testStoreSendsIntegrationHeader()
    {
        $headers = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$headers) {
            $headers = $options['normalized_headers']['x-weaviate-client-integration'] ?? [];

            return new JsonMockResponse(['classes' => []]);
        }, 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');
        $store->drop();

        $this->assertCount(1, $headers);
        $this->assertMatchesRegularExpression('#^X-Weaviate-Client-Integration: symfony-ai/\S+$#', $headers[0]);
    }

    public function testQueryPassesTheLimit()
    {
        $response = new JsonMockResponse(['data' => ['Get' => ['Test' => []]]]);
        $store = new Store(new MockHttpClient($response), 'test');

        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), ['limit' => 20]));

        $this->assertStringContainsString('Test (', json_decode($response->getRequestOptions()['body'], true)['query']);
        $this->assertStringContainsString('limit: 20', json_decode($response->getRequestOptions()['body'], true)['query']);
    }

    public function testStoreCannotQueryWithAnotherVectorDimension()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'data' => ['Get' => ['Test' => null]],
            'errors' => [['message' => 'vector lengths don\'t match: 3 vs 2', 'path' => ['Get', 'Test']]],
        ]), 'http://127.0.0.1:8080');
        $store = new Store($httpClient, 'Test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The query on the "Test" collection failed: "vector lengths don\'t match: 3 vs 2".');

        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2]))));
    }

    public function testQueryOfAnEmptyCollectionFindsNothing()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'errors' => [
                    ['message' => 'Cannot query field "uuid" on type "Test".', 'path' => null],
                    ['message' => 'Cannot query field "vector" on type "Test".', 'path' => null],
                    ['message' => 'Cannot query field "_metadata" on type "Test".', 'path' => null],
                ],
            ]),
            new JsonMockResponse(['data' => ['Aggregate' => ['Test' => [['meta' => ['count' => 0]]]]]]),
        ], 'http://127.0.0.1:8080');
        $store = new Store($httpClient, 'Test');

        $this->assertSame([], iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])))));
    }

    public function testStoreCannotQueryACollectionWithForeignObjects()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'errors' => [
                    ['message' => 'Cannot query field "uuid" on type "Test".', 'path' => null],
                    ['message' => 'Cannot query field "vector" on type "Test".', 'path' => null],
                    ['message' => 'Cannot query field "_metadata" on type "Test".', 'path' => null],
                ],
            ]),
            new JsonMockResponse(['data' => ['Aggregate' => ['Test' => [['meta' => ['count' => 1]]]]]]),
        ], 'http://127.0.0.1:8080');
        $store = new Store($httpClient, 'Test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot query field "uuid" on type "Test".');

        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));
    }

    public function testStoreCannotQueryAnUndefinedCollection()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'errors' => [['message' => 'Cannot query field "Test" on type "GetObjectsObj".', 'path' => null]],
        ]), 'http://127.0.0.1:8080');
        $store = new Store($httpClient, 'Test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot query field "Test" on type "GetObjectsObj".');

        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));
    }

    public function testStoreCannotCountAnUndefinedCollection()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'errors' => [['message' => 'Cannot query field "Test" on type "AggregateObjectsObj".', 'path' => null]],
        ]), 'http://127.0.0.1:8080');
        $store = new Store($httpClient, 'Test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot query field "Test" on type "AggregateObjectsObj".');

        $store->count();
    }

    #[TestWith([''])]
    #[TestWith(['<html><body>Not the store</body></html>'])]
    public function testFindKeepsTheStatusOfAnErrorWithoutJsonBody(string $body)
    {
        $httpClient = new MockHttpClient(new MockResponse($body, ['http_code' => 422]), 'http://127.0.0.1:8080');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 422 returned for "http://127.0.0.1:8080/v1/objects/test/123e4567-e89b-12d3-a456-426614174000"');
        $this->expectExceptionCode(422);
        $store->find('123e4567-e89b-12d3-a456-426614174000');
    }

    /**
     * @param \Closure(Store): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testExceptionsOfTheHttpClientAreConverted(\Closure $call)
    {
        $httpClient = new MockHttpClient(new MockResponse('', ['error' => 'Connection refused for "http://user:secret@127.0.0.1/test?key=secret".']));

        try {
            $call(new Store($httpClient, 'test'));
            $this->fail('An exception should have been thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Connection refused for "http://127.0.0.1/test".', $exception->getMessage());
            $this->assertInstanceOf(TransportExceptionInterface::class, $exception->getPrevious());
        }
    }

    /**
     * @return iterable<string, array{\Closure(Store): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'setup' => [static fn (Store $store) => $store->setup()];
        yield 'add' => [static fn (Store $store) => $store->add(new VectorDocument('0191a9a0-0000-7000-8000-000000000001', new Vector([0.1, 0.2, 0.3])))];
        yield 'remove' => [static fn (Store $store) => $store->remove('0191a9a0-0000-7000-8000-000000000001')];
        yield 'clear' => [static fn (Store $store) => $store->clear()];
        yield 'find' => [static fn (Store $store) => $store->find('0191a9a0-0000-7000-8000-000000000001')];
        yield 'vector query' => [static fn (Store $store) => iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))))];
        yield 'similar query' => [static fn (Store $store) => iterator_to_array($store->query(new SimilarQuery('0191a9a0-0000-7000-8000-000000000001')))];
        yield 'count' => [static fn (Store $store) => $store->count()];
        yield 'drop' => [static fn (Store $store) => $store->drop()];
    }
}
