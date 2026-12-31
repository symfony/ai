<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Qdrant\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Bridge\Qdrant\Store;
use Symfony\AI\Store\Bridge\Qdrant\StoreFactory;
use Symfony\AI\Store\Document\Metadata;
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
    public function testStoreCannotSetupOnInvalidResponse()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'status' => 'ok',
                'result' => [
                    'exists' => false,
                ],
            ], [
                'http_code' => 200,
            ]),
            new JsonMockResponse([], [
                'http_code' => 400,
            ]),
        ], 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 400 returned for "http://127.0.0.1:6333/collections/test"');
        $this->expectExceptionCode(400);
        $store->setup();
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

    public function testStoreCanSetupOnExistingCollection()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'status' => 'ok',
                'result' => [
                    'exists' => true,
                ],
            ], [
                'http_code' => 200,
            ]),
            new JsonMockResponse([
                'status' => 'ok',
                'result' => true,
            ], [
                'http_code' => 200,
            ]),
        ], 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $store->setup();

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testStoreCannotDropOnInvalidResponse()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([], [
                'http_code' => 400,
            ]),
        ], 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 400 returned for "http://127.0.0.1:6333/collections/test"');
        $this->expectExceptionCode(400);
        $store->drop();
    }

    public function testStoreCanDropOnExistingCollection()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'status' => 'ok',
                'result' => [
                    'exists' => true,
                ],
            ], [
                'http_code' => 200,
            ]),
        ], 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $store->drop();

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testStoreCannotSetup()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'status' => 'ok',
                'result' => [
                    'exists' => false,
                ],
            ], [
                'http_code' => 200,
            ]),
            new JsonMockResponse([
                'status' => 'ok',
                'result' => true,
            ], [
                'http_code' => 200,
            ]),
        ], 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $store->setup();

        $this->assertSame(2, $httpClient->getRequestsCount());
    }

    public function testStoreCannotAddOnInvalidResponse()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([], [
                'http_code' => 400,
            ]),
        ], 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 400 returned for "http://127.0.0.1:6333/collections/test/points"');
        $this->expectExceptionCode(400);
        $store->add([new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2, 0.3]))]);
    }

    public function testStoreCanAdd()
    {
        $document = new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2, 0.3]));

        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use ($document): JsonMockResponse {
            self::assertArrayHasKey('wait', $options['query']);
            self::assertSame('true', $options['query']['wait']);

            return new JsonMockResponse([
                'time' => 0.002,
                'status' => 'ok',
                'result' => [
                    'points' => [
                        [
                            'id' => (string) $document->getId(),
                            'payload' => (array) $document->getMetadata(),
                            'vector' => $document->getVector()->getData(),
                        ],
                    ],
                ],
            ], [
                'http_code' => 200,
            ]);
        }, 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $store->add($document);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testStoreCanAddAsynchronously()
    {
        $document = new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2, 0.3]));

        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options): JsonMockResponse {
            self::assertArrayHasKey('wait', $options['query']);
            self::assertSame('false', $options['query']['wait']);

            return new JsonMockResponse([
                'time' => 0.002,
                'status' => 'ok',
                'result' => [
                    'status' => 'acknowledged',
                    'operation_id' => 1000000,
                ],
            ], [
                'http_code' => 200,
            ]);
        }, 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test', 1536, 'Cosine', true);

        $store->add($document);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testStoreCannotQueryOnInvalidResponse()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([], [
                'http_code' => 400,
            ]),
        ], 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 400 returned for "http://127.0.0.1:6333/collections/test/points/query"');
        $this->expectExceptionCode(400);
        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));
    }

    public function testStoreCanQuery()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'result' => [
                    'points' => [
                        [
                            'id' => Uuid::v4()->toRfc4122(),
                            'vector' => [0.1, 0.2, 0.3],
                            'payload' => [],
                        ],
                        [
                            'id' => Uuid::v4()->toRfc4122(),
                            'vector' => [0.2, 0.1, 0.3],
                            'payload' => [],
                        ],
                    ],
                ],
            ], [
                'http_code' => 200,
            ]),
        ], 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertSame(1, $httpClient->getRequestsCount());
        $this->assertCount(2, $results);
    }

    public function testStoreCanQueryWithFilters()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'result' => [
                    'points' => [
                        [
                            'id' => Uuid::v4()->toRfc4122(),
                            'vector' => [0.1, 0.2, 0.3],
                            'payload' => ['foo' => 'bar'],
                        ],
                        [
                            'id' => Uuid::v4()->toRfc4122(),
                            'vector' => [0.2, 0.1, 0.3],
                            'payload' => ['foo' => ['bar', 'baz']],
                        ],
                    ],
                ],
            ], [
                'http_code' => 200,
            ]),
        ], 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), [
            'filter' => [
                'must' => [
                    ['key' => 'foo', 'match' => ['value' => 'bar']],
                ],
            ],
        ]));

        $this->assertSame(1, $httpClient->getRequestsCount());
        $this->assertCount(2, $results);

        foreach ($results as $result) {
            $this->assertArrayHasKey('foo', $result->getMetadata());
            $this->assertTrue(
                'bar' === $result->getMetadata()['foo'] || (\is_array($result->getMetadata()['foo']) && \in_array('bar', $result->getMetadata()['foo'], true)),
                "Value should be 'bar' or an array containing 'bar'"
            );
        }
    }

    public function testStoreCanClear()
    {
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options): JsonMockResponse {
            self::assertSame('POST', $method);
            self::assertSame('http://127.0.0.1:6333/collections/test/points/delete?wait=true', $url);
            self::assertSame('{"filter":{"must":[]}}', $options['body']);

            return new JsonMockResponse([
                'time' => 0.002,
                'status' => 'ok',
                'result' => [
                    'status' => 'completed',
                    'operation_id' => 1000000,
                ],
            ], [
                'http_code' => 200,
            ]);
        }, 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $store->clear();

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testStoreCanClearAsynchronously()
    {
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options): JsonMockResponse {
            self::assertArrayHasKey('wait', $options['query']);
            self::assertSame('false', $options['query']['wait']);

            return new JsonMockResponse([
                'time' => 0.002,
                'status' => 'ok',
                'result' => [
                    'status' => 'acknowledged',
                    'operation_id' => 1000000,
                ],
            ], [
                'http_code' => 200,
            ]);
        }, 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test', 1536, 'Cosine', true);

        $store->clear();

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testStoreCanFind()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('http://127.0.0.1:6333/collections/test/points', $url);
            $this->assertSame([
                'ids' => ['123e4567-e89b-12d3-a456-426614174000'],
                'with_payload' => true,
                'with_vector' => true,
            ], json_decode($options['body'], true, 512, \JSON_THROW_ON_ERROR));

            return new JsonMockResponse([
                'status' => 'ok',
                'result' => [
                    [
                        'id' => '123e4567-e89b-12d3-a456-426614174000',
                        'vector' => [0.1, 0.2, 0.3],
                        'payload' => ['foo' => 'bar'],
                    ],
                ],
            ]);
        }, 'http://127.0.0.1:6333');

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
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'status' => 'ok',
                'result' => [],
            ]),
        ], 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $this->assertNull($store->find('123e4567-e89b-12d3-a456-426614174000'));
    }

    public function testStoreReturnsNullWhenFindingAnIdThatIsNotAPointId()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'status' => ['error' => 'Format error in JSON body: value not-a-uuid is not a valid point ID, valid values are either an unsigned integer or a UUID at line 1 column 22'],
                'time' => 0.0,
            ], [
                'http_code' => 400,
            ]),
        ], 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $this->assertNull($store->find('not-a-uuid'));
    }

    public function testStoreCannotFindOnBadRequest()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'status' => ['error' => 'Bad request: something else went wrong'],
                'time' => 0.0,
            ], [
                'http_code' => 400,
            ]),
        ], 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 400 returned for "http://127.0.0.1:6333/collections/test/points"');
        $store->find('123e4567-e89b-12d3-a456-426614174000');
    }

    public function testStoreCannotFindOnInvalidResponse()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse([], [
                'http_code' => 404,
            ]),
        ], 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 404 returned for "http://127.0.0.1:6333/collections/test/points"');
        $store->find('123e4567-e89b-12d3-a456-426614174000');
    }

    public function testStoreCanQuerySimilarDocuments()
    {
        $httpClient = new MockHttpClient([
            function (string $method, string $url, array $options): JsonMockResponse {
                $this->assertSame('http://127.0.0.1:6333/collections/test/points/query', $url);
                $this->assertSame([
                    'query' => '123e4567-e89b-12d3-a456-426614174000',
                    'with_payload' => true,
                    'with_vector' => true,
                    'limit' => 1,
                    'offset' => 1,
                ], json_decode($options['body'], true, 512, \JSON_THROW_ON_ERROR));

                return new JsonMockResponse([
                    'result' => [
                        'points' => [
                            [
                                'id' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479',
                                'vector' => [0.2, 0.1, 0.3],
                                'payload' => [],
                                'score' => 0.9,
                            ],
                        ],
                    ],
                ]);
            },
        ], 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $documents = iterator_to_array($store->query(new SimilarQuery('123e4567-e89b-12d3-a456-426614174000'), ['limit' => 1, 'offset' => 1]), false);

        $this->assertSame(1, $httpClient->getRequestsCount());
        $this->assertCount(1, $documents);
        $this->assertSame('f47ac10b-58cc-4372-a567-0e02b2c3d479', $documents[0]->getId());
    }

    #[TestWith([404, 'Not found: No point with id 123e4567-e89b-12d3-a456-426614174000 found'])]
    #[TestWith([400, 'Format error in JSON body: Expected some form of vector, id, or a type of query at line 1 column 22'])]
    public function testStoreFindsNoSimilarDocumentsToAnUnknownDocument(int $statusCode, string $error)
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(['status' => ['error' => $error]], ['http_code' => $statusCode]), 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $this->assertSame([], iterator_to_array($store->query(new SimilarQuery('123e4567-e89b-12d3-a456-426614174000')), false));
    }

    public function testSimilarQueryThrowsWhenTheCollectionDoesNotExist()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(['status' => ['error' => 'Not found: Collection `test` doesn\'t exist!']], ['http_code' => 404]), 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);

        iterator_to_array($store->query(new SimilarQuery('123e4567-e89b-12d3-a456-426614174000')), false);
    }

    #[TestWith(['5', 5])]
    #[TestWith(['05', '05'])]
    #[TestWith(['18446744073709551615', '18446744073709551615'])]
    public function testStoreSendsIntegerIdsAsIntegers(string $id, int|string $expectedId)
    {
        $bodies = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies): JsonMockResponse {
            $bodies[] = json_decode($options['body'], true, 512, \JSON_THROW_ON_ERROR);

            return new JsonMockResponse(['result' => str_ends_with($url, '/query') ? ['points' => []] : []]);
        }, 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');
        $store->find($id);
        iterator_to_array($store->query(new SimilarQuery($id)), false);

        $this->assertSame([$expectedId], $bodies[0]['ids']);
        $this->assertSame($expectedId, $bodies[1]['query']);
    }

    public function testStoreSupportsVectorQuery()
    {
        $store = StoreFactory::create('test', 'http://127.0.0.1:6333', 'test', new MockHttpClient());
        $this->assertTrue($store->supports(VectorQuery::class));
        $this->assertTrue($store->supports(SimilarQuery::class));
    }

    public function testStoreDoesNotSupportTextQuery()
    {
        $store = StoreFactory::create('test', 'http://127.0.0.1:6333', 'test', new MockHttpClient());
        $this->assertFalse($store->supports(TextQuery::class));
    }

    public function testStoreDoesNotSupportHybridQuery()
    {
        $store = StoreFactory::create('test', 'http://127.0.0.1:6333', 'test', new MockHttpClient());
        $this->assertFalse($store->supports(HybridQuery::class));
    }

    public function testCountReturnsDocumentCount()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('http://127.0.0.1:6333/collections/test/points/count', $url);
            $this->assertSame(['exact' => true], json_decode($options['body'], true, 512, \JSON_THROW_ON_ERROR));

            return new JsonMockResponse([
                'status' => 'ok',
                'result' => [
                    'count' => 42,
                ],
            ], [
                'http_code' => 200,
            ]);
        }, 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $this->assertSame(42, $store->count());
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testStoreSendsPayloadsAsObjects()
    {
        $body = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$body): JsonMockResponse {
            $body = $options['body'];

            return new JsonMockResponse(['result' => ['status' => 'completed']]);
        }, 'http://127.0.0.1:6333');

        (new Store($httpClient, 'test'))->add([
            new VectorDocument('f15f7662-5a00-42d9-852f-8f2070183967', new Vector([0.1, 0.2, 0.3])),
            new VectorDocument('2c0a4d1e-6f0b-4b8e-9a53-0d6d0c1f7a11', new Vector([0.4, 0.5, 0.6]), new Metadata(['foo' => 'bar'])),
        ]);

        $this->assertStringContainsString('"payload":{}', $body);
        $this->assertStringContainsString('"payload":{"foo":"bar"}', $body);
    }

    #[TestWith([''])]
    #[TestWith(['<html><body>Not the store</body></html>'])]
    public function testFindKeepsTheStatusOfAnErrorWithoutJsonBody(string $body)
    {
        $httpClient = new MockHttpClient(new MockResponse($body, ['http_code' => 400]), 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 400 returned for "http://127.0.0.1:6333/collections/test/points"');
        $this->expectExceptionCode(400);
        $store->find('123e4567-e89b-12d3-a456-426614174000');
    }

    #[TestWith([''])]
    #[TestWith(['<html><body>Not the store</body></html>'])]
    public function testSimilarQueryKeepsTheStatusOfAnErrorWithoutJsonBody(string $body)
    {
        $httpClient = new MockHttpClient(new MockResponse($body, ['http_code' => 404]), 'http://127.0.0.1:6333');

        $store = new Store($httpClient, 'test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 404 returned for "http://127.0.0.1:6333/collections/test/points/query"');
        $this->expectExceptionCode(404);
        iterator_to_array($store->query(new SimilarQuery('123e4567-e89b-12d3-a456-426614174000')), false);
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
