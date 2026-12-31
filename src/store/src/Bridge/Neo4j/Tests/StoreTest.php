<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Neo4j\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Bridge\Neo4j\Store;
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
    public function testStoreCannotSetupOnInvalidResponse()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([], [
                'http_code' => 400,
            ]),
        ]);

        $store = new Store(ScopingHttpClient::forBaseUri($httpClient, 'http://127.0.0.1:7474/'), 'symfony', 'symfony', 'symfony');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 400 returned for "http://127.0.0.1:7474/db/symfony/query/v2"');
        $this->expectExceptionCode(400);
        $store->setup();
    }

    public function testRemoveRejectsOptions()
    {
        $store = new Store(new MockHttpClient(), 'symfony', 'symfony', 'document');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->remove('id', ['foo' => 'bar']);
    }

    public function testStoreCannotSetup()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    'fields' => [],
                    'values' => [],
                ],
                'bookmarks' => [
                    'FB:kcwQ5zbxUD1ESXmS6UjG2xKCZMkAoJB=',
                ],
            ], [
                'http_code' => 200,
            ]),
            new JsonMockResponse([
                'data' => [
                    'fields' => [],
                    'values' => [],
                ],
                'notifications' => [
                    [
                        'code' => 'Neo.ClientNotification.Schema.IndexOrConstraintAlreadyExists',
                        'description' => '`VECTOR INDEX movies FOR (e:symfony) ON (e.symfony)` already exists.',
                        'severity' => 'INFORMATION',
                        'title' => '"`CREATE VECTOR INDEX movies IF NOT EXISTS FOR (symfony:symfony) ON (symfony.symfony) OPTIONS {indexConfig: {`vector.dimensions`: 1536, `vector.similarity_function`: "cosine", `vector.quantization.enabled`: false}}` has no effect.',
                        'position' => null,
                        'category' => 'SCHEMA',
                    ],
                ],
                'bookmarks' => [
                    'FB:kcwQ5zbxUD1ESXmS6UjG2xKCZMkAoJA=',
                ],
            ], [
                'http_code' => 202,
            ]),
        ]);

        $store = new Store(ScopingHttpClient::forBaseUri($httpClient, 'http://127.0.0.1:7474/'), 'symfony', 'symfony', 'symfony');

        $store->setup();
        $store->setup();

        $this->assertSame(2, $httpClient->getRequestsCount());
    }

    public function testStoreCannotDropOnInvalidResponse()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([], [
                'http_code' => 400,
            ]),
        ]);

        $store = new Store(ScopingHttpClient::forBaseUri($httpClient, 'http://127.0.0.1:7474/'), 'symfony', 'symfony', 'symfony');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 400 returned for "http://127.0.0.1:7474/db/symfony/query/v2"');
        $this->expectExceptionCode(400);
        $store->drop();
    }

    public function testStoreCanDrop()
    {
        $statements = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$statements): JsonMockResponse {
            $statements[] = json_decode($options['body'], true)['statement'];

            return new JsonMockResponse([], [
                'http_code' => 200,
            ]);
        });

        $store = new Store(ScopingHttpClient::forBaseUri($httpClient, 'http://127.0.0.1:7474/'), 'symfony', 'chunks', 'document');

        $store->drop(['batch_size' => 500]);

        $this->assertSame([
            'MATCH (n:`document`) CALL (n) { DETACH DELETE n } IN TRANSACTIONS OF 500 ROWS',
            'DROP INDEX chunks IF EXISTS',
        ], $statements);
    }

    public function testStoreCanClear()
    {
        $body = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$body): JsonMockResponse {
            $body = $options['body'] ?? null;

            return new JsonMockResponse([], [
                'http_code' => 200,
            ]);
        });

        $store = new Store(ScopingHttpClient::forBaseUri($httpClient, 'http://127.0.0.1:7474/'), 'symfony', 'symfony', 'document');

        $store->clear();

        $this->assertSame(1, $httpClient->getRequestsCount());
        $this->assertSame('MATCH (n:`document`) CALL (n) { DETACH DELETE n } IN TRANSACTIONS OF 10000 ROWS', json_decode($body, true)['statement']);
    }

    public function testStoreCanClearWithCustomBatchSize()
    {
        $body = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$body): JsonMockResponse {
            $body = $options['body'] ?? null;

            return new JsonMockResponse([], [
                'http_code' => 200,
            ]);
        });

        $store = new Store(ScopingHttpClient::forBaseUri($httpClient, 'http://127.0.0.1:7474/'), 'symfony', 'symfony', 'document');

        $store->clear(['batch_size' => 500]);

        $this->assertSame('MATCH (n:`document`) CALL (n) { DETACH DELETE n } IN TRANSACTIONS OF 500 ROWS', json_decode($body, true)['statement']);
    }

    public function testStoreCannotClearWithInvalidBatchSize()
    {
        $store = new Store(new MockHttpClient(), 'symfony', 'symfony', 'document');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "batch_size" option must be a positive integer.');
        $store->clear(['batch_size' => 0]);
    }

    public function testStoreCannotClearWithUnsupportedOption()
    {
        $store = new Store(new MockHttpClient(), 'symfony', 'symfony', 'document');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only the "batch_size" option is supported.');
        $store->clear(['foo' => 'bar']);
    }

    public function testStoreCanFind()
    {
        $response = new JsonMockResponse([
            'data' => [
                'fields' => ['n'],
                'values' => [
                    [
                        [
                            'elementId' => '4:c0a8f0b2-3f1e-4b7a-9d2c-5e6f7a8b9c0d:0',
                            'labels' => ['document'],
                            'properties' => [
                                'embeddings' => [0.1, 0.2, 0.3],
                                'metadata' => json_encode(['foo' => 'bar']),
                                'id' => '123e4567-e89b-12d3-a456-426614174000',
                            ],
                        ],
                    ],
                ],
            ],
        ], [
            'http_code' => 202,
        ]);

        $store = new Store(ScopingHttpClient::forBaseUri(new MockHttpClient($response), 'http://127.0.0.1:7474/'), 'symfony', 'symfony', 'document');

        $document = $store->find('123e4567-e89b-12d3-a456-426614174000');

        $this->assertSame('POST', $response->getRequestMethod());
        $this->assertSame('http://127.0.0.1:7474/db/symfony/query/v2', $response->getRequestUrl());
        $this->assertSame([
            'statement' => 'MATCH (n:document) WHERE n.id IN $ids RETURN n LIMIT 1',
            'parameters' => ['ids' => ['123e4567-e89b-12d3-a456-426614174000']],
        ], json_decode($response->getRequestOptions()['body'], true));
        $this->assertNotNull($document);
        $this->assertSame('123e4567-e89b-12d3-a456-426614174000', $document->getId());
        $this->assertSame([0.1, 0.2, 0.3], $document->getVector()->getData());
        $this->assertSame(['foo' => 'bar'], $document->getMetadata()->getArrayCopy());
        $this->assertNull($document->getScore());
    }

    public function testStoreFindReturnsNullForAnUnknownId()
    {
        $response = new JsonMockResponse(['data' => ['fields' => ['n'], 'values' => []]], ['http_code' => 202]);
        $store = new Store(ScopingHttpClient::forBaseUri(new MockHttpClient($response), 'http://127.0.0.1:7474/'), 'symfony', 'symfony', 'document');

        $this->assertNull($store->find('unknown'));
    }

    public function testStoreFindLooksForAnIntegerIdAsAnIntegerToo()
    {
        $response = new JsonMockResponse(['data' => ['fields' => ['n'], 'values' => []]], ['http_code' => 202]);
        $store = new Store(ScopingHttpClient::forBaseUri(new MockHttpClient($response), 'http://127.0.0.1:7474/'), 'symfony', 'symfony', 'document');

        $store->find('42');

        $this->assertSame(['ids' => ['42', 42]], json_decode($response->getRequestOptions()['body'], true)['parameters']);
    }

    public function testStoreSimilarQueryLeavesTheDocumentOut()
    {
        $node = static fn (string $id, array $embeddings): array => [
            'elementId' => '4:c0a8f0b2-3f1e-4b7a-9d2c-5e6f7a8b9c0d:0',
            'labels' => ['document'],
            'properties' => [
                'embeddings' => $embeddings,
                'metadata' => json_encode([]),
                'id' => $id,
            ],
        ];

        $queryResponse = new JsonMockResponse([
            'data' => [
                'fields' => ['node', 'score'],
                'values' => [
                    [$node('first', [0.1, 0.2, 0.3]), 1.0],
                    [$node('second', [0.1, 0.2, 0.4]), 0.99],
                    [$node('third', [0.1, 0.3, 0.4]), 0.98],
                ],
            ],
        ], [
            'http_code' => 202,
        ]);

        $httpClient = new MockHttpClient([
            new JsonMockResponse(['data' => ['fields' => ['n'], 'values' => [[$node('first', [0.1, 0.2, 0.3])]]]], ['http_code' => 202]),
            $queryResponse,
        ]);

        $store = new Store(ScopingHttpClient::forBaseUri($httpClient, 'http://127.0.0.1:7474/'), 'symfony', 'symfony', 'document');

        $ids = [];
        foreach ($store->query(new SimilarQuery('first'), ['limit' => 2]) as $document) {
            $ids[] = $document->getId();
        }

        $this->assertSame(['second', 'third'], $ids);
        $body = json_decode($queryResponse->getRequestOptions()['body'], true);
        $this->assertSame(['limit' => 3, 'vectors' => [0.1, 0.2, 0.3]], $body['parameters']);
    }

    public function testStoreCanAdd()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    'fields' => [],
                    'values' => [],
                ],
                'bookmarks' => [
                    'FB:kcwQ5zbxUD1ESXmS6UjG2xKCZMkAoJB=',
                ],
            ], [
                'http_code' => 200,
            ]),
            new JsonMockResponse([
                'data' => [
                    'fields' => [
                        'n',
                    ],
                    'values' => [
                        [
                            [
                                'elementId' => '4:'.Uuid::v4()->toRfc4122(),
                                'labels' => [
                                    'symfony',
                                ],
                                'properties' => [
                                    'embeddings' => [0.1, 0.2, 0.3],
                                    'metadata' => [],
                                    'id' => Uuid::v4()->toRfc4122(),
                                ],
                            ],
                        ],
                    ],
                ],
                'bookmarks' => [
                    'FB:kcwQdJAosIhGT0yRm+Na1gMjaQqQ',
                ],
            ], [
                'http_code' => 200,
            ]),
            new JsonMockResponse([
                'data' => [
                    'fields' => [
                        'n',
                    ],
                    'values' => [
                        [
                            [
                                'elementId' => '4:'.Uuid::v4()->toRfc4122(),
                                'labels' => [
                                    'symfony',
                                ],
                                'properties' => [
                                    'embeddings' => [0.1, 0.2, 0.3],
                                    'metadata' => [],
                                    'id' => Uuid::v4()->toRfc4122(),
                                ],
                            ],
                        ],
                    ],
                ],
                'bookmarks' => [
                    'FB:kcwQdJAosIhGT0yRm+Na1gMjaQqS',
                ],
            ], [
                'http_code' => 200,
            ]),
        ]);

        $store = new Store(ScopingHttpClient::forBaseUri($httpClient, 'http://127.0.0.1:7474/'), 'symfony', 'symfony', 'symfony');

        $store->setup();
        $store->add([new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2, 0.3]))]);
        $store->add([new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2, 0.3]))]);

        $this->assertSame(3, $httpClient->getRequestsCount());
    }

    public function testStoreCanQuery()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    'fields' => [],
                    'values' => [],
                ],
                'bookmarks' => [
                    'FB:kcwQ5zbxUD1ESXmS6UjG2xKCZMkAoJB=',
                ],
            ], [
                'http_code' => 200,
            ]),
            new JsonMockResponse([
                'data' => [
                    'fields' => [
                        'n',
                    ],
                    'values' => [
                        [
                            [
                                'elementId' => '4:'.Uuid::v4()->toRfc4122(),
                                'labels' => [
                                    'symfony',
                                ],
                                'properties' => [
                                    'embeddings' => [0.1, 0.2, 0.3],
                                    'metadata' => [],
                                    'id' => Uuid::v4()->toRfc4122(),
                                ],
                            ],
                        ],
                    ],
                ],
                'bookmarks' => [
                    'FB:kcwQdJAosIhGT0yRm+Na1gMjaQqR',
                ],
            ], [
                'http_code' => 200,
            ]),
            new JsonMockResponse([
                'data' => [
                    'fields' => [
                        'node',
                        'score',
                    ],
                    'values' => [
                        [
                            [
                                'elementId' => '4:'.Uuid::v4()->toRfc4122(),
                                'labels' => [
                                    'symfony',
                                ],
                                'properties' => [
                                    'embeddings' => [0.1, 0.2, 0.3],
                                    'metadata' => json_encode([
                                        'foo' => 'bar',
                                    ]),
                                    'id' => Uuid::v4()->toRfc4122(),
                                ],
                            ],
                            0.1,
                        ],
                        [
                            [
                                'elementId' => '4:'.Uuid::v4()->toRfc4122(),
                                'labels' => [
                                    'symfony',
                                ],
                                'properties' => [
                                    'embeddings' => [0.1, 0.2, 0.3],
                                    'metadata' => json_encode([
                                        'foo' => 'bar',
                                    ]),
                                    'id' => Uuid::v4()->toRfc4122(),
                                ],
                            ],
                            0.1,
                        ],
                    ],
                ],
                'bookmarks' => [
                    'FB:kcwQdJAosIhGT0yRm+Na1gMjaQqT',
                ],
            ], [
                'http_code' => 200,
            ]),
        ]);

        $store = new Store(ScopingHttpClient::forBaseUri($httpClient, 'http://127.0.0.1:7474/'), 'symfony', 'symfony', 'symfony');

        $store->setup();
        $store->add([new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2, 0.3]))]);

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertCount(2, $results);
        $this->assertSame(3, $httpClient->getRequestsCount());
    }

    public function testStorePassesHttpOptionsToAllRequests()
    {
        $timeouts = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$timeouts): JsonMockResponse {
            $timeouts[] = $options['timeout'] ?? null;

            return new JsonMockResponse(['data' => ['fields' => [], 'values' => []]], [
                'http_code' => 200,
            ]);
        });

        $store = new Store(ScopingHttpClient::forBaseUri($httpClient, 'http://127.0.0.1:7474/'), 'symfony', 'symfony', 'symfony');
        $httpOptions = ['http_options' => ['timeout' => 7.0]];

        $store->add([new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2, 0.3]))], $httpOptions);
        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), $httpOptions));
        $store->remove('some-id', $httpOptions);
        $store->clear($httpOptions);
        $store->find('some-id', $httpOptions);
        iterator_to_array($store->query(new SimilarQuery('some-id'), $httpOptions));

        $this->assertSame(array_fill(0, 6, 7.0), $timeouts);
    }

    public function testStoreSupportsVectorQuery()
    {
        $store = new Store(new MockHttpClient(), 'neo4j', 'vector_index', 'Document');
        $this->assertTrue($store->supports(VectorQuery::class));
        $this->assertTrue($store->supports(SimilarQuery::class));
    }

    public function testStoreDoesNotSupportTextQuery()
    {
        $store = new Store(new MockHttpClient(), 'neo4j', 'vector_index', 'Document');
        $this->assertFalse($store->supports(TextQuery::class));
    }

    public function testStoreDoesNotSupportHybridQuery()
    {
        $store = new Store(new MockHttpClient(), 'neo4j', 'vector_index', 'Document');
        $this->assertFalse($store->supports(HybridQuery::class));
    }

    public function testCountReturnsDocumentCount()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'data' => [
                    'fields' => ['count'],
                    'values' => [[42]],
                ],
            ], [
                'http_code' => 200,
            ]),
        ]);

        $store = new Store(
            ScopingHttpClient::forBaseUri($httpClient, 'http://127.0.0.1:7474/'),
            'neo4j',
            'test_index',
            'TestNode',
        );

        $this->assertSame(42, $store->count());
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testQueryPassesTheLimit()
    {
        $response = new JsonMockResponse(['data' => ['values' => []]]);
        $store = new Store(ScopingHttpClient::forBaseUri(new MockHttpClient($response), 'http://127.0.0.1:7474/'), 'symfony', 'symfony', 'symfony');

        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), ['limit' => 20]));

        $body = json_decode($response->getRequestOptions()['body'], true);
        $this->assertStringContainsString('queryNodes("symfony", $limit, $vectors)', $body['statement']);
        $this->assertSame(20, $body['parameters']['limit']);
    }

    /**
     * @param \Closure(Store): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testExceptionsOfTheHttpClientAreConverted(\Closure $call)
    {
        $httpClient = new MockHttpClient(new MockResponse('', ['error' => 'Connection refused for "http://user:secret@127.0.0.1/test?key=secret".']));

        try {
            $call(new Store($httpClient, 'test', 'test', 'test'));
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
