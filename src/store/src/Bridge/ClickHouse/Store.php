<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\ClickHouse;

use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Platform\Vector\VectorInterface;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\RuntimeException;
use Symfony\AI\Store\HttpExceptionConverter;
use Symfony\AI\Store\HttpOptions;
use Symfony\AI\Store\ManagedStoreInterface;
use Symfony\AI\Store\Query\QueryInterface;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\AI\Store\SimilarQueryTrait;
use Symfony\AI\Store\StoreInterface;
use Symfony\AI\Store\StoreOptions;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Grégoire Pineau <lyrixx@lyrixx.info>
 */
final class Store implements ManagedStoreInterface, StoreInterface
{
    use SimilarQueryTrait;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $databaseName = 'default',
        private readonly string $tableName = 'embedding',
    ) {
    }

    public function setup(array $options = []): void
    {
        $sql = <<<'SQL'
            CREATE TABLE IF NOT EXISTS {{ table }} (
                id UUID,
                metadata String,
                embedding Array(Float32),
            ) ENGINE = MergeTree()
            ORDER BY id
        SQL;

        $this->execute('POST', $sql);
    }

    public function drop(array $options = []): void
    {
        $this->execute('POST', 'DROP TABLE IF EXISTS {{ table }}');
    }

    public function count(): int
    {
        $result = $this->execute('GET', 'SELECT count() AS cnt FROM {{ table }}');

        return (int) ($result['data'][0]['cnt'] ?? 0);
    }

    /**
     * @param array{http_options?: array<string, mixed>} $options
     */
    public function add(VectorDocumentInterface|array $documents, array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        if ($documents instanceof VectorDocumentInterface) {
            $documents = [$documents];
        }

        $rows = [];

        foreach ($documents as $document) {
            $rows[] = $this->formatVectorDocument($document);
        }

        $this->insertBatch($rows, $options[StoreOptions::HTTP_OPTIONS] ?? []);
    }

    /**
     * @param array{http_options?: array<string, mixed>} $options
     */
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

        $this->execute('POST', 'DELETE FROM {{ table }} WHERE id IN {ids:Array(UUID)}', [
            'ids' => "['".implode("','", $ids)."']",
        ], $options[StoreOptions::HTTP_OPTIONS] ?? []);
    }

    /**
     * @param array{http_options?: array<string, mixed>} $options
     */
    public function clear(array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        $this->execute('POST', 'TRUNCATE TABLE {{ table }}', [], $options[StoreOptions::HTTP_OPTIONS] ?? []);
    }

    /**
     * MergeTree keeps a row per call to add(), so any version of a document that was added several times may be returned.
     *
     * @param array{http_options?: array<string, mixed>} $options
     */
    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        // an id that is not a UUID matches no row instead of failing the query
        $results = $this->execute('GET', 'SELECT id, embedding, metadata FROM {{ table }} WHERE id = toUUIDOrNull({id:String}) LIMIT 1', [
            'id' => $id,
        ], $options[StoreOptions::HTTP_OPTIONS] ?? [])['data'];

        if ([] === $results) {
            return null;
        }

        return new VectorDocument(
            id: $results[0]['id'],
            vector: new Vector($results[0]['embedding']),
            metadata: $this->decodeMetadata($results[0]['id'], $results[0]['metadata'] ?? '{}'),
        );
    }

    public function supports(string $queryClass): bool
    {
        return \in_array($queryClass, [VectorQuery::class, SimilarQuery::class], true);
    }

    public function query(QueryInterface $query, array $options = [], ?float $minScore = null): iterable
    {
        if ($query instanceof SimilarQuery) {
            yield from $this->querySimilar($query, $options);

            return;
        }

        if (!$query instanceof VectorQuery) {
            throw new InvalidArgumentException(\sprintf('Query must be instance of "%s", "%s" given.', VectorQuery::class, $query::class));
        }

        $sql = <<<'SQL'
            SELECT
                id,
                embedding,
                metadata,
                cosineDistance(embedding, {query_vector:Array(Float32)}) as score
            FROM {{ table }}
            WHERE length(embedding) = length({query_vector:Array(Float32)}) {{ where }}
            ORDER BY score ASC
            LIMIT {limit:UInt32}
        SQL;

        if (isset($options['where'])) {
            $sql = str_replace('{{ where }}', 'AND '.$options['where'], $sql);
        } else {
            $sql = str_replace('{{ where }}', '', $sql);
        }

        $results = $this->execute('GET', $sql, [
            'query_vector' => $this->toClickHouseVector($query->getVector()),
            'limit' => $options['limit'] ?? 5,
            ...$options['params'] ?? [],
        ], $options[StoreOptions::HTTP_OPTIONS] ?? [])['data'];

        foreach ($results as $result) {
            yield new VectorDocument(
                id: $result['id'],
                vector: new Vector($result['embedding']),
                metadata: $this->decodeMetadata($result['id'], $result['metadata'] ?? '{}'),
                score: $result['score'],
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatVectorDocument(VectorDocumentInterface $document): array
    {
        try {
            $metadata = json_encode($document->getMetadata()->getArrayCopy(), \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidArgumentException(\sprintf('The "metadata" of the document "%s" cannot be encoded to JSON: "%s".', $document->getId(), $e->getMessage()), previous: $e);
        }

        return [
            'id' => $document->getId(),
            'metadata' => $metadata,
            'embedding' => $document->getVector()->getData(),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $httpOptions
     *
     * @return array<string, mixed> the decoded answer of a query, empty for a statement
     */
    protected function execute(string $method, string $sql, array $params = [], array $httpOptions = []): array
    {
        $sql = str_replace('{{ table }}', $this->tableName, $sql);

        $options = [
            'query' => [
                'query' => $sql,
                'database' => $this->databaseName,
                'default_format' => 'JSON',
            ],
        ];

        foreach ($params as $key => $value) {
            $options['query']['param_'.$key] = $value;
        }

        try {
            $response = $this->httpClient->request($method, '', HttpOptions::merge($httpOptions, $options));

            if ('GET' === $method) {
                return $response->toArray();
            }

            $response->getContent();

            return [];
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }
    }

    /**
     * @param array<array<string, mixed>> $rows
     * @param array<string, mixed>        $httpOptions
     */
    private function insertBatch(array $rows, array $httpOptions): void
    {
        if (!$rows) {
            return;
        }

        $sql = 'INSERT INTO {{ table }} FORMAT JSONEachRow';
        $sql = str_replace('{{ table }}', $this->tableName, $sql);

        $jsonData = '';
        foreach ($rows as $row) {
            $jsonData .= json_encode($row)."\n";
        }

        $options = [
            'query' => [
                'query' => $sql,
                'database' => $this->databaseName,
            ],
            'body' => $jsonData,
            'headers' => [
                'Content-Type' => 'application/json',
            ],
        ];

        try {
            $this->httpClient->request('POST', '', HttpOptions::merge($httpOptions, $options))->getContent();
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }
    }

    private function decodeMetadata(string $id, string $metadata): Metadata
    {
        try {
            return new Metadata(json_decode($metadata, true, 512, \JSON_THROW_ON_ERROR));
        } catch (\JsonException $e) {
            throw new RuntimeException(\sprintf('The "metadata" of the document "%s" cannot be decoded from JSON: "%s".', $id, $e->getMessage()), previous: $e);
        }
    }

    private function toClickHouseVector(VectorInterface $vector): string
    {
        return '['.implode(',', $vector->getData()).']';
    }
}
