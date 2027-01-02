<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Sqlite;

use Doctrine\DBAL\Connection;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\UnsupportedQueryTypeException;
use Symfony\AI\Store\ManagedStoreInterface;
use Symfony\AI\Store\Query\HybridQuery;
use Symfony\AI\Store\Query\QueryInterface;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\TextQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\AI\Store\SimilarQueryTrait;
use Symfony\AI\Store\StoreInterface;
use Symfony\AI\Store\StoreOptions;

/**
 * Requires SQLite with sqlite-vec extension.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 *
 * @see https://github.com/asg017/sqlite-vec
 */
final class VecStore implements ManagedStoreInterface, StoreInterface
{
    use DocumentJsonTrait;
    use PdoConnectionTrait;
    use SimilarQueryTrait;

    private const RRF_K = 60;

    /**
     * @param \PDO|string $connection A PDO instance, or a DSN to connect with on the first query
     * @param array{
     *     db_username?: string,
     *     db_password?: string,
     *     db_connection_options?: array<int, mixed>,
     * } $connectionOptions Used only when $connection is a DSN
     */
    public function __construct(
        #[\SensitiveParameter] \PDO|string $connection,
        private readonly string $tableName,
        private readonly Metric $metric = Metric::Cosine,
        private readonly int $dimensions = 1536,
        #[\SensitiveParameter] array $connectionOptions = [],
    ) {
        $this->initializeConnection($connection, $connectionOptions);
    }

    public function setup(array $options = []): void
    {
        if ([] !== $options) {
            throw new InvalidArgumentException('No supported options.');
        }

        $this->getConnection()->exec(\sprintf(
            'CREATE VIRTUAL TABLE IF NOT EXISTS %s USING vec0(id TEXT PRIMARY KEY, embedding float[%d] distance_metric=%s, +metadata TEXT)',
            $this->tableName,
            $this->dimensions,
            $this->metric->value,
        ));

        $this->getConnection()->exec(\sprintf(
            'CREATE VIRTUAL TABLE IF NOT EXISTS %s_fts USING fts5(id UNINDEXED, content)',
            $this->tableName,
        ));
    }

    public static function fromPdo(
        \PDO $connection,
        string $tableName,
        Metric $metric = Metric::Cosine,
        int $dimensions = 1536,
    ): self {
        return new self($connection, $tableName, $metric, $dimensions);
    }

    /**
     * @throws InvalidArgumentException When DBAL connection doesn't use PDO driver
     */
    public static function fromDbal(
        Connection $connection,
        string $tableName,
        Metric $metric = Metric::Cosine,
        int $dimensions = 1536,
    ): self {
        $pdo = $connection->getNativeConnection();

        if (!$pdo instanceof \PDO) {
            throw new InvalidArgumentException('Only DBAL connections using PDO driver are supported.');
        }

        return self::fromPdo($pdo, $tableName, $metric, $dimensions);
    }

    public static function isExtensionAvailable(\PDO $connection): bool
    {
        try {
            $result = $connection->query('SELECT vec_version()');

            return false !== $result->fetchColumn();
        } catch (\PDOException) {
            return false;
        }
    }

    public function count(): int
    {
        $statement = $this->getConnection()->query(\sprintf('SELECT COUNT(*) FROM %s', $this->tableName));

        return (int) $statement->fetchColumn();
    }

    public function drop(array $options = []): void
    {
        $this->getConnection()->exec(\sprintf('DROP TABLE IF EXISTS %s_fts', $this->tableName));
        $this->getConnection()->exec(\sprintf('DROP TABLE IF EXISTS %s', $this->tableName));
    }

    public function add(VectorDocumentInterface|array $documents, array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        if ($documents instanceof VectorDocumentInterface) {
            $documents = [$documents];
        }

        $this->getConnection()->beginTransaction();

        try {
            $deleteStatement = $this->getConnection()->prepare(\sprintf(
                'DELETE FROM %s WHERE id = :id',
                $this->tableName,
            ));

            $insertStatement = $this->getConnection()->prepare(\sprintf(
                'INSERT INTO %s (id, embedding, metadata) VALUES (:id, :embedding, :metadata)',
                $this->tableName,
            ));

            $ftsDeleteStatement = $this->getConnection()->prepare(\sprintf(
                'DELETE FROM %s_fts WHERE id = :id',
                $this->tableName,
            ));

            $ftsInsertStatement = $this->getConnection()->prepare(\sprintf(
                'INSERT INTO %s_fts (id, content) VALUES (:id, :content)',
                $this->tableName,
            ));

            foreach ($documents as $document) {
                $id = (string) $document->getId();
                $metadata = $document->getMetadata()->getArrayCopy();

                // vec0 does not support INSERT OR REPLACE, so delete first
                $deleteStatement->bindValue(':id', $id);
                $deleteStatement->execute();

                $insertStatement->bindValue(':id', $id);
                $insertStatement->bindValue(':embedding', $this->encodeJson($id, 'vector', $document->getVector()->getData()));
                $insertStatement->bindValue(':metadata', $this->encodeJson($id, 'metadata', $metadata));
                $insertStatement->execute();

                $ftsDeleteStatement->bindValue(':id', $id);
                $ftsDeleteStatement->execute();

                $text = $document->getMetadata()->getText();
                if (null !== $text && '' !== $text) {
                    $ftsInsertStatement->bindValue(':id', $id);
                    $ftsInsertStatement->bindValue(':content', $text);
                    $ftsInsertStatement->execute();
                }
            }

            $this->getConnection()->commit();
        } catch (\Throwable $e) {
            $this->getConnection()->rollBack();

            throw $e;
        }
    }

    public function remove(string|array $ids, array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        if (\is_string($ids)) {
            $ids = [$ids];
        }

        if ([] === $ids) {
            return;
        }

        $this->getConnection()->beginTransaction();

        try {
            $statement = $this->getConnection()->prepare(\sprintf(
                'DELETE FROM %s WHERE id = :id',
                $this->tableName,
            ));

            $ftsStatement = $this->getConnection()->prepare(\sprintf(
                'DELETE FROM %s_fts WHERE id = :id',
                $this->tableName,
            ));

            foreach ($ids as $id) {
                $statement->bindValue(':id', $id);
                $statement->execute();

                $ftsStatement->bindValue(':id', $id);
                $ftsStatement->execute();
            }

            $this->getConnection()->commit();
        } catch (\Throwable $e) {
            $this->getConnection()->rollBack();

            throw $e;
        }
    }

    public function clear(array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        $this->getConnection()->beginTransaction();

        try {
            $this->getConnection()->exec(\sprintf('DELETE FROM %s_fts', $this->tableName));
            $this->getConnection()->exec(\sprintf('DELETE FROM %s', $this->tableName));

            $this->getConnection()->commit();
        } catch (\Throwable $e) {
            $this->getConnection()->rollBack();

            throw $e;
        }
    }

    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        return $this->loadDocumentsByIds([$id])[$id] ?? null;
    }

    public function supports(string $queryClass): bool
    {
        return \in_array($queryClass, [
            VectorQuery::class,
            TextQuery::class,
            HybridQuery::class,
            SimilarQuery::class,
        ], true);
    }

    /**
     * @param array{
     *     limit?: positive-int,
     *     rrfCandidatePoolSize?: positive-int,
     *     filter?: callable(VectorDocumentInterface): bool,
     * } $options
     */
    public function query(QueryInterface $query, array $options = []): iterable
    {
        return match (true) {
            $query instanceof VectorQuery => $this->queryVector($query, $options),
            $query instanceof TextQuery => $this->queryText($query, $options),
            $query instanceof HybridQuery => $this->queryHybrid($query, $options),
            $query instanceof SimilarQuery => $this->querySimilar($query, $options),
            default => throw new UnsupportedQueryTypeException($query::class, $this),
        };
    }

    /**
     * @param array{
     *     limit?: positive-int,
     *     filter?: callable(VectorDocumentInterface): bool,
     * } $options
     *
     * @return iterable<VectorDocumentInterface>
     */
    private function queryVector(VectorQuery $query, array $options): iterable
    {
        $limit = $options['limit'] ?? 5;
        $hasFilter = isset($options['filter']);

        // Over-fetch when filtering to compensate for post-query filtering
        $fetchLimit = $hasFilter ? $limit * 3 : $limit;

        $statement = $this->getConnection()->prepare(\sprintf(
            'SELECT id, distance, metadata FROM %s WHERE embedding MATCH :embedding AND k = :k ORDER BY distance',
            $this->tableName,
        ));

        $statement->bindValue(':embedding', json_encode($query->getVector()->getData()));
        $statement->bindValue(':k', $fetchLimit, \PDO::PARAM_INT);
        $statement->execute();

        $results = $statement->fetchAll(\PDO::FETCH_ASSOC);

        if ([] === $results) {
            return;
        }

        $count = 0;

        foreach ($results as $row) {
            if ($count >= $limit) {
                break;
            }

            $document = new VectorDocument(
                id: $row['id'],
                vector: $query->getVector(),
                metadata: new Metadata($this->decodeMetadata($row['id'], $row['metadata'])),
                score: (float) $row['distance'],
            );

            if ($hasFilter && !$options['filter']($document)) {
                continue;
            }

            yield $document;
            ++$count;
        }
    }

    /**
     * @param array{
     *     limit?: positive-int,
     *     filter?: callable(VectorDocumentInterface): bool,
     * } $options
     *
     * @return iterable<VectorDocumentInterface>
     */
    private function queryText(TextQuery $query, array $options): iterable
    {
        $searchTerms = $query->getTexts();
        // FTS5 ends the query text at a NUL byte, which would leave the phrase unterminated
        $ftsQuery = implode(' OR ', \array_map(static fn (string $term): string => '"'.str_replace(['"', "\0"], ['""', ''], $term).'"', $searchTerms));

        $sql = \sprintf(
            'SELECT id, rank FROM %s_fts WHERE %s_fts MATCH :query ORDER BY rank',
            $this->tableName,
            $this->tableName,
        );

        if (isset($options['limit'])) {
            $sql .= \sprintf(' LIMIT %d', $options['limit']);
        }

        $statement = $this->getConnection()->prepare($sql);
        $statement->bindValue(':query', $ftsQuery);
        $statement->execute();

        $ftsResults = $statement->fetchAll(\PDO::FETCH_ASSOC);

        if ([] === $ftsResults) {
            return;
        }

        $matchedIds = array_column($ftsResults, 'id');
        $documents = $this->loadDocumentsByIds($matchedIds);

        // Preserve FTS rank ordering
        $orderedDocuments = [];
        foreach ($matchedIds as $id) {
            if (isset($documents[$id])) {
                $orderedDocuments[] = $documents[$id];
            }
        }

        if (isset($options['filter'])) {
            $orderedDocuments = array_values(array_filter($orderedDocuments, $options['filter']));
        }

        $limit = $options['limit'] ?? null;
        $count = 0;

        foreach ($orderedDocuments as $document) {
            if (null !== $limit && $count >= $limit) {
                break;
            }

            yield $document;
            ++$count;
        }
    }

    /**
     * Uses Reciprocal Rank Fusion (RRF) to combine vector and text search results.
     *
     * RRF assigns each document a score of `ratio / (k + rank)` from each ranked list
     * it appears in, then sums these scores. Documents appearing in both lists receive
     * higher combined scores than those in only one, solving the null-text-score problem
     * and the no-overlap scenario where vector and text results are entirely disjoint.
     *
     * Each sub-query fetches a candidate pool of `rrfCandidatePoolSize` documents (defaults
     * to `limit * 10`, minimum 100, or 100 when `limit` is not set). RRF merges and
     * re-ranks the pool, then `limit` is applied. Override via `$options['rrfCandidatePoolSize']`.
     *
     * @param array{
     *     limit?: positive-int,
     *     rrfCandidatePoolSize?: positive-int,
     *     filter?: callable(VectorDocumentInterface): bool,
     * } $options
     *
     * @return iterable<VectorDocumentInterface>
     */
    private function queryHybrid(HybridQuery $query, array $options): iterable
    {
        $limit = $options['limit'] ?? null;

        // Each sub-query fetches a candidate pool larger than limit so RRF has
        // enough documents to rank before trimming. Defaults to 100 when limit
        // is not set, since sqlite-vec always requires a k parameter.
        $candidatePoolSize = $options['rrfCandidatePoolSize']
            ?? (null !== $limit ? max($limit * 10, 100) : 100);

        $subOptions = $options;
        unset($subOptions['rrfCandidatePoolSize']);
        $subOptions['limit'] = $candidatePoolSize;

        $vectorResults = iterator_to_array($this->queryVector(
            new VectorQuery($query->getVector()),
            $subOptions,
        ));

        $textResults = iterator_to_array($this->queryText(
            new TextQuery($query->getTexts()),
            $subOptions,
        ));

        /** @var array<string, array{doc: VectorDocumentInterface, score: float}> $scores */
        $scores = [];

        foreach ($vectorResults as $rank => $doc) {
            $id = (string) $doc->getId();
            $scores[$id] = [
                'doc' => $doc,
                'score' => $query->getSemanticRatio() * (1.0 / (self::RRF_K + $rank + 1)),
            ];
        }

        foreach ($textResults as $rank => $doc) {
            $id = (string) $doc->getId();
            $rrfScore = $query->getKeywordRatio() * (1.0 / (self::RRF_K + $rank + 1));
            if (isset($scores[$id])) {
                $scores[$id]['score'] += $rrfScore;
            } else {
                $scores[$id] = ['doc' => $doc, 'score' => $rrfScore];
            }
        }

        usort($scores, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        $count = 0;

        foreach ($scores as ['doc' => $doc, 'score' => $score]) {
            if (null !== $limit && $count >= $limit) {
                break;
            }

            yield new VectorDocument(
                id: $doc->getId(),
                vector: $doc->getVector(),
                metadata: $doc->getMetadata(),
                score: $score,
            );
            ++$count;
        }
    }

    /**
     * @param string[] $ids
     *
     * @return array<string, VectorDocument>
     */
    private function loadDocumentsByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, \count($ids), '?'));

        $statement = $this->getConnection()->prepare(\sprintf(
            'SELECT id, embedding, metadata FROM %s WHERE id IN (%s)',
            $this->tableName,
            $placeholders,
        ));

        foreach ($ids as $index => $id) {
            $statement->bindValue($index + 1, $id);
        }

        $statement->execute();

        $documents = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $documents[$row['id']] = new VectorDocument(
                id: $row['id'],
                vector: new Vector(array_values(unpack('f*', $row['embedding']))),
                metadata: new Metadata($this->decodeMetadata($row['id'], $row['metadata'])),
            );
        }

        return $documents;
    }
}
