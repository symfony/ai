<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Redis;

use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Platform\Vector\VectorInterface;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\RuntimeException;
use Symfony\AI\Store\Exception\UnsupportedQueryTypeException;
use Symfony\AI\Store\ManagedStoreInterface;
use Symfony\AI\Store\Query\QueryInterface;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\AI\Store\SimilarQueryTrait;
use Symfony\AI\Store\StoreInterface;
use Symfony\AI\Store\StoreOptions;

/**
 * @author Grégoire Pineau <lyrixx@lyrixx.info>
 */
final class Store implements ManagedStoreInterface, StoreInterface
{
    use SimilarQueryTrait;

    /**
     * @param 'FLAT'|'HNSW' $indexMethod
     * @param list<string>  $extraSchema
     */
    public function __construct(
        private readonly \Redis $redis,
        private readonly string $indexName,
        private readonly string $keyPrefix = 'vector:',
        private readonly Metric $metric = Metric::Cosine,
        private readonly int $dimensions = 1536,
        private readonly string $indexMethod = 'FLAT',
        private readonly array $extraSchema = [],
    ) {
    }

    public function setup(array $options = []): void
    {
        if ([] !== $options) {
            throw new InvalidArgumentException('No supported options.');
        }

        $this->redis->clearLastError();

        // Create the index with vector field for JSON documents
        try {
            $this->redis->rawCommand(
                'FT.CREATE', $this->indexName, 'ON', 'JSON',
                'PREFIX', '1', $this->keyPrefix,
                'SCHEMA',
                '$.id', 'AS', 'id', 'TEXT',
                '$.embedding', 'AS', 'embedding', 'VECTOR', $this->indexMethod, '6', 'TYPE', 'FLOAT32', 'DIM', $this->dimensions, 'DISTANCE_METRIC', $this->metric->value,
                ...$this->extraSchema,
            );
        } catch (\RedisException $e) {
            if (!str_contains($e->getMessage(), 'Index already exists')) {
                throw new RuntimeException(\sprintf('Failed to create Redis index: "%s".', $e->getMessage()), previous: $e);
            }
        }

        $this->redis->clearLastError();
    }

    public function drop(array $options = []): void
    {
        try {
            $this->redis->rawCommand('FT.DROPINDEX', $this->indexName);
        } catch (\RedisException $e) {
            if (!str_contains($e->getMessage(), 'Unknown Index name')) {
                throw new RuntimeException(\sprintf('Failed to drop Redis index: "%s".', $e->getMessage()), previous: $e);
            }
        }
    }

    public function count(): int
    {
        try {
            $result = $this->redis->rawCommand('FT.SEARCH', $this->indexName, '*', 'LIMIT', 0, 0);
        } catch (\RedisException $e) {
            throw new RuntimeException(\sprintf('Failed to count documents in Redis: "%s".', $e->getMessage()), previous: $e);
        }

        if (!\is_array($result) || !isset($result[0])) {
            return 0;
        }

        return (int) $result[0];
    }

    public function add(VectorDocumentInterface|array $documents, array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        if ($documents instanceof VectorDocumentInterface) {
            $documents = [$documents];
        }

        $this->redis->clearLastError();

        $pipeline = $this->redis->multi(\Redis::PIPELINE);

        foreach ($documents as $document) {
            $key = $this->keyPrefix.$document->getId();
            $data = [
                'id' => $document->getId(),
                'metadata' => $document->getMetadata()->getArrayCopy(),
                'embedding' => $document->getVector()->getData(),
            ];

            $pipeline->rawCommand('JSON.SET', $key, '$', json_encode($data, \JSON_THROW_ON_ERROR));
        }

        $pipeline->exec();

        if ($error = $this->redis->getLastError()) {
            $e = new \RedisException($error);
            throw new RuntimeException(\sprintf('Failed to add documents to Redis: "%s".', $e->getMessage()), 0, $e);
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

        $this->redis->clearLastError();

        $keys = \array_map(fn ($id) => $this->keyPrefix.$id, $ids);

        $this->redis->del($keys);

        if ($error = $this->redis->getLastError()) {
            $e = new \RedisException($error);
            throw new RuntimeException(\sprintf('Failed to remove documents from Redis: "%s".', $e->getMessage()), 0, $e);
        }
    }

    public function clear(array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        $this->redis->clearLastError();

        // Only the documents are deleted, the index definition created by setup() is kept intact.
        // SCAN may return an empty batch while the cursor is not exhausted yet, so the loop runs
        // until the cursor is back to 0 instead of stopping on the first empty batch.
        $iterator = null;

        do {
            $keys = $this->redis->scan($iterator, $this->keyPrefix.'*', 1000);

            if (\is_array($keys) && [] !== $keys) {
                $this->redis->unlink($keys);
            }
        } while ($iterator > 0);

        if ($error = $this->redis->getLastError()) {
            $e = new \RedisException($error);
            throw new RuntimeException(\sprintf('Failed to clear documents from Redis: "%s".', $e->getMessage()), 0, $e);
        }
    }

    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        try {
            $json = $this->redis->rawCommand('JSON.GET', $this->keyPrefix.$id, '$');
        } catch (\RedisException $e) {
            throw new RuntimeException(\sprintf('Failed to find document in Redis: "%s".', $e->getMessage()), 0, $e);
        }

        if (false === $json) {
            return null;
        }

        // a JSONPath returns the matching values wrapped in an array
        $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR)[0];

        return new VectorDocument(
            id: $data['id'],
            vector: new Vector($data['embedding']),
            metadata: new Metadata($data['metadata']),
        );
    }

    public function supports(string $queryClass): bool
    {
        return \in_array($queryClass, [VectorQuery::class, SimilarQuery::class], true);
    }

    /**
     * @param array{limit?: positive-int, maxScore?: float, where?: string} $options
     *
     * @return VectorDocumentInterface[]
     */
    public function query(QueryInterface $query, array $options = []): iterable
    {
        if ($query instanceof SimilarQuery) {
            yield from $this->querySimilar($query, $options);

            return;
        }

        if (!$query instanceof VectorQuery) {
            throw new UnsupportedQueryTypeException($query::class, $this);
        }

        $limit = $options['limit'] ?? 5;
        $maxScore = $options['maxScore'] ?? null;
        $whereFilter = $options['where'] ?? '*';

        $queryString = "({$whereFilter}) => [KNN {$limit} @embedding \$query_vector AS vector_score]";

        try {
            $results = $this->redis->rawCommand(
                'FT.SEARCH',
                $this->indexName,
                $queryString,
                'PARAMS', 2, 'query_vector', $this->toRedisVector($query->getVector()),
                'RETURN', 4, '$.id', '$.metadata', '$.embedding', 'vector_score',
                'SORTBY', 'vector_score', 'ASC',
                'LIMIT', 0, $limit,
                'DIALECT', 2
            );
        } catch (\RedisException $e) {
            throw new RuntimeException(\sprintf('Failed to execute query: "%s".', $e->getMessage()), 0, $e);
        }

        if (!\is_array($results) || \count($results) < 2) {
            return [];
        }

        // Parse results (first element is the total count, ignored)
        for ($i = 1, $count = \count($results); $i + 1 < $count; $i += 2) {
            // $docKey = $results[$i];
            $docData = $results[$i + 1];

            // Convert flat array to associative array
            $data = [];
            for ($j = 0; $j < \count($docData); $j += 2) {
                $fieldName = $docData[$j];
                $fieldValue = $docData[$j + 1] ?? null;

                if (\is_string($fieldValue) && json_validate($fieldValue)) {
                    $fieldValue = json_decode($fieldValue, true);
                }

                $data[$fieldName] = $fieldValue;
            }

            if (!isset($data['$.id'], $data['vector_score'])) {
                continue;
            }

            $score = (float) $data['vector_score'];

            // Apply max score filter if specified
            if (null !== $maxScore && $score > $maxScore) {
                continue;
            }

            yield new VectorDocument(
                id: $data['$.id'],
                vector: new Vector($data['$.embedding'] ?? []),
                metadata: new Metadata($data['$.metadata'] ?? []),
                score: $score,
            );
        }
    }

    private function toRedisVector(VectorInterface $vector): string
    {
        $data = $vector->getData();
        $bytes = '';
        foreach ($data as $value) {
            $bytes .= pack('f', $value);
        }

        return $bytes;
    }
}
