<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Redis\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Bridge\Redis\Metric;
use Symfony\AI\Store\Bridge\Redis\Store;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\RuntimeException;
use Symfony\AI\Store\Query\HybridQuery;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\TextQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\Component\Uid\Uuid;

final class StoreTest extends TestCase
{
    public function testAddSingleDocument()
    {
        $redis = $this->createMock(\Redis::class);
        $pipeline = $this->createMock(\Redis::class);

        $store = new Store($redis, 'test_index', 'vector:');

        $redis->expects($this->once())
            ->method('multi')
            ->with(\Redis::PIPELINE)
            ->willReturn($pipeline);

        $uuid = Uuid::v4()->toString();
        $expectedKey = 'vector:'.$uuid;
        $expectedData = [
            'id' => $uuid,
            'metadata' => ['title' => 'Test Document'],
            'embedding' => [0.1, 0.2, 0.3],
        ];

        $pipeline->expects($this->once())
            ->method('rawCommand')
            ->with('JSON.SET', $expectedKey, '$', json_encode($expectedData, \JSON_THROW_ON_ERROR));

        $pipeline->expects($this->once())
            ->method('exec');

        $document = new VectorDocument($uuid, new Vector([0.1, 0.2, 0.3]), new Metadata(['title' => 'Test Document']));
        $store->add($document);
    }

    public function testRemoveRejectsOptions()
    {
        $redis = $this->createMock(\Redis::class);
        $redis->expects($this->never())->method('del');

        $store = new Store($redis, 'test_index', 'vector:');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->remove('id', ['foo' => 'bar']);
    }

    public function testClearRejectsOptions()
    {
        $redis = $this->createMock(\Redis::class);
        $redis->expects($this->never())->method('unlink');

        $store = new Store($redis, 'test_index', 'vector:');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->clear(['foo' => 'bar']);
    }

    public function testAddMultipleDocuments()
    {
        $redis = $this->createMock(\Redis::class);
        $pipeline = $this->createMock(\Redis::class);

        $store = new Store($redis, 'test_index', 'vector:');

        $redis->expects($this->once())
            ->method('multi')
            ->with(\Redis::PIPELINE)
            ->willReturn($pipeline);

        $uuid1 = Uuid::v4();
        $uuid2 = Uuid::v4();

        $pipeline->expects($this->exactly(2))
            ->method('rawCommand')
            ->willReturnCallback(function (string $command, string $key, string $path, string $data): void {
                static $callCount = 0;
                ++$callCount;

                $this->assertSame('JSON.SET', $command);
                $this->assertSame('$', $path);

                $decodedData = json_decode($data, true);
                if (1 === $callCount) {
                    $this->assertSame([], $decodedData['metadata']);
                    $this->assertSame([0.1, 0.2, 0.3], $decodedData['embedding']);
                } else {
                    $this->assertSame(['title' => 'Second'], $decodedData['metadata']);
                    $this->assertSame([0.4, 0.5, 0.6], $decodedData['embedding']);
                }
            });

        $pipeline->expects($this->once())
            ->method('exec');

        $document1 = new VectorDocument($uuid1, new Vector([0.1, 0.2, 0.3]));
        $document2 = new VectorDocument($uuid2, new Vector([0.4, 0.5, 0.6]), new Metadata(['title' => 'Second']));

        $store->add([$document1, $document2]);
    }

    public function testQueryWithoutMaxScore()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $uuid = Uuid::v4()->toString();

        $redis->expects($this->once())
            ->method('rawCommand')
            ->with(
                'FT.SEARCH',
                'test_index',
                '(*) => [KNN 5 @embedding $query_vector AS vector_score]',
                'PARAMS', 2, 'query_vector', $this->isType('string'),
                'RETURN', 4, '$.id', '$.metadata', '$.embedding', 'vector_score',
                'SORTBY', 'vector_score', 'ASC',
                'LIMIT', 0, 5,
                'DIALECT', 2
            )
            ->willReturn([
                1, // number of results
                'vector:'.$uuid, // document key
                [
                    '$.id', $uuid,
                    '$.metadata', json_encode(['title' => 'Test Document']),
                    '$.embedding', json_encode([0.1, 0.2, 0.3]),
                    'vector_score', '0.95',
                ],
            ]);

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertCount(1, $results);
        $this->assertInstanceOf(VectorDocument::class, $results[0]);
        $this->assertEquals($uuid, $results[0]->getId());
        $this->assertSame(0.95, $results[0]->getScore());
        $this->assertSame(['title' => 'Test Document'], $results[0]->getMetadata()->getArrayCopy());
    }

    public function testQueryChangedDistanceMethodWithoutMaxScore()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:', Metric::L2, 1024, 'HNSW');

        $uuid = Uuid::v4()->toString();

        $redis->expects($this->once())
            ->method('rawCommand')
            ->with(
                'FT.SEARCH',
                'test_index',
                '(*) => [KNN 5 @embedding $query_vector AS vector_score]',
                'PARAMS', 2, 'query_vector', $this->isType('string'),
                'RETURN', 4, '$.id', '$.metadata', '$.embedding', 'vector_score',
                'SORTBY', 'vector_score', 'ASC',
                'LIMIT', 0, 5,
                'DIALECT', 2
            )
            ->willReturn([
                1,
                'vector:'.$uuid,
                [
                    '$.id', $uuid,
                    '$.metadata', json_encode(['title' => 'Test Document']),
                    '$.embedding', json_encode([0.1, 0.2, 0.3]),
                    'vector_score', '0.95',
                ],
            ]);

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertCount(1, $results);
        $this->assertInstanceOf(VectorDocument::class, $results[0]);
        $this->assertEquals($uuid, $results[0]->getId());
        $this->assertSame(0.95, $results[0]->getScore());
        $this->assertSame(['title' => 'Test Document'], $results[0]->getMetadata()->getArrayCopy());
    }

    public function testQueryWithMaxScore()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $redis->expects($this->once())
            ->method('rawCommand')
            ->willReturn([
                1,
                'vector:some-uuid',
                [
                    '$.id', 'some-uuid',
                    '$.metadata', json_encode(['title' => 'Test Document']),
                    '$.embedding', json_encode([0.1, 0.2, 0.3]),
                    'vector_score', '0.95', // Score higher than maxScore, should be filtered
                ],
            ]);

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), ['maxScore' => 0.8]));

        $this->assertCount(0, $results); // Should be filtered out due to maxScore
    }

    public function testQueryReturnsAllResults()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $redis->expects($this->once())
            ->method('rawCommand')
            ->willReturn([
                3,
                'vector:first',
                [
                    '$.id', 'first',
                    '$.metadata', json_encode(['title' => 'First']),
                    '$.embedding', json_encode([0.1, 0.2, 0.3]),
                    'vector_score', '0.1',
                ],
                'vector:second',
                [
                    '$.id', 'second',
                    '$.metadata', json_encode(['title' => 'Second']),
                    '$.embedding', json_encode([0.2, 0.2, 0.3]),
                    'vector_score', '0.2',
                ],
                'vector:third',
                [
                    '$.id', 'third',
                    '$.metadata', json_encode(['title' => 'Third']),
                    '$.embedding', json_encode([0.3, 0.2, 0.3]),
                    'vector_score', '0.3',
                ],
            ]);

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertSame(['first', 'second', 'third'], \array_map(static fn (VectorDocumentInterface $document) => $document->getId(), $results));
        $this->assertSame([0.1, 0.2, 0.3], \array_map(static fn (VectorDocumentInterface $document) => $document->getScore(), $results));
    }

    public function testQueryWithCustomLimit()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $redis->expects($this->once())
            ->method('rawCommand')
            ->with(
                'FT.SEARCH',
                'test_index',
                '(*) => [KNN 10 @embedding $query_vector AS vector_score]',
                'PARAMS', 2, 'query_vector', $this->isType('string'),
                'RETURN', 4, '$.id', '$.metadata', '$.embedding', 'vector_score',
                'SORTBY', 'vector_score', 'ASC',
                'LIMIT', 0, 10,
                'DIALECT', 2
            )
            ->willReturn([0]); // No results

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.7, 0.8, 0.9])), ['limit' => 10]));

        $this->assertCount(0, $results);
    }

    public function testQueryWithCustomWhereExpression()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $redis->expects($this->once())
            ->method('rawCommand')
            ->with(
                'FT.SEARCH',
                'test_index',
                '(@metadata_category:products) => [KNN 5 @embedding $query_vector AS vector_score]',
                'PARAMS', 2, 'query_vector', $this->isType('string'),
                'RETURN', 4, '$.id', '$.metadata', '$.embedding', 'vector_score',
                'SORTBY', 'vector_score', 'ASC',
                'LIMIT', 0, 5,
                'DIALECT', 2
            )
            ->willReturn([0]); // No results

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), ['where' => '@metadata_category:products']));

        $this->assertCount(0, $results);
    }

    public function testQueryWithCustomWhereExpressionAndMaxScore()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $redis->expects($this->once())
            ->method('rawCommand')
            ->with(
                'FT.SEARCH',
                'test_index',
                '(@metadata_active:true) => [KNN 5 @embedding $query_vector AS vector_score]',
                'PARAMS', 2, 'query_vector', $this->isType('string'),
                'RETURN', 4, '$.id', '$.metadata', '$.embedding', 'vector_score',
                'SORTBY', 'vector_score', 'ASC',
                'LIMIT', 0, 5,
                'DIALECT', 2
            )
            ->willReturn([
                1,
                'vector:some-uuid',
                [
                    '$.id', 'some-uuid',
                    '$.metadata', json_encode(['active' => true]),
                    '$.embedding', json_encode([0.1, 0.2, 0.3]),
                    'vector_score', '0.95', // Higher than maxScore
                ],
            ]);

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), [
            'where' => '@metadata_active:true',
            'maxScore' => 0.8,
        ]));

        $this->assertCount(0, $results);
    }

    public function testQueryWithNullMetadata()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $uuid = Uuid::v4();

        $redis->expects($this->once())
            ->method('rawCommand')
            ->willReturn([
                1,
                'vector:'.$uuid->toRfc4122(),
                [
                    '$.id', $uuid->toRfc4122(),
                    '$.metadata', null, // Null metadata
                    '$.embedding', json_encode([0.1, 0.2, 0.3]),
                    'vector_score', '0.85',
                ],
            ]);

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertCount(1, $results);
        $this->assertSame([], $results[0]->getMetadata()->getArrayCopy());
    }

    public function testQueryFailureThrowsRuntimeException()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $redis->expects($this->once())
            ->method('rawCommand')
            ->willThrowException(new \RedisException('Search failed'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to execute query: "Search failed".');

        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));
    }

    public function testInitialize()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $redis->expects($this->once())
            ->method('rawCommand')
            ->with(
                'FT.CREATE', 'test_index', 'ON', 'JSON',
                'PREFIX', '1', 'vector:',
                'SCHEMA',
                '$.id', 'AS', 'id', 'TEXT',
                '$.embedding', 'AS', 'embedding', 'VECTOR', 'FLAT', '6', 'TYPE', 'FLOAT32', 'DIM', 1536, 'DISTANCE_METRIC', 'COSINE'
            );

        $store->setup();
    }

    public function testInitializeWithCustomDimensions()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:', Metric::Cosine, 768);

        $redis->expects($this->once())
            ->method('rawCommand')
            ->with(
                'FT.CREATE', 'test_index', 'ON', 'JSON',
                'PREFIX', '1', 'vector:',
                'SCHEMA',
                '$.id', 'AS', 'id', 'TEXT',
                '$.embedding', 'AS', 'embedding', 'VECTOR', 'FLAT', '6', 'TYPE', 'FLOAT32', 'DIM', 768, 'DISTANCE_METRIC', 'COSINE'
            );

        $store->setup();
    }

    public function testInitializeWithCustomIndexMethod()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:', Metric::L2, 1024, 'HNSW');

        $redis->expects($this->once())
            ->method('rawCommand')
            ->with(
                'FT.CREATE', 'test_index', 'ON', 'JSON',
                'PREFIX', '1', 'vector:',
                'SCHEMA',
                '$.id', 'AS', 'id', 'TEXT',
                '$.embedding', 'AS', 'embedding', 'VECTOR', 'HNSW', '6', 'TYPE', 'FLOAT32', 'DIM', 1024, 'DISTANCE_METRIC', 'L2'
            );

        $store->setup();
    }

    public function testInitializeWithExtraSchema()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:', Metric::Cosine, 1536, 'FLAT', ['$.metadata.title', 'AS', 'title', 'TEXT']);

        $redis->expects($this->once())
            ->method('rawCommand')
            ->with(
                'FT.CREATE', 'test_index', 'ON', 'JSON',
                'PREFIX', '1', 'vector:',
                'SCHEMA',
                '$.id', 'AS', 'id', 'TEXT',
                '$.embedding', 'AS', 'embedding', 'VECTOR', 'FLAT', '6', 'TYPE', 'FLOAT32', 'DIM', 1536, 'DISTANCE_METRIC', 'COSINE',
                '$.metadata.title', 'AS', 'title', 'TEXT'
            );

        $store->setup();
    }

    public function testInitializeRejectsOptions()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $redis->expects($this->never())->method('rawCommand');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->setup(['vector_size' => 768]);
    }

    public function testInitializeIndexAlreadyExists()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $redis->expects($this->once())
            ->method('rawCommand')
            ->willThrowException(new \RedisException('Index already exists'));

        // Should not throw an exception when index already exists
        $store->setup();
    }

    public function testInitializeFailureThrowsRuntimeException()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $redis->expects($this->once())
            ->method('rawCommand')
            ->willThrowException(new \RedisException('Connection failed'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to create Redis index: "Connection failed".');

        $store->setup();
    }

    public function testToRedisVectorConversion()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        // Test the private toRedisVector method indirectly through query
        $redis->expects($this->once())
            ->method('rawCommand')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                'query_vector',
                $this->callback(static function ($vectorBytes) {
                    // Vector [0.1, 0.2, 0.3] packed as 32-bit floats
                    $expected = pack('f', 0.1).pack('f', 0.2).pack('f', 0.3);

                    return $vectorBytes === $expected;
                }),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything()
            )
            ->willReturn([0]);

        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));
    }

    public function testQueryEmptyResults()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $redis->expects($this->once())
            ->method('rawCommand')
            ->willReturn([0]); // No results

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertCount(0, $results);
    }

    public function testQueryInvalidResults()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $redis->expects($this->once())
            ->method('rawCommand')
            ->willReturn(null); // Invalid results

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertCount(0, $results);
    }

    public function testQueryMissingRequiredFields()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $redis->expects($this->once())
            ->method('rawCommand')
            ->willReturn([
                1,
                'vector:some-uuid',
                [
                    '$.metadata', json_encode(['title' => 'Test Document']),
                    '$.embedding', json_encode([0.1, 0.2, 0.3]),
                    // Missing $.id and vector_score
                ],
            ]);

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertCount(0, $results); // Should skip documents without required fields
    }

    public function testClearDeletesAllKeysAndKeepsIndex()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        // the injected connection is shared, so clear() must not change any of its options
        $redis->expects($this->never())
            ->method('setOption');

        $scanCalls = 0;
        $redis->expects($this->exactly(2))
            ->method('scan')
            ->willReturnCallback(function (&$iterator, string $pattern, int $count) use (&$scanCalls): array {
                ++$scanCalls;

                $this->assertSame('vector:*', $pattern);
                $this->assertSame(1000, $count);

                if (1 === $scanCalls) {
                    $iterator = 12;

                    return ['vector:id-1', 'vector:id-2'];
                }

                $iterator = 0;

                return ['vector:id-3'];
            });

        $deletedKeys = [];
        $redis->expects($this->exactly(2))
            ->method('unlink')
            ->willReturnCallback(static function (array $keys) use (&$deletedKeys): int {
                $deletedKeys[] = $keys;

                return \count($keys);
            });

        // The index definition must survive, so no FT.DROPINDEX is issued
        $redis->expects($this->never())
            ->method('rawCommand');

        $store->clear();

        $this->assertSame([['vector:id-1', 'vector:id-2'], ['vector:id-3']], $deletedKeys);
    }

    public function testClearFailureThrowsRuntimeException()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $redis->expects($this->once())
            ->method('scan')
            ->willReturnCallback(static function (&$iterator): array {
                $iterator = 0;

                return ['vector:id-1'];
            });

        $redis->expects($this->once())
            ->method('getLastError')
            ->willReturn('Connection lost');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to clear documents from Redis: "Connection lost".');

        $store->clear();
    }

    public function testFindReturnsTheDocumentWithItsVectorAndMetadata()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $uuid = Uuid::v4()->toString();

        $redis->expects($this->once())
            ->method('rawCommand')
            ->with('JSON.GET', 'vector:'.$uuid, '$')
            ->willReturn(json_encode([[
                'id' => $uuid,
                'metadata' => ['title' => 'Test Document'],
                'embedding' => [0.1, 0.2, 0.3],
            ]]));

        $document = $store->find($uuid);

        $this->assertNotNull($document);
        $this->assertSame($uuid, $document->getId());
        $this->assertSame([0.1, 0.2, 0.3], $document->getVector()->getData());
        $this->assertSame(['title' => 'Test Document'], $document->getMetadata()->getArrayCopy());
        $this->assertNull($document->getScore());
    }

    public function testFindReturnsNullForAnUnknownId()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $uuid = Uuid::v4()->toString();

        $redis->expects($this->once())
            ->method('rawCommand')
            ->with('JSON.GET', 'vector:'.$uuid, '$')
            ->willReturn(false);

        $this->assertNull($store->find($uuid));
    }

    public function testFindFailureThrowsRuntimeException()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $redis->expects($this->once())
            ->method('rawCommand')
            ->willThrowException(new \RedisException('Existing key has wrong Redis type'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to find document in Redis: "Existing key has wrong Redis type".');

        $store->find(Uuid::v4()->toString());
    }

    public function testSimilarQueryLeavesTheDocumentOut()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test_index', 'vector:');

        $uuid = Uuid::v4()->toString();
        $similarUuid = Uuid::v4()->toString();

        $redis->expects($this->exactly(2))
            ->method('rawCommand')
            ->willReturnCallback(function (string $command, mixed ...$arguments) use ($uuid, $similarUuid): string|array {
                if ('JSON.GET' === $command) {
                    return json_encode([['id' => $uuid, 'metadata' => [], 'embedding' => [0.1, 0.2, 0.3]]]);
                }

                $this->assertSame('FT.SEARCH', $command);
                $this->assertSame('(*) => [KNN 2 @embedding $query_vector AS vector_score]', $arguments[1]);

                return [
                    2,
                    'vector:'.$uuid,
                    ['$.id', $uuid, '$.metadata', '[]', '$.embedding', '[0.1,0.2,0.3]', 'vector_score', '0'],
                    'vector:'.$similarUuid,
                    ['$.id', $similarUuid, '$.metadata', '[]', '$.embedding', '[0.1,0.2,0.4]', 'vector_score', '0.01'],
                ];
            });

        $results = iterator_to_array($store->query(new SimilarQuery($uuid), ['limit' => 1]), false);

        $this->assertCount(1, $results);
        $this->assertSame($similarUuid, $results[0]->getId());
    }

    public function testStoreSupportsVectorQuery()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test:vectors');
        $this->assertTrue($store->supports(VectorQuery::class));
        $this->assertTrue($store->supports(SimilarQuery::class));
    }

    public function testStoreDoesNotSupportTextQuery()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test:vectors');
        $this->assertFalse($store->supports(TextQuery::class));
    }

    public function testStoreDoesNotSupportHybridQuery()
    {
        $redis = $this->createMock(\Redis::class);
        $store = new Store($redis, 'test:vectors');
        $this->assertFalse($store->supports(HybridQuery::class));
    }

    public function testCountReturnsDocumentCount()
    {
        $redis = $this->createMock(\Redis::class);

        $store = new Store($redis, 'test_index');

        $redis->expects($this->once())
            ->method('rawCommand')
            ->with('FT.SEARCH', 'test_index', '*', 'LIMIT', 0, 0)
            ->willReturn([42]);

        $this->assertSame(42, $store->count());
    }

    public function testCountReturnsZeroWhenResultIsNotArray()
    {
        $redis = $this->createMock(\Redis::class);

        $store = new Store($redis, 'test_index');

        $redis->expects($this->once())
            ->method('rawCommand')
            ->with('FT.SEARCH', 'test_index', '*', 'LIMIT', 0, 0)
            ->willReturn(false);

        $this->assertSame(0, $store->count());
    }

    public function testCountThrowsRuntimeExceptionOnRedisError()
    {
        $redis = $this->createMock(\Redis::class);

        $store = new Store($redis, 'test_index');

        $redis->expects($this->once())
            ->method('rawCommand')
            ->with('FT.SEARCH', 'test_index', '*', 'LIMIT', 0, 0)
            ->willThrowException(new \RedisException('Connection refused'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to count documents in Redis: "Connection refused".');
        $store->count();
    }
}
