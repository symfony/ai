<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Postgres;

use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Platform\Vector\VectorInterface;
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
use Symfony\AI\Store\StoreInterface;
use Symfony\AI\Store\StoreOptions;

/**
 * Requires PostgreSQL with pgvector extension.
 *
 * @author Simon André <smn.andre@gmail.com>
 *
 * @see https://github.com/pgvector/pgvector
 */
final class Store implements ManagedStoreInterface, StoreInterface
{
    private const IDENTIFIER_BYTE_LIMIT = 63;
    private const SEARCH_TSV_COLUMN = 'search_tsv';
    private const TEXT_GIN_INDEX_SUFFIX = '_search_tsv_gin';
    // The uuid input syntax of Postgres: querying with another id fails, and aborts the current transaction
    private const UUID_PATTERN = '/^(\{)?[0-9a-f]{4}(?:-?[0-9a-f]{4}){7}(?(1)\})$/iD';

    private ?\PDO $connection = null;
    private string $dsn;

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
        private readonly string $vectorFieldName = 'embedding',
        private readonly Metric $metric = Metric::L2,
        private readonly string $lang = 'english',
        private readonly int $dimensions = 1536,
        private readonly string $vectorType = 'vector',
        // Unlike ivfflat, hnsw needs no data to build a good index, and supports every distance
        private readonly string $indexMethod = 'hnsw',
        private readonly ?string $indexOpclass = null,
        #[\SensitiveParameter] private readonly array $connectionOptions = [],
    ) {
        if (self::SEARCH_TSV_COLUMN === $this->vectorFieldName) {
            throw new InvalidArgumentException(\sprintf('The vector field name cannot be "%s" because that column stores the generated full-text representation.', self::SEARCH_TSV_COLUMN));
        }

        if ($connection instanceof \PDO) {
            if ([] !== $connectionOptions) {
                throw new InvalidArgumentException('The connection options can only be used with a DSN, not with a PDO instance.');
            }

            $this->connection = $connection;
        } else {
            $this->dsn = $connection;
        }
    }

    public function setup(array $options = []): void
    {
        if ([] !== $options) {
            throw new InvalidArgumentException('No supported options.');
        }

        // Documents are written and read in the "[x,y,z]" format, which other pgvector types reject
        if (!\in_array($this->vectorType, ['halfvec', 'vector'], true)) {
            throw new InvalidArgumentException(\sprintf('The "%s" vector type is not supported, use "vector" or "halfvec".', $this->vectorType));
        }

        $indexOpclass = $this->indexOpclass ?? $this->getIndexOpclass($this->vectorType, $this->indexMethod);

        $this->getConnection()->exec('CREATE EXTENSION IF NOT EXISTS vector');

        $this->getConnection()->exec(
            \sprintf(
                'CREATE TABLE IF NOT EXISTS "%s" (
                    id UUID PRIMARY KEY,
                    metadata JSONB,
                    "%s" %s(%d) NOT NULL,
                    "%s" tsvector GENERATED ALWAYS AS (%s) STORED
                )',
                $this->tableName,
                $this->vectorFieldName,
                $this->vectorType,
                $this->dimensions,
                self::SEARCH_TSV_COLUMN,
                $this->getTsvectorGenerationExpression(),
            ),
        );
        // Existing tables created before this change need the generated column added.
        // IF NOT EXISTS keeps an existing column of the same name unchanged, including its language.
        $this->getConnection()->exec(
            \sprintf(
                'ALTER TABLE "%s" ADD COLUMN IF NOT EXISTS "%s" tsvector GENERATED ALWAYS AS (%s) STORED',
                $this->tableName,
                self::SEARCH_TSV_COLUMN,
                $this->getTsvectorGenerationExpression(),
            ),
        );
        $this->getConnection()->exec(
            \sprintf(
                'CREATE INDEX IF NOT EXISTS "%s_%s_idx" ON "%s" USING %s ("%s" %s)',
                $this->tableName,
                $this->vectorFieldName,
                $this->tableName,
                $this->indexMethod,
                $this->vectorFieldName,
                $indexOpclass,
            ),
        );
        $this->getConnection()->exec(
            \sprintf(
                'CREATE INDEX IF NOT EXISTS "%s" ON "%s" USING GIN (%s)',
                $this->getTextGinIndexName(),
                $this->tableName,
                $this->getTsvectorColumnReference(),
            ),
        );
    }

    public function drop(array $options = []): void
    {
        $this->getConnection()->exec(\sprintf('DROP TABLE IF EXISTS "%s"', $this->tableName));
    }

    public function count(): int
    {
        $statement = $this->getConnection()->prepare(\sprintf('SELECT COUNT(*) FROM "%s"', $this->tableName));
        $statement->execute();

        return max(0, (int) $statement->fetchColumn());
    }

    public function add(VectorDocumentInterface|array $documents, array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        if ($documents instanceof VectorDocumentInterface) {
            $documents = [$documents];
        }

        $statement = $this->getConnection()->prepare(
            \sprintf(
                'INSERT INTO "%1$s" (id, metadata, "%2$s")
                VALUES (:id, :metadata, :vector)
                ON CONFLICT (id) DO UPDATE SET metadata = EXCLUDED.metadata, "%2$s" = EXCLUDED."%2$s"',
                $this->tableName,
                $this->vectorFieldName,
            ),
        );

        foreach ($documents as $document) {
            $statement->bindValue(':id', $document->getId());
            $statement->bindValue(':metadata', json_encode($document->getMetadata()->getArrayCopy(), \JSON_THROW_ON_ERROR));
            $statement->bindValue(':vector', $this->toPgvector($document->getVector()));

            $statement->execute();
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

        $placeholders = implode(',', array_fill(0, \count($ids), '?'));
        $sql = \sprintf('DELETE FROM "%s" WHERE id IN (%s)', $this->tableName, $placeholders);

        $statement = $this->getConnection()->prepare($sql);

        foreach ($ids as $index => $id) {
            $statement->bindValue($index + 1, $id);
        }

        $statement->execute();
    }

    public function clear(array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        $this->getConnection()->exec(\sprintf('TRUNCATE TABLE "%s"', $this->tableName));
    }

    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        if (!preg_match(self::UUID_PATTERN, $id)) {
            return null;
        }

        $statement = $this->getConnection()->prepare(\sprintf(
            'SELECT id, "%s" AS embedding, metadata FROM "%s" WHERE id = :id',
            $this->vectorFieldName,
            $this->tableName,
        ));
        $statement->bindValue(':id', $id);
        $statement->execute();

        $result = $statement->fetch(\PDO::FETCH_ASSOC);

        if (false === $result) {
            return null;
        }

        return new VectorDocument(
            id: $result['id'],
            vector: new Vector($this->fromPgvector($result['embedding'])),
            metadata: new Metadata(json_decode($result['metadata'] ?? '{}', true, 512, \JSON_THROW_ON_ERROR)),
        );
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
     * @param array{limit?: positive-int, maxScore?: float, where?: string, params?: array<string, mixed>} $options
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
     * @param array{limit?: positive-int, maxScore?: float, where?: string, params?: array<string, mixed>} $options
     *
     * @return iterable<VectorDocumentInterface>
     */
    private function queryVector(VectorQuery $query, array $options): iterable
    {
        return $this->queryNearest(':embedding', ['embedding' => $this->toPgvector($query->getVector())], [], $options);
    }

    /**
     * Reads the vector of the document in the same query as its neighbors.
     *
     * @param array{limit?: positive-int, maxScore?: float, where?: string, params?: array<string, mixed>} $options
     *
     * @return iterable<VectorDocumentInterface>
     */
    private function querySimilar(SimilarQuery $query, array $options): iterable
    {
        if (!preg_match(self::UUID_PATTERN, $query->getId())) {
            return [];
        }

        $vector = \sprintf('(SELECT "%s" FROM "%s" WHERE id = :_source_id)', $this->vectorFieldName, $this->tableName);

        return $this->queryNearest($vector, ['_source_id' => $query->getId()], [$vector.' IS NOT NULL', 'id != :_source_id'], $options);
    }

    /**
     * @param string                                                                                       $vector       the SQL expression of the vector to rank the documents by
     * @param array<string, mixed>                                                                         $params
     * @param list<string>                                                                                 $whereClauses
     * @param array{limit?: positive-int, maxScore?: float, where?: string, params?: array<string, mixed>} $options
     *
     * @return iterable<VectorDocumentInterface>
     */
    private function queryNearest(string $vector, array $params, array $whereClauses, array $options): iterable
    {
        if (isset($options['maxScore'])) {
            $whereClauses[] = \sprintf('("%s" %s %s) <= :maxScore', $this->vectorFieldName, $this->metric->getComparisonSign(), $vector);
            $params['maxScore'] = $options['maxScore'];
        }

        if (isset($options['where'])) {
            // Only wrap in parentheses if combining with other conditions
            $whereClauses[] = [] !== $whereClauses ? '('.$options['where'].')' : $options['where'];
        }

        if (isset($options['params'])) {
            $params = array_merge($params, $options['params']);
        }

        $where = [] !== $whereClauses ? 'WHERE '.implode(' AND ', $whereClauses) : '';

        $sql = \sprintf(<<<SQL
            SELECT id, "%s" AS embedding, metadata, ("%s" %s %s) AS score
            FROM "%s"
            %s
            ORDER BY score ASC
            LIMIT %d
            SQL,
            $this->vectorFieldName,
            $this->vectorFieldName,
            $this->metric->getComparisonSign(),
            $vector,
            $this->tableName,
            $where,
            $options['limit'] ?? 5,
        );

        $statement = $this->getConnection()->prepare($sql);

        foreach ($params as $key => $value) {
            $statement->bindValue(':'.$key, $value);
        }

        $statement->execute();

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $result) {
            yield new VectorDocument(
                id: $result['id'],
                vector: new Vector($this->fromPgvector($result['embedding'])),
                metadata: new Metadata(json_decode($result['metadata'] ?? '{}', true, 512, \JSON_THROW_ON_ERROR)),
                score: $result['score'],
            );
        }
    }

    /**
     * @param array{limit?: positive-int, where?: string, params?: array<string, mixed>} $options
     *
     * @return iterable<VectorDocumentInterface>
     */
    private function queryText(TextQuery $query, array $options): iterable
    {
        $texts = $query->getTexts();
        $tsqueryParts = [];
        $params = [];

        // Build OR-combined tsquery for multiple texts
        foreach ($texts as $i => $text) {
            $paramName = 'search_text_'.$i;
            $tsqueryParts[] = \sprintf("plainto_tsquery('%s', :%s)", $this->lang, $paramName);
            $params[$paramName] = $text;
        }

        $tsqueryExpression = implode(' || ', $tsqueryParts); // OR operator in PostgreSQL
        $tsvectorExpression = $this->getTsvectorColumnReference();

        $whereClauses = [\sprintf('%s @@ (%s)', $tsvectorExpression, $tsqueryExpression)];

        if (isset($options['where'])) {
            $whereClauses[] = '('.$options['where'].')';
        }

        if (isset($options['params'])) {
            $params = array_merge($params, $options['params']);
        }

        $sql = \sprintf(<<<SQL
            SELECT id, "%s" AS embedding, metadata,
                   ts_rank(%s, %s) AS score
            FROM "%s"
            WHERE %s
            ORDER BY score DESC
            LIMIT %d
            SQL,
            $this->vectorFieldName,
            $tsvectorExpression,
            $tsqueryExpression,
            $this->tableName,
            implode(' AND ', $whereClauses),
            $options['limit'] ?? 5,
        );

        $statement = $this->getConnection()->prepare($sql);
        foreach ($params as $paramName => $value) {
            $statement->bindValue(':'.$paramName, $value);
        }

        $statement->execute();

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $result) {
            yield new VectorDocument(
                id: $result['id'],
                vector: new Vector($this->fromPgvector($result['embedding'])),
                metadata: new Metadata(json_decode($result['metadata'] ?? '{}', true, 512, \JSON_THROW_ON_ERROR)),
                score: $result['score'],
            );
        }
    }

    /**
     * @param array{limit?: positive-int, maxScore?: float, where?: string, params?: array<string, mixed>} $options
     *
     * @return iterable<VectorDocumentInterface>
     */
    private function queryHybrid(HybridQuery $query, array $options): iterable
    {
        $texts = $query->getTexts();
        $tsqueryParts = [];
        $params = [
            'embedding' => $this->toPgvector($query->getVector()),
            'semantic_ratio' => $query->getSemanticRatio(),
            'keyword_ratio' => $query->getKeywordRatio(),
        ];

        // Build OR-combined tsquery for multiple texts
        foreach ($texts as $i => $text) {
            $paramName = 'search_text_'.$i;
            $tsqueryParts[] = \sprintf("plainto_tsquery('%s', :%s)", $this->lang, $paramName);
            $params[$paramName] = $text;
        }

        $tsqueryExpression = '('.implode(' || ', $tsqueryParts).')'; // OR operator in PostgreSQL
        $tsvectorExpression = $this->getTsvectorColumnReference();

        // Documents sharing no keyword still rank by their vector distance, unless the query is keywords only
        $whereClauses = 0.0 === $query->getSemanticRatio() ? [\sprintf('%s @@ %s', $tsvectorExpression, $tsqueryExpression)] : [];

        if (isset($options['maxScore'])) {
            $whereClauses[] = \sprintf('((:semantic_ratio * (1 - ("%s" %s :embedding))) + (:keyword_ratio * ts_rank(%s, %s))) >= :maxScore',
                $this->vectorFieldName,
                $this->metric->getComparisonSign(),
                $tsvectorExpression,
                $tsqueryExpression
            );
            $params['maxScore'] = $options['maxScore'];
        }

        if (isset($options['where'])) {
            $whereClauses[] = '('.$options['where'].')';
        }

        if (isset($options['params'])) {
            $params = array_merge($params, $options['params']);
        }

        $where = [] !== $whereClauses ? 'WHERE '.implode(' AND ', $whereClauses) : '';

        $sql = \sprintf(<<<SQL
            SELECT id, "%s" AS embedding, metadata,
                   ((:semantic_ratio * (1 - ("%s" %s :embedding))) +
                    (:keyword_ratio * ts_rank(%s, %s))) AS score
            FROM "%s"
            %s
            ORDER BY score DESC
            LIMIT %d
            SQL,
            $this->vectorFieldName,
            $this->vectorFieldName,
            $this->metric->getComparisonSign(),
            $tsvectorExpression,
            $tsqueryExpression,
            $this->tableName,
            $where,
            $options['limit'] ?? 5,
        );

        $statement = $this->getConnection()->prepare($sql);

        foreach ($params as $key => $value) {
            $statement->bindValue(':'.$key, $value);
        }

        $statement->execute();

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $result) {
            yield new VectorDocument(
                id: $result['id'],
                vector: new Vector($this->fromPgvector($result['embedding'])),
                metadata: new Metadata(json_decode($result['metadata'] ?? '{}', true, 512, \JSON_THROW_ON_ERROR)),
                score: $result['score'],
            );
        }
    }

    private function getIndexOpclass(string $vectorType, string $indexMethod): string
    {
        if ('ivfflat' === $indexMethod && Metric::L1 === $this->metric) {
            throw new InvalidArgumentException('The "ivfflat" index method does not support the L1 distance, use "hnsw".');
        }

        return \sprintf('%s_%s_ops', $vectorType, match ($this->metric) {
            Metric::Cosine => 'cosine',
            Metric::InnerProduct => 'ip',
            Metric::L1 => 'l1',
            Metric::L2 => 'l2',
        });
    }

    private function getTsvectorGenerationExpression(): string
    {
        return \sprintf("to_tsvector('%s', COALESCE(metadata->>'_text', ''))", $this->lang);
    }

    private function getTsvectorColumnReference(): string
    {
        return \sprintf('"%s"', self::SEARCH_TSV_COLUMN);
    }

    private function getTextGinIndexName(): string
    {
        $plainName = $this->tableName.self::TEXT_GIN_INDEX_SUFFIX;
        if (\strlen($plainName) <= self::IDENTIFIER_BYTE_LIMIT) {
            return $plainName;
        }

        $hashBudget = self::IDENTIFIER_BYTE_LIMIT - \strlen(self::TEXT_GIN_INDEX_SUFFIX);

        return substr(hash('sha256', $this->tableName), 0, $hashBudget).self::TEXT_GIN_INDEX_SUFFIX;
    }

    private function toPgvector(VectorInterface $vector): string
    {
        return '['.implode(',', $vector->getData()).']';
    }

    /**
     * @return list<float>
     */
    private function fromPgvector(string $vector): array
    {
        return json_decode($vector, true, 512, \JSON_THROW_ON_ERROR);
    }

    private function getConnection(): \PDO
    {
        if (null === $this->connection) {
            $this->connection = new \PDO(
                $this->dsn,
                $this->connectionOptions['db_username'] ?? null,
                $this->connectionOptions['db_password'] ?? null,
                $this->connectionOptions['db_connection_options'] ?? [],
            );
            // the queries rely on PDO throwing on errors
            $this->connection->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        }

        return $this->connection;
    }
}
