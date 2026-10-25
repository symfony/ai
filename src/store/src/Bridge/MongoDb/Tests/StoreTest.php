<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\MongoDb\Tests;

use MongoDB\Client;
use MongoDB\Collection;
use MongoDB\Driver\CursorInterface;
use MongoDB\Driver\Exception\CommandException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Vector\NullVector;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Bridge\MongoDb\Metric;
use Symfony\AI\Store\Bridge\MongoDb\Store;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Query\HybridQuery;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\TextQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\Component\Uid\Uuid;

#[RequiresPhpExtension('mongodb')]
final class StoreTest extends TestCase
{
    public function testAddSingleDocument()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $uuid = Uuid::v4();
        $expectedId = $uuid->toString();

        $collection->expects($this->once())
            ->method('replaceOne')
            ->with(
                ['_id' => $expectedId],
                [
                    'metadata' => ['title' => 'Test Document'],
                    'vector' => [0.1, 0.2, 0.3],
                ],
                ['upsert' => true],
            );

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $document = new VectorDocument($uuid, new Vector([0.1, 0.2, 0.3]), new Metadata(['title' => 'Test Document']));
        $store->add($document);
    }

    public function testAddMultipleDocuments()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->exactly(2))
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $uuid1 = Uuid::v4();
        $uuid2 = Uuid::v4();

        $collection->expects($this->exactly(2))
            ->method('replaceOne');

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $document1 = new VectorDocument($uuid1, new Vector([0.1, 0.2, 0.3]));
        $document2 = new VectorDocument($uuid2, new Vector([0.4, 0.5, 0.6]), new Metadata(['title' => 'Test']));

        $store->add([$document1, $document2]);
    }

    public function testAddWithBulkWrite()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $uuid1 = Uuid::v4();
        $uuid2 = Uuid::v4();

        $collection->expects($this->once())
            ->method('bulkWrite')
            ->with([
                [
                    'replaceOne' => [
                        ['_id' => $uuid1->toString()],
                        [
                            'vector' => [0.1, 0.2, 0.3],
                        ],
                        ['upsert' => true],
                    ],
                ],
                [
                    'replaceOne' => [
                        ['_id' => $uuid2->toString()],
                        [
                            'metadata' => ['title' => 'Test'],
                            'vector' => [0.4, 0.5, 0.6],
                        ],
                        ['upsert' => true],
                    ],
                ],
            ]);

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
            'vector',
            true,
        );

        $document1 = new VectorDocument($uuid1, new Vector([0.1, 0.2, 0.3]));
        $document2 = new VectorDocument($uuid2, new Vector([0.4, 0.5, 0.6]), new Metadata(['title' => 'Test']));

        $store->add([$document1, $document2]);
    }

    public function testQueryDoesNotSendHttpOptionsToTheServer()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);
        $client->method('getCollection')->willReturn($collection);

        $cursor = $this->createMock(CursorInterface::class);
        $cursor->method('valid')->willReturn(false);

        $pipeline = [];
        $collection->expects($this->once())
            ->method('aggregate')
            ->willReturnCallback(static function (array $stages) use (&$pipeline, $cursor): CursorInterface {
                $pipeline = $stages;

                return $cursor;
            });

        $store = new Store($client, 'test-db', 'test-collection', 'test-index');

        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), ['http_options' => ['timeout' => 7.0]]));

        $this->assertArrayNotHasKey('http_options', $pipeline[0]['$vectorSearch']);
    }

    public function testQueryReturnsDocuments()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $uuid1 = Uuid::v4();
        $uuid2 = Uuid::v4();

        $results = [
            [
                '_id' => $uuid1->toString(),
                'vector' => [0.1, 0.2, 0.3],
                'metadata' => ['title' => 'First Document'],
                'score' => 0.95,
            ],
            [
                '_id' => $uuid2->toString(),
                'vector' => [0.4, 0.5, 0.6],
                'metadata' => ['title' => 'Second Document'],
                'score' => 0.85,
            ],
        ];

        $cursor = $this->createMock(CursorInterface::class);
        $cursor->method('rewind'); // void return type
        $cursor->method('valid')->willReturnOnConsecutiveCalls(true, true, false);
        $cursor->method('current')->willReturnOnConsecutiveCalls($results[0], $results[1]);
        $cursor->method('next'); // void return type
        $cursor->method('key')->willReturnOnConsecutiveCalls(0, 1);

        $collection->expects($this->once())
            ->method('aggregate')
            ->with(
                [
                    [
                        '$vectorSearch' => [
                            'index' => 'test-index',
                            'path' => 'vector',
                            'queryVector' => [0.1, 0.2, 0.3],
                            'numCandidates' => 200,
                            'limit' => 5,
                        ],
                    ],
                    [
                        '$addFields' => [
                            'score' => ['$meta' => 'vectorSearchScore'],
                        ],
                    ],
                ],
                ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']],
            )
            ->willReturn($cursor);

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $documents = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertCount(2, $documents);
        $this->assertInstanceOf(VectorDocument::class, $documents[0]);
        $this->assertInstanceOf(VectorDocument::class, $documents[1]);
        $this->assertEquals($uuid1->toString(), $documents[0]->getId());
        $this->assertEquals($uuid2->toString(), $documents[1]->getId());
        $this->assertSame(0.95, $documents[0]->getScore());
        $this->assertSame(0.85, $documents[1]->getScore());
        $this->assertSame('First Document', $documents[0]->getMetadata()['title']);
        $this->assertSame('Second Document', $documents[1]->getMetadata()['title']);
    }

    public function testQueryWithMinScore()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('aggregate')
            ->with(
                [
                    [
                        '$vectorSearch' => [
                            'index' => 'test-index',
                            'path' => 'vector',
                            'queryVector' => [0.1, 0.2, 0.3],
                            'numCandidates' => 200,
                            'limit' => 5,
                        ],
                    ],
                    [
                        '$addFields' => [
                            'score' => ['$meta' => 'vectorSearchScore'],
                        ],
                    ],
                    [
                        '$match' => [
                            'score' => ['$gte' => 0.8],
                        ],
                    ],
                ],
                ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']],
            )
            ->willReturnCallback(function () {
                $cursor = $this->createMock(CursorInterface::class);
                $cursor->method('rewind'); // void return type
                $cursor->method('valid')->willReturn(false);

                return $cursor;
            });

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $documents = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), ['minScore' => 0.8]));

        $this->assertCount(0, $documents);
    }

    public function testQueryRaisesTheCandidatesWithTheLimit()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('aggregate')
            ->with(
                [
                    [
                        '$vectorSearch' => [
                            'index' => 'test-index',
                            'path' => 'vector',
                            'queryVector' => [0.1, 0.2, 0.3],
                            'numCandidates' => 300,
                            'limit' => 150,
                        ],
                    ],
                    [
                        '$addFields' => [
                            'score' => ['$meta' => 'vectorSearchScore'],
                        ],
                    ],
                ],
                ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']],
            )
            ->willReturnCallback(function () {
                $cursor = $this->createMock(CursorInterface::class);
                $cursor->method('rewind'); // void return type
                $cursor->method('valid')->willReturn(false);

                return $cursor;
            });

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $documents = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), ['limit' => 150]));

        $this->assertCount(0, $documents);
    }

    public function testQueryWithOptions()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('aggregate')
            ->with(
                [
                    [
                        '$vectorSearch' => [
                            'index' => 'test-index',
                            'path' => 'vector',
                            'queryVector' => [0.1, 0.2, 0.3],
                            'numCandidates' => 500,
                            'limit' => 10,
                            'filter' => ['category' => 'test'],
                        ],
                    ],
                    [
                        '$addFields' => [
                            'score' => ['$meta' => 'vectorSearchScore'],
                        ],
                    ],
                ],
                ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']],
            )
            ->willReturnCallback(function () {
                $cursor = $this->createMock(CursorInterface::class);
                $cursor->method('rewind'); // void return type
                $cursor->method('valid')->willReturn(false);

                return $cursor;
            });

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $documents = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), [
            'limit' => 10,
            'numCandidates' => 500,
            'filter' => ['category' => 'test'],
        ]));

        $this->assertCount(0, $documents);
    }

    public function testInitializeCreatesIndex()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('createSearchIndex')
            ->with(
                [
                    'fields' => [
                        [
                            'numDimensions' => 1536,
                            'path' => 'vector',
                            'similarity' => 'euclidean',
                            'type' => 'vector',
                        ],
                    ],
                ],
                [
                    'name' => 'test-index',
                    'type' => 'vectorSearch',
                ],
            );

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $store->setup();
    }

    public function testInitializeWithOptions()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('createSearchIndex')
            ->with(
                [
                    'fields' => [
                        [
                            'numDimensions' => 1536,
                            'path' => 'vector',
                            'similarity' => 'euclidean',
                            'type' => 'vector',
                        ],
                        [
                            'path' => 'title',
                            'type' => 'string',
                        ],
                    ],
                ],
                [
                    'name' => 'test-index',
                    'type' => 'vectorSearch',
                ],
            );

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
            'vector',
            false,
            new NullLogger(),
            1536,
            Metric::Euclidean,
            [
                [
                    'path' => 'title',
                    'type' => 'string',
                ],
            ],
        );

        $store->setup();
    }

    #[DataProvider('provideMetrics')]
    public function testInitializeCreatesIndexWithStoreMetric(Metric $metric, string $expectedSimilarity)
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('createSearchIndex')
            ->with(
                [
                    'fields' => [
                        [
                            'numDimensions' => 768,
                            'path' => 'vector',
                            'similarity' => $expectedSimilarity,
                            'type' => 'vector',
                        ],
                    ],
                ],
                [
                    'name' => 'test-index',
                    'type' => 'vectorSearch',
                ],
            );

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
            'vector',
            false,
            new NullLogger(),
            768,
            $metric,
        );

        $store->setup();
    }

    /**
     * @return iterable<string, array{Metric, string}>
     */
    public static function provideMetrics(): iterable
    {
        yield 'euclidean' => [Metric::Euclidean, 'euclidean'];
        yield 'cosine' => [Metric::Cosine, 'cosine'];
        yield 'dot product' => [Metric::DotProduct, 'dotProduct'];
    }

    public function testInitializeRejectsFieldOnVectorPath()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->method('getCollection')->willReturn($collection);
        $collection->expects($this->never())->method('createSearchIndex');

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
            'embedding',
            false,
            new NullLogger(),
            1536,
            Metric::Euclidean,
            [
                [
                    'numDimensions' => 1536,
                    'path' => 'embedding',
                    'similarity' => 'cosine',
                    'type' => 'vector',
                ],
            ],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The index fields cannot define the vector field "embedding"');

        $store->setup();
    }

    public function testInitializeWithInvalidOptions()
    {
        $client = $this->createMock(Client::class);

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->setup(['fields' => []]);
    }

    public function testInitializeHandlesCommandException()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);
        $logger = $this->createMock(NullLogger::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $exception = new CommandException('Index already exists');
        $collection->expects($this->once())
            ->method('createSearchIndex')
            ->willThrowException($exception);

        $logger->expects($this->once())
            ->method('warning')
            ->with('Index already exists');

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
            'vector',
            false,
            $logger,
        );

        $store->setup();
    }

    public function testItCanDropCollection()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('drop');

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $store->drop();
    }

    public function testQueryWithCustomVectorFieldName()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $uuid = Uuid::v4();

        $results = [
            [
                '_id' => $uuid->toString(),
                'custom_embeddings' => [0.1, 0.2, 0.3],
                'metadata' => ['title' => 'Document'],
                'score' => 0.95,
            ],
        ];

        $collection->expects($this->once())
            ->method('aggregate')
            ->with(
                [
                    [
                        '$vectorSearch' => [
                            'index' => 'test-index',
                            'path' => 'custom_embeddings',
                            'queryVector' => [0.1, 0.2, 0.3],
                            'numCandidates' => 200,
                            'limit' => 5,
                        ],
                    ],
                    [
                        '$addFields' => [
                            'score' => ['$meta' => 'vectorSearchScore'],
                        ],
                    ],
                ],
                ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']],
            )
            ->willReturnCallback(function () use ($results) {
                $cursor = $this->createMock(CursorInterface::class);
                $cursor->method('rewind'); // void return type
                $cursor->method('valid')->willReturnOnConsecutiveCalls(true, false);
                $cursor->method('current')->willReturn($results[0]);
                $cursor->method('next'); // void return type
                $cursor->method('key')->willReturn(0);

                return $cursor;
            });

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
            'custom_embeddings',
        );

        $documents = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertCount(1, $documents);
        $this->assertSame([0.1, 0.2, 0.3], $documents[0]->getVector()->getData());
    }

    public function testStoreSupportsVectorQuery()
    {
        $client = $this->createMock(Client::class);
        $store = new Store($client, 'test_db', 'test_collection', 'test_index');
        $this->assertTrue($store->supports(VectorQuery::class));
        $this->assertTrue($store->supports(SimilarQuery::class));
    }

    public function testStoreDoesNotSupportTextQuery()
    {
        $client = $this->createMock(Client::class);
        $store = new Store($client, 'test_db', 'test_collection', 'test_index');
        $this->assertFalse($store->supports(TextQuery::class));
    }

    public function testStoreDoesNotSupportHybridQuery()
    {
        $client = $this->createMock(Client::class);
        $store = new Store($client, 'test_db', 'test_collection', 'test_index');
        $this->assertFalse($store->supports(HybridQuery::class));
    }

    public function testCountReturnsDocumentCount()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('countDocuments')
            ->willReturn(42);

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $this->assertSame(42, $store->count());
    }

    public function testRemoveSingleDocument()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $uuid = Uuid::v4();

        $collection->expects($this->once())
            ->method('deleteOne')
            ->with(['_id' => $uuid->toString()]);

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $store->remove($uuid->toString());
    }

    public function testRemoveRejectsOptions()
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('getCollection');

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->remove('id', ['foo' => 'bar']);
    }

    public function testClearRejectsOptions()
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('getCollection');

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->clear(['foo' => 'bar']);
    }

    public function testRemoveMultipleDocuments()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->exactly(2))
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $uuid1 = Uuid::v4();
        $uuid2 = Uuid::v4();

        $collection->expects($this->exactly(2))
            ->method('deleteOne');

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $store->remove([$uuid1->toString(), $uuid2->toString()]);
    }

    public function testRemoveWithBulkWrite()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $uuid1 = Uuid::v4();
        $uuid2 = Uuid::v4();

        $collection->expects($this->once())
            ->method('bulkWrite')
            ->with([
                [
                    'deleteOne' => [
                        ['_id' => $uuid1->toString()],
                    ],
                ],
                [
                    'deleteOne' => [
                        ['_id' => $uuid2->toString()],
                    ],
                ],
            ]);

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
            'vector',
            true,
        );

        $store->remove([$uuid1->toString(), $uuid2->toString()]);
    }

    public function testRemoveWithEmptyArray()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->never())
            ->method('getCollection');

        $collection->expects($this->never())
            ->method('deleteOne');

        $collection->expects($this->never())
            ->method('bulkWrite');

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $store->remove([]);
    }

    public function testClear()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('deleteMany')
            ->with([]);

        $collection->expects($this->never())
            ->method('drop');

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $store->clear();
    }

    public function testFindReturnsTheDocumentWithItsVector()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('findOne')
            ->with(
                ['_id' => '123e4567-e89b-12d3-a456-426614174000'],
                ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']],
            )
            ->willReturn([
                '_id' => '123e4567-e89b-12d3-a456-426614174000',
                'vector' => [0.1, 0.2, 0.3],
                'metadata' => ['title' => 'First Document'],
            ]);

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $document = $store->find('123e4567-e89b-12d3-a456-426614174000');

        $this->assertNotNull($document);
        $this->assertSame('123e4567-e89b-12d3-a456-426614174000', $document->getId());
        $this->assertSame([0.1, 0.2, 0.3], $document->getVector()->getData());
        $this->assertSame(['title' => 'First Document'], $document->getMetadata()->getArrayCopy());
        $this->assertNull($document->getScore());
    }

    public function testFindReturnsNullForAnUnknownId()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('findOne')
            ->willReturn(null);

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $this->assertNull($store->find('unknown'));
    }

    public function testFindReturnsADocumentWithoutVector()
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('findOne')->willReturn(['_id' => 'without-vector', 'metadata' => []]);
        $collection->expects($this->never())->method('aggregate');
        $client = $this->createMock(Client::class);
        $client->method('getCollection')->willReturn($collection);

        $store = new Store($client, 'test-db', 'test-collection', 'test-index');

        $this->assertInstanceOf(NullVector::class, $store->find('without-vector')?->getVector());
        $this->assertSame([], iterator_to_array($store->query(new SimilarQuery('without-vector')), false));
    }

    public function testSimilarQueryLeavesTheDocumentOut()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->exactly(2))
            ->method('getCollection')
            ->with('test-db', 'test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('findOne')
            ->willReturn(['_id' => 'first', 'vector' => [0.1, 0.2, 0.3], 'metadata' => []]);

        $results = [
            ['_id' => 'first', 'vector' => [0.1, 0.2, 0.3], 'metadata' => [], 'score' => 1.0],
            ['_id' => 'second', 'vector' => [0.1, 0.2, 0.4], 'metadata' => [], 'score' => 0.99],
            ['_id' => 'third', 'vector' => [0.1, 0.3, 0.4], 'metadata' => [], 'score' => 0.98],
        ];

        $cursor = $this->createMock(CursorInterface::class);
        $cursor->method('rewind'); // void return type
        $cursor->method('valid')->willReturnOnConsecutiveCalls(true, true, true, false);
        $cursor->method('current')->willReturnOnConsecutiveCalls(...$results);
        $cursor->method('next'); // void return type
        $cursor->method('key')->willReturnOnConsecutiveCalls(0, 1, 2);

        $collection->expects($this->once())
            ->method('aggregate')
            ->with(
                [
                    [
                        '$vectorSearch' => [
                            'index' => 'test-index',
                            'path' => 'vector',
                            'queryVector' => [0.1, 0.2, 0.3],
                            'numCandidates' => 3,
                            'limit' => 3,
                        ],
                    ],
                    [
                        '$addFields' => [
                            'score' => ['$meta' => 'vectorSearchScore'],
                        ],
                    ],
                ],
                ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']],
            )
            ->willReturn($cursor);

        $store = new Store(
            $client,
            'test-db',
            'test-collection',
            'test-index',
        );

        $ids = [];
        foreach ($store->query(new SimilarQuery('first'), ['limit' => 2, 'numCandidates' => 2]) as $document) {
            $ids[] = $document->getId();
        }

        $this->assertSame(['second', 'third'], $ids);
    }
}
