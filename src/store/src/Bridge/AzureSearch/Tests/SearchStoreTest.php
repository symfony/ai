<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\AzureSearch\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Vector\NullVector;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Bridge\AzureSearch\SearchStore;
use Symfony\AI\Store\Bridge\AzureSearch\StoreFactory;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\RuntimeException;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class SearchStoreTest extends TestCase
{
    public function testAddDocumentsSuccessfully()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'value' => [
                    ['key' => 'doc1', 'status' => true, 'errorMessage' => null, 'statusCode' => 201],
                ],
            ], [
                'http_code' => 200,
            ]),
        ]);

        $store = new SearchStore($httpClient, 'test-index');

        $uuid = Uuid::v4();
        $document = new VectorDocument($uuid, new Vector([0.1, 0.2, 0.3]));

        $store->add($document);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testAddDocumentsWithMetadata()
    {
        $httpClient = new MockHttpClient([
            function (string $method, string $url, array $options): JsonMockResponse {
                $this->assertSame('POST', $method);
                $this->assertSame('https://test.search.windows.net/indexes/test-index/docs/index', $url);
                // Check normalized headers as Symfony HTTP client might lowercase them
                $this->assertArrayHasKey('normalized_headers', $options);
                $this->assertIsArray($options['normalized_headers']);

                $this->assertArrayHasKey('body', $options);
                $this->assertIsString($options['body']);
                $body = json_decode($options['body'], true);
                $this->assertIsArray($body);
                $this->assertArrayHasKey('value', $body);
                $this->assertIsArray($body['value']);
                $this->assertCount(1, $body['value']);
                $this->assertArrayHasKey(0, $body['value']);
                $this->assertIsArray($body['value'][0]);
                $this->assertArrayHasKey('title', $body['value'][0]);
                $this->assertSame('Test Document', $body['value'][0]['title']);

                return new JsonMockResponse([
                    'value' => [
                        ['key' => 'doc1', 'status' => true, 'errorMessage' => null, 'statusCode' => 201],
                    ],
                ], [
                    'http_code' => 200,
                ]);
            },
        ], 'https://test.search.windows.net/');

        $store = new SearchStore($httpClient, 'test-index');

        $uuid = Uuid::v4();
        $document = new VectorDocument($uuid, new Vector([0.1, 0.2, 0.3]), new Metadata(['title' => 'Test Document']));

        $store->add($document);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testAddDocumentsFailure()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'error' => [
                    'code' => 'InvalidRequest',
                    'message' => 'Invalid document format',
                ],
            ], [
                'http_code' => 400,
            ]),
        ]);

        $store = new SearchStore($httpClient, 'test-index');

        $uuid = Uuid::v4();
        $document = new VectorDocument($uuid, new Vector([0.1, 0.2, 0.3]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 400 returned for "https://example.com/indexes/test-index/docs/index": {"error":');
        $this->expectExceptionCode(400);

        $store->add($document);
    }

    public function testQueryReturnsDocuments()
    {
        $uuid1 = Uuid::v4()->toString();
        $uuid2 = Uuid::v4()->toString();

        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'value' => [
                    [
                        'id' => $uuid1,
                        'vector' => [0.1, 0.2, 0.3],
                        '@search.score' => 0.95,
                        'title' => 'First Document',
                    ],
                    [
                        'id' => $uuid2,
                        'vector' => [0.4, 0.5, 0.6],
                        '@search.score' => 0.85,
                        'title' => 'Second Document',
                    ],
                ],
            ], [
                'http_code' => 200,
            ]),
        ]);

        $store = new SearchStore($httpClient, 'test-index');

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertCount(2, $results);
        $this->assertInstanceOf(VectorDocument::class, $results[0]);
        $this->assertInstanceOf(VectorDocument::class, $results[1]);
        $this->assertEquals($uuid1, $results[0]->getId());
        $this->assertEquals($uuid2, $results[1]->getId());
        $this->assertSame(['title' => 'First Document'], $results[0]->getMetadata()->getArrayCopy());
        $this->assertSame(['title' => 'Second Document'], $results[1]->getMetadata()->getArrayCopy());
        $this->assertSame([0.1, 0.2, 0.3], $results[0]->getVector()->getData());
        $this->assertSame(0.95, $results[0]->getScore());
        $this->assertSame(0.85, $results[1]->getScore());
    }

    public function testCountReturnsDocumentCount()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                '@odata.count' => 42,
                'value' => [],
            ], [
                'http_code' => 200,
            ]),
        ]);

        $store = StoreFactory::create(
            'test-index',
            'vector',
            'https://test.search.windows.net',
            'test-api-key',
            '2023-11-01',
            $httpClient,
        );

        $this->assertSame(42, $store->count());
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testQueryWithCustomVectorFieldName()
    {
        $httpClient = new MockHttpClient([
            function (string $method, string $url, array $options): JsonMockResponse {
                $this->assertArrayHasKey('body', $options);
                $this->assertIsString($options['body']);
                $body = json_decode($options['body'], true);
                $this->assertIsArray($body);
                $this->assertArrayHasKey('vectorQueries', $body);
                $this->assertIsArray($body['vectorQueries']);
                $this->assertArrayHasKey(0, $body['vectorQueries']);
                $this->assertIsArray($body['vectorQueries'][0]);
                $this->assertArrayHasKey('fields', $body['vectorQueries'][0]);
                $this->assertSame('custom_vector_field', $body['vectorQueries'][0]['fields']);

                return new JsonMockResponse([
                    'value' => [
                        [
                            'id' => Uuid::v4()->toRfc4122(),
                            'custom_vector_field' => [0.1, 0.2, 0.3],
                            '@search.score' => 0.95,
                        ],
                    ],
                ], [
                    'http_code' => 200,
                ]);
            },
        ]);

        $store = new SearchStore($httpClient, 'test-index', 'custom_vector_field');

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertCount(1, $results);
        $this->assertInstanceOf(VectorDocument::class, $results[0]);
    }

    public function testQuerySendsAnApproximateVectorQueryByDefault()
    {
        $httpClient = new MockHttpClient([
            function (string $method, string $url, array $options): JsonMockResponse {
                $this->assertSame([
                    'vectorQueries' => [
                        [
                            'kind' => 'vector',
                            'vector' => [0.1, 0.2, 0.3],
                            'fields' => 'vector',
                            'k' => 5,
                        ],
                    ],
                    'top' => 5,
                ], json_decode($options['body'], true));

                return new JsonMockResponse(['value' => []]);
            },
        ]);

        $store = new SearchStore($httpClient, 'test-index');

        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testQueryWithLimitAndExhaustiveOptions()
    {
        $httpClient = new MockHttpClient([
            function (string $method, string $url, array $options): JsonMockResponse {
                $this->assertSame([
                    'vectorQueries' => [
                        [
                            'kind' => 'vector',
                            'vector' => [0.1, 0.2, 0.3],
                            'fields' => 'vector',
                            'k' => 20,
                            'exhaustive' => true,
                        ],
                    ],
                    'top' => 20,
                ], json_decode($options['body'], true));

                return new JsonMockResponse(['value' => []]);
            },
        ]);

        $store = new SearchStore($httpClient, 'test-index');

        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), ['limit' => 20, 'exhaustive' => true]));

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testQueryFailure()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'error' => [
                    'code' => 'InvalidRequest',
                    'message' => 'Invalid query format',
                ],
            ], [
                'http_code' => 400,
            ]),
        ]);

        $store = new SearchStore($httpClient, 'test-index');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 400 returned for "https://example.com/indexes/test-index/docs/search": {"error":');
        $this->expectExceptionCode(400);

        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));
    }

    public function testQueryWithNullVector()
    {
        $uuid = Uuid::v4();

        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'value' => [
                    [
                        'id' => $uuid->toRfc4122(),
                        'vector' => null,
                        '@search.score' => 0.95,
                        'title' => 'Document without vector',
                    ],
                ],
            ], [
                'http_code' => 200,
            ]),
        ]);

        $store = new SearchStore($httpClient, 'test-index');

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertCount(1, $results);
        $this->assertInstanceOf(VectorDocument::class, $results[0]);
        $this->assertInstanceOf(NullVector::class, $results[0]->getVector());
    }

    public function testRemoveWithSingleId()
    {
        $httpClient = new MockHttpClient([
            function (string $method, string $url, array $options): JsonMockResponse {
                $this->assertSame('POST', $method);
                $this->assertSame('https://test.search.windows.net/indexes/test-index/docs/index', $url);

                $this->assertArrayHasKey('body', $options);
                $this->assertIsString($options['body']);
                $body = json_decode($options['body'], true);
                $this->assertIsArray($body);
                $this->assertArrayHasKey('value', $body);
                $this->assertIsArray($body['value']);
                $this->assertCount(1, $body['value']);
                $this->assertArrayHasKey('id', $body['value'][0]);
                $this->assertSame('doc1', $body['value'][0]['id']);
                $this->assertArrayHasKey('@search.action', $body['value'][0]);
                $this->assertSame('delete', $body['value'][0]['@search.action']);

                return new JsonMockResponse([
                    'value' => [
                        ['key' => 'doc1', 'status' => true, 'errorMessage' => null, 'statusCode' => 200],
                    ],
                ], [
                    'http_code' => 200,
                ]);
            },
        ], 'https://test.search.windows.net/');

        $store = new SearchStore($httpClient, 'test-index');

        $store->remove('doc1');

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testRemoveRejectsOptions()
    {
        $store = new SearchStore(new MockHttpClient(), 'test-index');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->remove('id', ['foo' => 'bar']);
    }

    public function testClearSearchesAndDeletesAllDocuments()
    {
        $httpClient = new MockHttpClient([
            function (string $method, string $url, array $options): JsonMockResponse {
                $this->assertSame('POST', $method);
                $this->assertSame('https://test.search.windows.net/indexes/test-index/docs/search', $url);

                $this->assertArrayHasKey('body', $options);
                $this->assertIsString($options['body']);
                $body = json_decode($options['body'], true);
                $this->assertIsArray($body);
                $this->assertSame('*', $body['search']);
                $this->assertSame('id', $body['select']);
                $this->assertSame(1000, $body['top']);

                return new JsonMockResponse([
                    'value' => [
                        ['id' => 'doc1'],
                        ['id' => 'doc2'],
                    ],
                ], ['http_code' => 200]);
            },
            function (string $method, string $url, array $options): JsonMockResponse {
                $this->assertSame('POST', $method);
                $this->assertSame('https://test.search.windows.net/indexes/test-index/docs/index', $url);

                $this->assertArrayHasKey('body', $options);
                $this->assertIsString($options['body']);
                $body = json_decode($options['body'], true);
                $this->assertIsArray($body);
                $this->assertCount(2, $body['value']);
                $this->assertSame('doc1', $body['value'][0]['id']);
                $this->assertSame('delete', $body['value'][0]['@search.action']);
                $this->assertSame('doc2', $body['value'][1]['id']);
                $this->assertSame('delete', $body['value'][1]['@search.action']);

                return new JsonMockResponse(['value' => []], ['http_code' => 200]);
            },
            new JsonMockResponse(['value' => []], ['http_code' => 200]),
        ], 'https://test.search.windows.net/');

        $store = new SearchStore($httpClient, 'test-index');

        $store->clear();

        $this->assertSame(3, $httpClient->getRequestsCount());
    }

    public function testClearRetriesWhileTheIndexHasNotCaughtUp()
    {
        // an already deleted document can still show up in the search result, which must not be mistaken
        // for an empty index - the store deletes it again until the index reports no documents left
        $httpClient = new MockHttpClient([
            new JsonMockResponse(['value' => [['id' => 'doc1']]], ['http_code' => 200]),
            new JsonMockResponse(['value' => []], ['http_code' => 200]),
            new JsonMockResponse(['value' => [['id' => 'doc1']]], ['http_code' => 200]),
            new JsonMockResponse(['value' => []], ['http_code' => 200]),
            new JsonMockResponse(['value' => []], ['http_code' => 200]),
        ], 'https://test.search.windows.net/');

        $store = new SearchStore($httpClient, 'test-index');

        $store->clear();

        $this->assertSame(5, $httpClient->getRequestsCount());
    }

    public function testClearFailsWhenTheIndexKeepsReturningTheSameDocuments()
    {
        $responses = [];
        for ($i = 0; $i < 24; ++$i) {
            $responses[] = new JsonMockResponse(['value' => [['id' => 'doc1']]], ['http_code' => 200]);
            $responses[] = new JsonMockResponse(['value' => []], ['http_code' => 200]);
        }

        $httpClient = new MockHttpClient($responses, 'https://test.search.windows.net/');

        $store = new SearchStore($httpClient, 'test-index');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The "test-index" index still returns the same 1 document(s) after deleting them repeatedly.');

        $store->clear();
    }

    public function testClearFailsOnPartiallyFailedDeletes()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse(['value' => [['id' => 'doc1']]], ['http_code' => 200]),
            new JsonMockResponse(['value' => [
                ['key' => 'doc1', 'status' => false, 'errorMessage' => 'Document not found'],
            ]], ['http_code' => 207]),
        ], 'https://test.search.windows.net/');

        $store = new SearchStore($httpClient, 'test-index');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Azure Search request failed for 1 document(s): "doc1: Document not found".');

        $store->clear();
    }

    public function testClearWithCustomBatchSize()
    {
        $httpClient = new MockHttpClient([
            function (string $method, string $url, array $options): JsonMockResponse {
                $this->assertIsString($options['body']);
                $body = json_decode($options['body'], true);
                $this->assertIsArray($body);
                $this->assertSame(250, $body['top']);

                return new JsonMockResponse(['value' => []], ['http_code' => 200]);
            },
        ], 'https://test.search.windows.net/');

        $store = new SearchStore($httpClient, 'test-index');

        $store->clear(['batch_size' => 250]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testClearWithInvalidBatchSize()
    {
        $store = new SearchStore(new MockHttpClient(), 'test-index');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "batch_size" option must be a positive integer.');

        $store->clear(['batch_size' => 0]);
    }

    public function testClearWithUnsupportedOption()
    {
        $store = new SearchStore(new MockHttpClient(), 'test-index');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only the "batch_size" option is supported.');

        $store->clear(['foo' => 'bar']);
    }

    public function testClearWithEmptyIndex()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse(['value' => []], ['http_code' => 200]),
        ], 'https://test.search.windows.net/');

        $store = new SearchStore($httpClient, 'test-index');

        $store->clear();

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testRemoveWithMultipleIds()
    {
        $httpClient = new MockHttpClient([
            function (string $method, string $url, array $options): JsonMockResponse {
                $this->assertSame('POST', $method);
                $this->assertSame('https://test.search.windows.net/indexes/test-index/docs/index', $url);

                $this->assertArrayHasKey('body', $options);
                $this->assertIsString($options['body']);
                $body = json_decode($options['body'], true);
                $this->assertIsArray($body);
                $this->assertArrayHasKey('value', $body);
                $this->assertIsArray($body['value']);
                $this->assertCount(3, $body['value']);

                $this->assertArrayHasKey('id', $body['value'][0]);
                $this->assertSame('doc1', $body['value'][0]['id']);
                $this->assertArrayHasKey('@search.action', $body['value'][0]);
                $this->assertSame('delete', $body['value'][0]['@search.action']);

                $this->assertArrayHasKey('id', $body['value'][1]);
                $this->assertSame('doc2', $body['value'][1]['id']);
                $this->assertArrayHasKey('@search.action', $body['value'][1]);
                $this->assertSame('delete', $body['value'][1]['@search.action']);

                $this->assertArrayHasKey('id', $body['value'][2]);
                $this->assertSame('doc3', $body['value'][2]['id']);
                $this->assertArrayHasKey('@search.action', $body['value'][2]);
                $this->assertSame('delete', $body['value'][2]['@search.action']);

                return new JsonMockResponse([
                    'value' => [
                        ['key' => 'doc1', 'status' => true, 'errorMessage' => null, 'statusCode' => 200],
                        ['key' => 'doc2', 'status' => true, 'errorMessage' => null, 'statusCode' => 200],
                        ['key' => 'doc3', 'status' => true, 'errorMessage' => null, 'statusCode' => 200],
                    ],
                ], [
                    'http_code' => 200,
                ]);
            },
        ], 'https://test.search.windows.net/');

        $store = new SearchStore($httpClient, 'test-index');

        $store->remove(['doc1', 'doc2', 'doc3']);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testRemoveWithEmptyArray()
    {
        $httpClient = new MockHttpClient([]);

        $store = new SearchStore($httpClient, 'test-index');

        $store->remove([]);

        $this->assertSame(0, $httpClient->getRequestsCount());
    }

    public function testRemoveFailure()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'error' => [
                    'code' => 'InvalidRequest',
                    'message' => 'Document not found',
                ],
            ], [
                'http_code' => 404,
            ]),
        ]);

        $store = new SearchStore($httpClient, 'test-index');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 404 returned for "https://example.com/indexes/test-index/docs/index": {"error":');
        $this->expectExceptionCode(404);

        $store->remove('nonexistent-doc');
    }

    public function testFindLooksTheDocumentUpByKey()
    {
        $httpClient = new MockHttpClient([
            function (string $method, string $url): JsonMockResponse {
                $this->assertSame('GET', $method);
                $this->assertSame('https://test.search.windows.net/indexes/test-index/docs/123e4567-e89b-12d3-a456-426614174000?api-version=2026-04-01', $url);

                return new JsonMockResponse([
                    'id' => '123e4567-e89b-12d3-a456-426614174000',
                    'vector' => [0.1, 0.2, 0.3],
                    'title' => 'Test Document',
                ]);
            },
        ]);

        $store = StoreFactory::create('test-index', 'vector', 'https://test.search.windows.net', 'test-api-key', '2026-04-01', $httpClient);

        $document = $store->find('123e4567-e89b-12d3-a456-426614174000');

        $this->assertSame(1, $httpClient->getRequestsCount());
        $this->assertNotNull($document);
        $this->assertSame('123e4567-e89b-12d3-a456-426614174000', $document->getId());
        $this->assertSame([0.1, 0.2, 0.3], $document->getVector()->getData());
        $this->assertSame('Test Document', $document->getMetadata()['title']);
        $this->assertNull($document->getScore());
    }

    public function testFindEncodesTheKeyInThePath()
    {
        $httpClient = new MockHttpClient([
            function (string $method, string $url): JsonMockResponse {
                $this->assertSame('https://test.search.windows.net/indexes/test-index/docs/a%3Db', $url);

                return new JsonMockResponse(['id' => 'a=b', 'vector' => [0.1]]);
            },
        ], 'https://test.search.windows.net/');

        $store = new SearchStore($httpClient, 'test-index');

        $this->assertNotNull($store->find('a=b'));
    }

    public function testFindReturnsNullForAnUnknownId()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([], ['http_code' => 404]),
            new JsonMockResponse(['@odata.count' => 3, 'value' => []]),
        ]);

        $store = new SearchStore($httpClient, 'test-index');

        $this->assertNull($store->find('unknown-id'));
    }

    public function testFindThrowsWhenTheIndexDoesNotExist()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([], ['http_code' => 404]),
            new JsonMockResponse(['error' => ['message' => 'The index was not found.']], ['http_code' => 404]),
        ]);

        $store = new SearchStore($httpClient, 'test-index');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 404 returned for "https://example.com/indexes/test-index/docs/search": {"error":');
        $this->expectExceptionCode(404);

        $store->find('unknown-id');
    }

    public function testFindFailure()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'error' => [
                    'code' => 'Forbidden',
                    'message' => 'Access denied',
                ],
            ], [
                'http_code' => 403,
            ]),
        ]);

        $store = new SearchStore($httpClient, 'test-index');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 403 returned for "https://example.com/indexes/test-index/docs/doc-id": {"error":');
        $this->expectExceptionCode(403);

        $store->find('doc-id');
    }

    public function testFindFailsWhenTheVectorFieldIsNotRetrievable()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse(['id' => 'doc-id', 'title' => 'Test Document']),
        ]);

        $store = new SearchStore($httpClient, 'test-index', 'custom_vector_field');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The "custom_vector_field" field of the "test-index" index must be retrievable to find a document with its vector.');

        $store->find('doc-id');
    }

    public function testSimilarQueryLeavesTheDocumentOut()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse(['id' => 'doc-id', 'vector' => [0.1, 0.2, 0.3]]),
            function (string $method, string $url, array $options): JsonMockResponse {
                $this->assertSame([
                    'vectorQueries' => [
                        [
                            'kind' => 'vector',
                            'vector' => [0.1, 0.2, 0.3],
                            'fields' => 'vector',
                            'k' => 2,
                        ],
                    ],
                    'top' => 2,
                ], json_decode($options['body'], true));

                return new JsonMockResponse([
                    'value' => [
                        ['id' => 'doc-id', 'vector' => [0.1, 0.2, 0.3], '@search.score' => 1.0],
                        ['id' => 'other-id', 'vector' => [0.1, 0.2, 0.4], '@search.score' => 0.9],
                    ],
                ]);
            },
        ]);

        $store = new SearchStore($httpClient, 'test-index');

        $results = iterator_to_array($store->query(new SimilarQuery('doc-id'), ['limit' => 1]), false);

        $this->assertCount(1, $results);
        $this->assertSame('other-id', $results[0]->getId());
    }

    public function testStorePassesHttpOptionsToAllRequests()
    {
        $timeouts = [];
        $searches = 0;
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$timeouts, &$searches): JsonMockResponse {
            $timeouts[] = $options['timeout'] ?? null;

            if (str_ends_with($url, '/search') && 2 === ++$searches) {
                return new JsonMockResponse(['value' => [['id' => 'doc1']]], ['http_code' => 200]);
            }

            if (str_ends_with($url, '/docs/missing')) {
                return new JsonMockResponse([], ['http_code' => 404]);
            }

            if (str_ends_with($url, '/docs/doc1')) {
                return new JsonMockResponse(['id' => 'doc1', 'vector' => [0.1, 0.2, 0.3]], ['http_code' => 200]);
            }

            return new JsonMockResponse(['value' => []], ['http_code' => 200]);
        }, 'https://test.search.windows.net/');

        $store = new SearchStore($httpClient, 'test-index');
        $httpOptions = ['http_options' => ['timeout' => 7.0]];

        $store->add(new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2, 0.3])), $httpOptions);
        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), $httpOptions));
        $store->remove('doc1', $httpOptions);
        $store->clear($httpOptions);

        // the 404 of a missing document is followed by a count request
        $store->find('missing', $httpOptions);
        iterator_to_array($store->query(new SimilarQuery('doc1'), $httpOptions));

        $this->assertSame(array_fill(0, 10, 7.0), $timeouts);
    }

    public function testStoreSupportsVectorQuery()
    {
        $store = new SearchStore(new MockHttpClient(), 'test-index');
        $this->assertTrue($store->supports(VectorQuery::class));
        $this->assertTrue($store->supports(SimilarQuery::class));
    }

    /**
     * @param \Closure(SearchStore): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testExceptionsOfTheHttpClientAreConverted(\Closure $call)
    {
        $httpClient = new MockHttpClient(new MockResponse('', ['error' => 'Connection refused for "http://user:secret@127.0.0.1/test?key=secret".']));

        try {
            $call(new SearchStore($httpClient, 'test'));
            $this->fail('An exception should have been thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Connection refused for "http://127.0.0.1/test".', $exception->getMessage());
            $this->assertInstanceOf(TransportExceptionInterface::class, $exception->getPrevious());
        }
    }

    /**
     * @return iterable<string, array{\Closure(SearchStore): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'add' => [static fn (SearchStore $store) => $store->add(new VectorDocument('0191a9a0-0000-7000-8000-000000000001', new Vector([0.1, 0.2, 0.3])))];
        yield 'remove' => [static fn (SearchStore $store) => $store->remove('0191a9a0-0000-7000-8000-000000000001')];
        yield 'clear' => [static fn (SearchStore $store) => $store->clear()];
        yield 'find' => [static fn (SearchStore $store) => $store->find('0191a9a0-0000-7000-8000-000000000001')];
        yield 'vector query' => [static fn (SearchStore $store) => iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))))];
        yield 'similar query' => [static fn (SearchStore $store) => iterator_to_array($store->query(new SimilarQuery('0191a9a0-0000-7000-8000-000000000001')))];
        yield 'count' => [static fn (SearchStore $store) => $store->count()];
    }
}
