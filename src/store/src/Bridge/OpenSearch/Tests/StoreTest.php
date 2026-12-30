<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\OpenSearch\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Bridge\OpenSearch\Store;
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
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class StoreTest extends TestCase
{
    public function testStoreCannotSetupOnExistingIndex()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse('', [
                'http_code' => 200,
            ]),
        ]);

        $store = new Store($httpClient, 'foo');
        $store->setup();

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testStoreCanSetup()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse('', [
                'http_code' => 404,
            ]),
            new JsonMockResponse([
                'settings' => [],
                'mappings' => [],
                'aliases' => [],
            ], [
                'http_code' => 200,
            ]),
        ]);

        $store = new Store($httpClient, 'foo');
        $store->setup();

        $this->assertSame(2, $httpClient->getRequestsCount());
    }

    public function testStoreCanSetupWithCustomConfiguration()
    {
        $createResponse = new JsonMockResponse([
            'settings' => [],
            'mappings' => [],
            'aliases' => [],
        ], [
            'http_code' => 200,
        ]);
        $httpClient = new MockHttpClient([
            new JsonMockResponse('', [
                'http_code' => 400,
            ]),
            $createResponse,
        ]);

        $store = new Store($httpClient, 'foo', '_vectors', 768, 'l1');
        $store->setup();

        $this->assertSame(2, $httpClient->getRequestsCount());
        $this->assertSame('{"settings":{"index.knn":true},"mappings":{"properties":{"_vectors":{"type":"knn_vector","dimension":768,"space_type":"l1"}}}}', $createResponse->getRequestOptions()['body']);
    }

    public function testStoreSetupRejectsOptions()
    {
        $httpClient = new MockHttpClient();

        $store = new Store($httpClient, 'foo');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->setup(['dimensions' => 768]);
    }

    public function testStoreCannotDropOnUndefinedIndex()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse('', [
                'http_code' => 404,
            ]),
        ]);

        $store = new Store($httpClient, 'foo');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The index "foo" does not exist.');
        $this->expectExceptionCode(0);
        $store->drop();
    }

    public function testStoreCanDrop()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse('', [
                'http_code' => 200,
            ]),
            new JsonMockResponse([
                'acknowledged' => true,
                'shards_acknowledged' => true,
                'index' => 'foo',
            ], [
                'http_code' => 200,
            ]),
        ]);

        $store = new Store($httpClient, 'foo');
        $store->drop();

        $this->assertSame(2, $httpClient->getRequestsCount());
    }

    public function testStoreCanSave()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'took' => 100,
                'errors' => false,
                'items' => [
                    [
                        'index' => [
                            '_index' => 'foo',
                            '_id' => Uuid::v7()->toRfc4122(),
                            '_version' => 1,
                            'result' => 'created',
                            '_shards' => [],
                            'status' => 201,
                        ],
                    ],
                ],
            ], [
                'http_code' => 200,
            ]),
        ]);

        $store = new Store($httpClient, 'foo');
        $store->add([new VectorDocument(Uuid::v7(), new Vector([0.1, 0.2, 0.3]))]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testStoreThrowsExceptionWhenBulkIndexingFails()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'took' => 3,
                'errors' => true,
                'items' => [
                    [
                        'index' => [
                            '_index' => 'foo',
                            '_id' => 'a',
                            '_version' => 1,
                            'result' => 'created',
                            'status' => 201,
                        ],
                    ],
                    [
                        'index' => [
                            '_index' => 'foo',
                            '_id' => 'b',
                            'status' => 400,
                            'error' => [
                                'type' => 'mapper_parsing_exception',
                                'reason' => 'failed to parse field [_vectors] of type [knn_vector] in document with id \'b\'. Preview of field\'s value: \'null\'',
                                'caused_by' => [
                                    'type' => 'illegal_argument_exception',
                                    'reason' => 'Vector dimension mismatch. Expected: 3, Given: 2',
                                ],
                            ],
                        ],
                    ],
                ],
            ], [
                'http_code' => 200,
            ]),
        ]);

        $store = new Store($httpClient, 'foo');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to process 1 of 2 bulk operation(s) on the "foo" index, first error for document "b": [mapper_parsing_exception] failed to parse field [_vectors] of type [knn_vector] in document with id \'b\'. Preview of field\'s value: \'null\' (caused by [illegal_argument_exception] Vector dimension mismatch. Expected: 3, Given: 2)');

        $store->add([
            new VectorDocument('a', new Vector([0.1, 0.2, 0.3])),
            new VectorDocument('b', new Vector([0.1, 0.2])),
        ]);
    }

    public function testStoreCanRemove()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'took' => 2,
                'errors' => false,
                'items' => [
                    [
                        'delete' => [
                            '_index' => 'foo',
                            '_id' => 'a',
                            '_version' => 2,
                            'result' => 'deleted',
                            'status' => 200,
                        ],
                    ],
                    [
                        'delete' => [
                            '_index' => 'foo',
                            '_id' => 'b',
                            '_version' => 1,
                            'result' => 'not_found',
                            'status' => 404,
                        ],
                    ],
                ],
            ], [
                'http_code' => 200,
            ]),
        ]);

        $store = new Store($httpClient, 'foo');
        $store->remove(['a', 'b']);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testRemoveRejectsOptions()
    {
        $store = new Store(new MockHttpClient(), 'foo');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->remove('id', ['foo' => 'bar']);
    }

    public function testClearRejectsOptions()
    {
        $store = new Store(new MockHttpClient(), 'foo');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->clear(['foo' => 'bar']);
    }

    public function testStoreThrowsExceptionWhenBulkRemovalFails()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'took' => 2,
                'errors' => true,
                'items' => [
                    [
                        'delete' => [
                            '_index' => 'foo',
                            '_id' => 'a',
                            'status' => 403,
                            'error' => [
                                'type' => 'cluster_block_exception',
                                'reason' => 'index [foo] blocked by: [FORBIDDEN/8/index write (api)];',
                            ],
                        ],
                    ],
                ],
            ], [
                'http_code' => 200,
            ]),
        ]);

        $store = new Store($httpClient, 'foo');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to process 1 of 1 bulk operation(s) on the "foo" index, first error for document "a": [cluster_block_exception] index [foo] blocked by: [FORBIDDEN/8/index write (api)];');

        $store->remove('a');
    }

    public function testStoreCanQuery()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'took' => 100,
                'errors' => false,
                'hits' => [
                    'total' => [
                        'value' => 1,
                        'relation' => 'eq',
                    ],
                    'hits' => [
                        [
                            '_index' => 'foo',
                            '_id' => Uuid::v7()->toRfc4122(),
                            '_score' => 0.4363918,
                            '_source' => [
                                '_vectors' => [0.1, 0.2, 0.3],
                                'metadata' => json_encode([
                                    'foo' => 'bar',
                                ]),
                            ],
                        ],
                        [
                            '_index' => 'foo',
                            '_id' => Uuid::v7()->toRfc4122(),
                            '_score' => 0.4363918,
                            '_source' => [
                                '_vectors' => [0.1, 0.4, 0.3],
                                'metadata' => json_encode([
                                    'foo' => 'bar',
                                ]),
                            ],
                        ],
                    ],
                ],
            ], [
                'http_code' => 200,
            ]),
        ]);

        $store = new Store($httpClient, 'foo');
        $results = $store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])));

        $this->assertCount(2, iterator_to_array($results));
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testStoreCanClear()
    {
        $requestedMethod = null;
        $requestedUrl = null;
        $requestedBody = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requestedMethod, &$requestedUrl, &$requestedBody): JsonMockResponse {
            $requestedMethod = $method;
            $requestedUrl = $url;
            $requestedBody = $options['body'];

            return new JsonMockResponse([
                'took' => 10,
                'timed_out' => false,
                'deleted' => 2,
            ], [
                'http_code' => 200,
            ]);
        });

        $store = new Store(ScopingHttpClient::forBaseUri($httpClient, 'http://127.0.0.1:9200/'), 'foo');
        $store->clear();

        $this->assertSame('POST', $requestedMethod);
        $this->assertSame('http://127.0.0.1:9200/foo/_delete_by_query?refresh=true&conflicts=proceed&scroll_size=1000', $requestedUrl);
        $this->assertSame('{"query":{"match_all":{}}}', $requestedBody);
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testFindGetsTheDocumentWithItsVector()
    {
        $response = new JsonMockResponse([
            '_index' => 'foo',
            '_id' => '123e4567-e89b-12d3-a456-426614174000',
            '_version' => 1,
            'found' => true,
            '_source' => [
                '_vectors' => [0.1, 0.2, 0.3],
                'metadata' => '{"foo":"bar"}',
            ],
        ]);
        $store = new Store(ScopingHttpClient::forBaseUri(new MockHttpClient($response), 'http://127.0.0.1:9200/'), 'foo');

        $document = $store->find('123e4567-e89b-12d3-a456-426614174000');

        $this->assertSame('GET', $response->getRequestMethod());
        $this->assertSame('http://127.0.0.1:9200/foo/_doc/123e4567-e89b-12d3-a456-426614174000', $response->getRequestUrl());

        $this->assertNotNull($document);
        $this->assertSame('123e4567-e89b-12d3-a456-426614174000', $document->getId());
        $this->assertSame([0.1, 0.2, 0.3], $document->getVector()->getData());
        $this->assertSame(['foo' => 'bar'], $document->getMetadata()->getArrayCopy());
        $this->assertNull($document->getScore());
    }

    public function testFindEncodesTheIdInThePath()
    {
        $response = new JsonMockResponse(['_index' => 'foo', '_id' => 'a/b', 'found' => false], ['http_code' => 404]);
        $store = new Store(ScopingHttpClient::forBaseUri(new MockHttpClient($response), 'http://127.0.0.1:9200/'), 'foo');

        $store->find('a/b');

        $this->assertSame('http://127.0.0.1:9200/foo/_doc/a%2Fb', $response->getRequestUrl());
    }

    public function testFindReturnsNullForAnUnknownId()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse(['_index' => 'foo', '_id' => 'unknown', 'found' => false], ['http_code' => 404]),
        ]);
        $store = new Store($httpClient, 'foo');

        $this->assertNull($store->find('unknown'));
    }

    public function testFindThrowsWhenTheIndexDoesNotExist()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'error' => ['type' => 'index_not_found_exception', 'reason' => 'no such index [foo]'],
                'status' => 404,
            ], ['http_code' => 404]),
        ]);
        $store = new Store(ScopingHttpClient::forBaseUri($httpClient, 'http://127.0.0.1:9200/'), 'foo');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 404 returned for "http://127.0.0.1:9200/foo/_doc/unknown"');

        $store->find('unknown');
    }

    public function testSimilarQueryLeavesTheDocumentOut()
    {
        $searchResponse = new JsonMockResponse(['hits' => ['hits' => [
            ['_id' => 'itself', '_score' => 1.0, '_source' => ['_vectors' => [0.1, 0.2, 0.3], 'metadata' => '{}']],
            ['_id' => 'other', '_score' => 0.9, '_source' => ['_vectors' => [0.1, 0.2, 0.4], 'metadata' => '{}']],
        ]]]);
        $httpClient = new MockHttpClient([
            new JsonMockResponse(['_id' => 'itself', 'found' => true, '_source' => ['_vectors' => [0.1, 0.2, 0.3], 'metadata' => '{}']]),
            $searchResponse,
        ]);
        $store = new Store($httpClient, 'foo');

        $documents = iterator_to_array($store->query(new SimilarQuery('itself'), ['limit' => 1, 'k' => 1]), false);

        $body = json_decode($searchResponse->getRequestOptions()['body'], true);
        $this->assertSame([0.1, 0.2, 0.3], $body['query']['knn']['_vectors']['vector']);
        $this->assertSame(2, $body['query']['knn']['_vectors']['k']);
        $this->assertSame(2, $body['size']);
        $this->assertCount(1, $documents);
        $this->assertSame('other', $documents[0]->getId());
    }

    public function testStorePassesHttpOptionsToAllRequests()
    {
        $timeouts = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$timeouts): JsonMockResponse {
            $timeouts[] = $options['timeout'] ?? null;

            if (str_ends_with($url, '/_doc/id1')) {
                return new JsonMockResponse(['_id' => 'id1', '_source' => ['_vectors' => [0.1, 0.2, 0.3], 'metadata' => '{}']]);
            }

            return new JsonMockResponse(['errors' => false, 'items' => [], 'hits' => ['hits' => []]], ['http_code' => 200]);
        });

        $store = new Store($httpClient, 'foo');
        $httpOptions = ['http_options' => ['timeout' => 7.0]];

        $store->add([new VectorDocument(Uuid::v7(), new Vector([0.1, 0.2, 0.3]))], $httpOptions);
        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), $httpOptions));
        $store->remove('id1', $httpOptions);
        $store->clear($httpOptions);

        $store->find('id1', $httpOptions);
        iterator_to_array($store->query(new SimilarQuery('id1'), $httpOptions));

        $this->assertSame(array_fill(0, 7, 7.0), $timeouts);
    }

    public function testStoreMergesCustomHeadersWithItsOwn()
    {
        $headers = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$headers): JsonMockResponse {
            $headers = $options['headers'];

            return new JsonMockResponse(['errors' => false, 'items' => []]);
        });

        $store = new Store($httpClient, 'foo');
        $store->remove('id1', ['http_options' => ['headers' => ['X-Request-Id' => 'abc', 'content-type' => 'text/plain']]]);

        $this->assertContains('X-Request-Id: abc', $headers);
        $this->assertContains('Content-Type: application/x-ndjson', $headers);
        $this->assertNotContains('content-type: text/plain', $headers);
    }

    public function testStoreSupportsVectorQuery()
    {
        $store = new Store(new MockHttpClient(), 'test-index');
        $this->assertTrue($store->supports(VectorQuery::class));
        $this->assertTrue($store->supports(SimilarQuery::class));
    }

    public function testStoreDoesNotSupportTextQuery()
    {
        $store = new Store(new MockHttpClient(), 'test-index');
        $this->assertFalse($store->supports(TextQuery::class));
    }

    public function testStoreDoesNotSupportHybridQuery()
    {
        $store = new Store(new MockHttpClient(), 'test-index');
        $this->assertFalse($store->supports(HybridQuery::class));
    }

    public function testCountReturnsDocumentCount()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'count' => 42,
                '_shards' => [
                    'total' => 1,
                    'successful' => 1,
                    'skipped' => 0,
                    'failed' => 0,
                ],
            ], [
                'http_code' => 200,
            ]),
        ]);

        $store = new Store($httpClient, 'foo');

        $this->assertSame(42, $store->count());
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testQueryReturnsAsManyHitsAsTheLimit()
    {
        $response = new JsonMockResponse(['hits' => ['hits' => []]]);
        $store = new Store(new MockHttpClient($response), 'foo');

        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), ['limit' => 20]));

        $body = json_decode($response->getRequestOptions()['body'], true);
        $this->assertSame(20, $body['size']);
        $this->assertSame(20, $body['query']['knn']['_vectors']['k']);
    }

    public function testQuerySearchesMoreNeighborsThanTheLimit()
    {
        $response = new JsonMockResponse(['hits' => ['hits' => []]]);
        $store = new Store(new MockHttpClient($response), 'foo');

        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), ['limit' => 20, 'k' => 50]));

        $body = json_decode($response->getRequestOptions()['body'], true);
        $this->assertSame(20, $body['size']);
        $this->assertSame(50, $body['query']['knn']['_vectors']['k']);
    }

    #[TestWith([''])]
    #[TestWith(['<html><body>Not the store</body></html>'])]
    public function testFindKeepsTheStatusOfAnErrorWithoutJsonBody(string $body)
    {
        $httpClient = new MockHttpClient(new MockResponse($body, ['http_code' => 404]), 'http://127.0.0.1:9200');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 404 returned for "http://127.0.0.1:9200/test/_doc/123e4567-e89b-12d3-a456-426614174000"');
        $this->expectExceptionCode(404);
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
