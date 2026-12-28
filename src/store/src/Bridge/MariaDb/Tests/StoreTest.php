<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\MariaDb\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Bridge\MariaDb\Metric;
use Symfony\AI\Store\Bridge\MariaDb\Store;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Query\HybridQuery;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\TextQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\Component\Uid\Uuid;

final class StoreTest extends TestCase
{
    public function testQueryWithMaxScore()
    {
        $pdo = $this->createMock(\PDO::class);
        $statement = $this->createMock(\PDOStatement::class);

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding');

        // Expected SQL query with max score
        $expectedQuery = <<<'SQL'
            SELECT id, VEC_ToText(`embedding`) embedding, metadata, VEC_DISTANCE_EUCLIDEAN(`embedding`, q.query_vector) AS score
            FROM embeddings_table
            JOIN (SELECT VEC_FromText(:embedding) AS query_vector) q
            WHERE VEC_DISTANCE_EUCLIDEAN(`embedding`, q.query_vector) <= :maxScore
            ORDER BY score ASC
            LIMIT 5
            SQL;

        $pdo->expects($this->once())
            ->method('prepare')
            ->with($expectedQuery)
            ->willReturn($statement);

        $uuid = Uuid::v4();
        $vectorData = [0.1, 0.2, 0.3];
        $maxScore = 0.8;

        $statement->expects($this->once())
            ->method('execute')
            ->with($this->isNull());

        $statement->expects($this->once())
            ->method('fetchAll')
            ->with(\PDO::FETCH_ASSOC)
            ->willReturn([
                [
                    'id' => $uuid->toRfc4122(),
                    'embedding' => json_encode($vectorData),
                    'metadata' => json_encode(['title' => 'Test Document']),
                    'score' => 0.85,
                ],
            ]);

        $results = iterator_to_array($store->query(new VectorQuery(new Vector($vectorData)), ['maxScore' => $maxScore]));

        $this->assertCount(1, $results);
        $this->assertInstanceOf(VectorDocument::class, $results[0]);
        $this->assertSame(0.85, $results[0]->getScore());
        $this->assertSame(['title' => 'Test Document'], $results[0]->getMetadata()->getArrayCopy());
    }

    public function testQueryWithMaxScoreZero()
    {
        $pdo = $this->createMock(\PDO::class);
        $statement = $this->createMock(\PDOStatement::class);

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding');

        // Expected SQL query with max score
        $expectedQuery = <<<'SQL'
            SELECT id, VEC_ToText(`embedding`) embedding, metadata, VEC_DISTANCE_EUCLIDEAN(`embedding`, q.query_vector) AS score
            FROM embeddings_table
            JOIN (SELECT VEC_FromText(:embedding) AS query_vector) q
            WHERE VEC_DISTANCE_EUCLIDEAN(`embedding`, q.query_vector) <= :maxScore
            ORDER BY score ASC
            LIMIT 5
            SQL;

        $pdo->expects($this->once())
            ->method('prepare')
            ->with($expectedQuery)
            ->willReturn($statement);

        $uuid = Uuid::v4();
        $vectorData = [0.1, 0.2, 0.3];
        $maxScore = 0.0;

        $statement->expects($this->once())
            ->method('execute')
            ->with($this->isNull());

        $statement->expects($this->once())
            ->method('fetchAll')
            ->with(\PDO::FETCH_ASSOC)
            ->willReturn([
                [
                    'id' => $uuid->toRfc4122(),
                    'embedding' => json_encode($vectorData),
                    'metadata' => json_encode(['title' => 'Test Document']),
                    'score' => 0.85,
                ],
            ]);

        $results = iterator_to_array($store->query(new VectorQuery(new Vector($vectorData)), ['maxScore' => $maxScore]));

        $this->assertCount(1, $results);
        $this->assertInstanceOf(VectorDocument::class, $results[0]);
        $this->assertSame(0.85, $results[0]->getScore());
        $this->assertSame(['title' => 'Test Document'], $results[0]->getMetadata()->getArrayCopy());
    }

    public function testQueryWithCosineDistance()
    {
        $pdo = $this->createMock(\PDO::class);
        $statement = $this->createMock(\PDOStatement::class);

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding', Metric::Cosine);

        $expectedQuery = <<<'SQL'
            SELECT id, VEC_ToText(`embedding`) embedding, metadata, VEC_DISTANCE_COSINE(`embedding`, q.query_vector) AS score
            FROM embeddings_table
            JOIN (SELECT VEC_FromText(:embedding) AS query_vector) q

            ORDER BY score ASC
            LIMIT 5
            SQL;

        $pdo->expects($this->once())
            ->method('prepare')
            ->with($expectedQuery)
            ->willReturn($statement);

        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));
    }

    public function testQueryWithoutMaxScore()
    {
        $pdo = $this->createMock(\PDO::class);
        $statement = $this->createMock(\PDOStatement::class);

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding');

        // Expected SQL query without maxScore
        $expectedQuery = <<<'SQL'
            SELECT id, VEC_ToText(`embedding`) embedding, metadata, VEC_DISTANCE_EUCLIDEAN(`embedding`, q.query_vector) AS score
            FROM embeddings_table
            JOIN (SELECT VEC_FromText(:embedding) AS query_vector) q

            ORDER BY score ASC
            LIMIT 5
            SQL;

        $pdo->expects($this->once())
            ->method('prepare')
            ->with($expectedQuery)
            ->willReturn($statement);

        $uuid = Uuid::v4();
        $vectorData = [0.1, 0.2, 0.3];

        $statement->expects($this->once())
            ->method('execute')
            ->with($this->isNull());

        $statement->expects($this->once())
            ->method('fetchAll')
            ->with(\PDO::FETCH_ASSOC)
            ->willReturn([
                [
                    'id' => $uuid->toRfc4122(),
                    'embedding' => json_encode($vectorData),
                    'metadata' => json_encode(['title' => 'Test Document']),
                    'score' => 0.95,
                ],
            ]);

        $results = iterator_to_array($store->query(new VectorQuery(new Vector($vectorData))));

        $this->assertCount(1, $results);
        $this->assertInstanceOf(VectorDocument::class, $results[0]);
        $this->assertSame(0.95, $results[0]->getScore());
    }

    public function testQueryWithCustomLimit()
    {
        $pdo = $this->createMock(\PDO::class);
        $statement = $this->createMock(\PDOStatement::class);

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding');

        // Expected SQL query with custom limit
        $expectedQuery = <<<'SQL'
            SELECT id, VEC_ToText(`embedding`) embedding, metadata, VEC_DISTANCE_EUCLIDEAN(`embedding`, q.query_vector) AS score
            FROM embeddings_table
            JOIN (SELECT VEC_FromText(:embedding) AS query_vector) q

            ORDER BY score ASC
            LIMIT 10
            SQL;

        $pdo->expects($this->once())
            ->method('prepare')
            ->with($expectedQuery)
            ->willReturn($statement);

        $vectorData = [0.1, 0.2, 0.3];

        $statement->expects($this->once())
            ->method('execute')
            ->with($this->isNull());

        $statement->expects($this->once())
            ->method('fetchAll')
            ->with(\PDO::FETCH_ASSOC)
            ->willReturn([]);

        $results = iterator_to_array($store->query(new VectorQuery(new Vector($vectorData)), ['limit' => 10]));

        $this->assertCount(0, $results);
    }

    public function testQueryWithCustomWhereExpression()
    {
        $pdo = $this->createMock(\PDO::class);
        $statement = $this->createMock(\PDOStatement::class);

        $store = new Store($pdo, 'embeddings_table', 'embedding_idx', 'embedding');

        $expectedQuery = <<<SQL
            SELECT id, VEC_ToText(`embedding`) embedding, metadata, VEC_DISTANCE_EUCLIDEAN(`embedding`, q.query_vector) AS score
            FROM embeddings_table
            JOIN (SELECT VEC_FromText(:embedding) AS query_vector) q
            WHERE metadata->>'category' = 'products'
            ORDER BY score
            ASC LIMIT 5
            SQL;

        $pdo->expects($this->once())
            ->method('prepare')
            ->with($this->callback(function ($sql) use ($expectedQuery) {
                $this->assertSame($this->normalizeQuery($expectedQuery), $this->normalizeQuery($sql));

                return true;
            }))
            ->willReturn($statement);

        $statement->expects($this->once())
            ->method('execute')
            ->with($this->isNull());

        $statement->expects($this->once())
            ->method('fetchAll')
            ->with(\PDO::FETCH_ASSOC)
            ->willReturn([]);

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), ['where' => 'metadata->>\'category\' = \'products\'']));

        $this->assertCount(0, $results);
    }

    public function testQueryWithCustomWhereExpressionAndMaxScore()
    {
        $pdo = $this->createMock(\PDO::class);
        $statement = $this->createMock(\PDOStatement::class);

        $store = new Store($pdo, 'embeddings_table', 'embedding_idx', 'embedding');

        $expectedQuery = <<<SQL
            SELECT id, VEC_ToText(`embedding`) embedding, metadata, VEC_DISTANCE_EUCLIDEAN(`embedding`, q.query_vector) AS score
            FROM embeddings_table
            JOIN (SELECT VEC_FromText(:embedding) AS query_vector) q
            WHERE VEC_DISTANCE_EUCLIDEAN(`embedding`, q.query_vector) <= :maxScore
                AND (metadata->>'active' = 'true')
            ORDER BY score ASC
            LIMIT 5
            SQL;

        $pdo->expects($this->once())
            ->method('prepare')
            ->with($this->callback(function ($sql) use ($expectedQuery) {
                $this->assertSame($this->normalizeQuery($expectedQuery), $this->normalizeQuery($sql));

                return true;
            }))
            ->willReturn($statement);

        $statement->expects($this->once())
            ->method('execute')
            ->with($this->isNull());

        $statement->expects($this->once())
            ->method('fetchAll')
            ->with(\PDO::FETCH_ASSOC)
            ->willReturn([]);

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), [
            'maxScore' => 0.5,
            'where' => 'metadata->>\'active\' = \'true\'',
        ]));

        $this->assertCount(0, $results);
    }

    public function testQueryWithCustomWhereExpressionAndParams()
    {
        $pdo = $this->createMock(\PDO::class);
        $statement = $this->createMock(\PDOStatement::class);

        $store = new Store($pdo, 'embeddings_table', 'embedding_idx', 'embedding');

        $expectedQuery = <<<SQL
            SELECT id, VEC_ToText(`embedding`) embedding, metadata, VEC_DISTANCE_EUCLIDEAN(`embedding`, q.query_vector) AS score
            FROM embeddings_table
            JOIN (SELECT VEC_FromText(:embedding) AS query_vector) q
            WHERE metadata->>'crawlId' = :crawlId
                AND id != :currentId
            ORDER BY score
            ASC LIMIT 5
            SQL;

        $pdo->expects($this->once())
            ->method('prepare')
            ->with($this->callback(function ($sql) use ($expectedQuery) {
                $this->assertSame($this->normalizeQuery($expectedQuery), $this->normalizeQuery($sql));

                return true;
            }))
            ->willReturn($statement);

        $crawlId = '396af6fe-0dfd-47ed-b222-3dbcced3f38e';

        $statement->expects($this->once())
            ->method('execute')
            ->with($this->isNull());

        $statement->expects($this->once())
            ->method('fetchAll')
            ->with(\PDO::FETCH_ASSOC)
            ->willReturn([
                [
                    'id' => Uuid::v4()->toRfc4122(),
                    'embedding' => '[0.4,0.5,0.6]',
                    'metadata' => json_encode(['crawlId' => $crawlId, 'url' => 'https://example.com']),
                    'score' => 0.85,
                ],
            ]);

        $results = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), [
            'where' => 'metadata->>\'crawlId\' = :crawlId AND id != :currentId',
            'params' => [
                'crawlId' => $crawlId,
                'currentId' => Uuid::v4()->toRfc4122(),
            ],
        ]));

        $this->assertCount(1, $results);
        $this->assertSame(0.85, $results[0]->getScore());
        $this->assertSame($crawlId, $results[0]->getMetadata()['crawlId']);
        $this->assertSame('https://example.com', $results[0]->getMetadata()['url']);
    }

    #[DataProvider('provideIndexMetrics')]
    public function testSetupCreatesVectorIndexWithStoreMetric(Metric $metric, string $expectedIndex)
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('getAttribute')
            ->with(\PDO::ATTR_SERVER_VERSION)
            ->willReturn('11.8.1-MariaDB-ubu2404');

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding', $metric);

        $expectedQuery = <<<SQL
            CREATE TABLE IF NOT EXISTS embeddings_table (
                id UUID NOT NULL PRIMARY KEY,
                metadata JSON,
                `embedding` VECTOR(1536) NOT NULL,
                {$expectedIndex}
            )
            SQL;

        $pdo->expects($this->once())
            ->method('exec')
            ->with($expectedQuery)
            ->willReturn(0);

        $store->setup();
    }

    /**
     * @return iterable<string, array{Metric, string}>
     */
    public static function provideIndexMetrics(): iterable
    {
        yield 'cosine' => [Metric::Cosine, 'VECTOR INDEX embedding_index (`embedding`) DISTANCE=cosine'];
        yield 'euclidean' => [Metric::Euclidean, 'VECTOR INDEX embedding_index (`embedding`) DISTANCE=euclidean'];
        yield 'distance of the index' => [Metric::Distance, 'VECTOR INDEX embedding_index (`embedding`)'];
    }

    public function testSetupWithDistanceOfTheIndexRequiresMariaDb118()
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('getAttribute')
            ->with(\PDO::ATTR_SERVER_VERSION)
            ->willReturn('11.7.2-MariaDB-ubu2404');
        $pdo->expects($this->never())->method('exec');

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding', Metric::Distance);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('You need MariaDB >=11.8 to use "Metric::Distance"');

        $store->setup();
    }

    public function testSetupWithDistanceOfTheIndexWorksOnMariaDb1180()
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('getAttribute')
            ->with(\PDO::ATTR_SERVER_VERSION)
            ->willReturn('11.8.0-MariaDB-ubu2404');
        $pdo->expects($this->once())->method('exec')->willReturn(0);

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding', Metric::Distance);
        $store->setup();
    }

    public function testSetupWithCosineDistanceStillWorksOnMariaDb117()
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('getAttribute')
            ->with(\PDO::ATTR_SERVER_VERSION)
            ->willReturn('11.7.2-MariaDB-ubu2404');
        $pdo->expects($this->once())->method('exec')->willReturn(0);

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding', Metric::Cosine);
        $store->setup();
    }

    public function testSetupWithCustomDimensions()
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('getAttribute')
            ->with(\PDO::ATTR_SERVER_VERSION)
            ->willReturn('11.8.1-MariaDB-ubu2404');
        $pdo->expects($this->once())
            ->method('exec')
            ->with($this->stringContains('`embedding` VECTOR(768) NOT NULL'))
            ->willReturn(0);

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding', Metric::Euclidean, 768);
        $store->setup();
    }

    public function testSetupRejectsOptions()
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->expects($this->never())->method('exec');

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->setup(['dimensions' => 768]);
    }

    public function testItCanDrop()
    {
        $pdo = $this->createMock(\PDO::class);

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding');

        $pdo->expects($this->once())
            ->method('exec')
            ->with('DROP TABLE IF EXISTS embeddings_table')
            ->willReturn(1);

        $store->drop();
    }

    public function testRemoveWithSingleId()
    {
        $pdo = $this->createMock(\PDO::class);
        $statement = $this->createMock(\PDOStatement::class);

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding');

        $id = '123e4567-e89b-12d3-a456-426614174000';

        $pdo->expects($this->once())
            ->method('prepare')
            ->with('DELETE FROM embeddings_table WHERE id IN (?)')
            ->willReturn($statement);

        $statement->expects($this->once())
            ->method('bindValue')
            ->with(1, $id);

        $statement->expects($this->once())
            ->method('execute');

        $store->remove($id);
    }

    public function testRemoveRejectsOptions()
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->expects($this->never())->method('prepare');

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->remove('id', ['foo' => 'bar']);
    }

    public function testClearRejectsOptions()
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->expects($this->never())->method('exec');

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->clear(['foo' => 'bar']);
    }

    public function testRemoveWithMultipleIds()
    {
        $pdo = $this->createMock(\PDO::class);
        $statement = $this->createMock(\PDOStatement::class);

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding');

        $ids = [
            '123e4567-e89b-12d3-a456-426614174000',
            '223e4567-e89b-12d3-a456-426614174001',
            '323e4567-e89b-12d3-a456-426614174002',
        ];

        $pdo->expects($this->once())
            ->method('prepare')
            ->with('DELETE FROM embeddings_table WHERE id IN (?, ?, ?)')
            ->willReturn($statement);

        $statement->expects($this->exactly(3))
            ->method('bindValue')
            ->willReturnCallback(static function ($index, $value) use ($ids) {
                self::assertSame($ids[$index - 1], $value);

                return true;
            });

        $statement->expects($this->once())
            ->method('execute');

        $store->remove($ids);
    }

    public function testRemoveWithEmptyArray()
    {
        $pdo = $this->createMock(\PDO::class);

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding');

        $pdo->expects($this->never())
            ->method('prepare');

        $store->remove([]);
    }

    public function testItCanClear()
    {
        $pdo = $this->createMock(\PDO::class);

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding');

        $pdo->expects($this->once())
            ->method('exec')
            ->with('TRUNCATE TABLE embeddings_table')
            ->willReturn(1);

        $store->clear();
    }

    public function testFindReturnsTheDocumentWithItsVector()
    {
        $pdo = $this->createMock(\PDO::class);
        $statement = $this->createMock(\PDOStatement::class);

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding');

        $pdo->expects($this->once())
            ->method('prepare')
            ->with('SELECT id, VEC_ToText(`embedding`) embedding, metadata FROM embeddings_table WHERE id = :id')
            ->willReturn($statement);

        $statement->expects($this->once())
            ->method('bindValue')
            ->with(':id', '123e4567-e89b-12d3-a456-426614174000');

        $statement->expects($this->once())
            ->method('fetch')
            ->with(\PDO::FETCH_ASSOC)
            ->willReturn([
                'id' => '123e4567-e89b-12d3-a456-426614174000',
                'embedding' => '[0.1,0.2,0.3]',
                'metadata' => '{"title":"Test Document"}',
            ]);

        $document = $store->find('123e4567-e89b-12d3-a456-426614174000');

        $this->assertNotNull($document);
        $this->assertSame('123e4567-e89b-12d3-a456-426614174000', $document->getId());
        $this->assertSame([0.1, 0.2, 0.3], $document->getVector()->getData());
        $this->assertSame(['title' => 'Test Document'], $document->getMetadata()->getArrayCopy());
        $this->assertNull($document->getScore());
    }

    public function testFindReturnsNullForAnUnknownId()
    {
        $pdo = $this->createMock(\PDO::class);
        $statement = $this->createMock(\PDOStatement::class);

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding');

        $pdo->method('prepare')->willReturn($statement);
        $statement->method('fetch')->willReturn(false);

        $this->assertNull($store->find('123e4567-e89b-12d3-a456-426614174000'));
    }

    public function testSimilarQueryLeavesTheDocumentOut()
    {
        $pdo = $this->createMock(\PDO::class);
        $findStatement = $this->createMock(\PDOStatement::class);
        $queryStatement = $this->createMock(\PDOStatement::class);

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding');

        $pdo->expects($this->exactly(2))
            ->method('prepare')
            ->willReturnCallback(function (string $sql) use ($findStatement, $queryStatement): \PDOStatement {
                if (str_starts_with($sql, 'SELECT id, VEC_ToText(`embedding`) embedding, metadata FROM')) {
                    return $findStatement;
                }

                $this->assertStringContainsString('LIMIT 3', $sql);

                return $queryStatement;
            });

        $findStatement->method('fetch')->willReturn([
            'id' => '123e4567-e89b-12d3-a456-426614174000',
            'embedding' => '[0.1,0.2,0.3]',
            'metadata' => '{}',
        ]);

        $bound = [];
        $queryStatement->method('bindValue')
            ->willReturnCallback(static function (string $param, mixed $value) use (&$bound): bool {
                $bound[$param] = $value;

                return true;
            });

        $queryStatement->method('fetchAll')->willReturn([
            [
                'id' => '123e4567-e89b-12d3-a456-426614174000',
                'embedding' => '[0.1,0.2,0.3]',
                'metadata' => '{}',
                'score' => 0.0,
            ],
            [
                'id' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479',
                'embedding' => '[0.1,0.2,0.4]',
                'metadata' => '{}',
                'score' => 0.1,
            ],
        ]);

        $results = iterator_to_array($store->query(new SimilarQuery('123e4567-e89b-12d3-a456-426614174000'), ['limit' => 2]), false);

        $this->assertSame([':embedding' => '[0.1,0.2,0.3]'], $bound);
        $this->assertCount(1, $results);
        $this->assertSame('f47ac10b-58cc-4372-a567-0e02b2c3d479', (string) $results[0]->getId());
    }

    public function testStoreSupportsVectorQuery()
    {
        $connection = $this->createMock(\PDO::class);
        $store = new Store($connection, 'test_vectors', 'vector_index', 'embedding');
        $this->assertTrue($store->supports(VectorQuery::class));
        $this->assertTrue($store->supports(SimilarQuery::class));
    }

    public function testStoreDoesNotSupportTextQuery()
    {
        $connection = $this->createMock(\PDO::class);
        $store = new Store($connection, 'test_vectors', 'vector_index', 'embedding');
        $this->assertFalse($store->supports(TextQuery::class));
    }

    public function testStoreDoesNotSupportHybridQuery()
    {
        $connection = $this->createMock(\PDO::class);
        $store = new Store($connection, 'test_vectors', 'vector_index', 'embedding');
        $this->assertFalse($store->supports(HybridQuery::class));
    }

    public function testCountReturnsDocumentCount()
    {
        $pdo = $this->createMock(\PDO::class);
        $statement = $this->createMock(\PDOStatement::class);

        $store = new Store($pdo, 'embeddings_table', 'embedding_index', 'embedding');

        $pdo->expects($this->once())
            ->method('query')
            ->with('SELECT COUNT(*) FROM embeddings_table')
            ->willReturn($statement);

        $statement->expects($this->once())
            ->method('fetchColumn')
            ->willReturn('42');

        $this->assertSame(42, $store->count());
    }

    public function testConnectsToTheDsnOnTheFirstQuery()
    {
        $store = new Store('missing-driver:dbname=test', 'embeddings_table', 'embedding_index', 'embedding');

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('could not find driver');

        $store->count();
    }

    public function testRejectsConnectionOptionsWithAPdoInstance()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The connection options can only be used with a DSN, not with a PDO instance.');

        new Store(new \PDO('sqlite::memory:'), 'embeddings_table', 'embedding_index', 'embedding', Metric::Euclidean, 1536, ['db_username' => 'root']);
    }

    private function normalizeQuery(string $query): string
    {
        return trim(preg_replace('/\s+/', ' ', $query));
    }
}
