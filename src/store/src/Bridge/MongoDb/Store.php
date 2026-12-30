<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\MongoDb;

use MongoDB\Client;
use MongoDB\Collection;
use MongoDB\Driver\Exception\CommandException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Vector\NullVector;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\UnsupportedQueryTypeException;
use Symfony\AI\Store\ManagedStoreInterface;
use Symfony\AI\Store\Query\QueryInterface;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\AI\Store\SimilarQueryTrait;
use Symfony\AI\Store\StoreInterface;
use Symfony\AI\Store\StoreOptions;

/**
 * @see https://www.mongodb.com/docs/atlas/atlas-vector-search/vector-search-overview/
 *
 * For this store you need to create a separate MongoDB Atlas Search index.
 * The index needs to be created with the following settings:
 * {
 *     "fields": [
 *         {
 *             "numDimensions": 1536,
 *             "path": "vector",
 *             "similarity": "euclidean",
 *             "type": "vector"
 *         }
 *     ]
 * }
 *
 * Note, that the `path` key needs to match the $vectorFieldName.
 *
 * For the `similarity` key you can choose between `euclidean`, `cosine` and `dotProduct`.
 * {@see https://www.mongodb.com/docs/atlas/atlas-search/field-types/knn-vector/#define-the-index-for-the-fts-field-type-type}
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class Store implements ManagedStoreInterface, StoreInterface
{
    use SimilarQueryTrait;

    private const TYPE_MAP = ['root' => 'array', 'document' => 'array', 'array' => 'array'];

    /**
     * @param string       $databaseName    The name of the database
     * @param string       $collectionName  The name of the collection
     * @param string       $indexName       The name of the Atlas Search index
     * @param string       $vectorFieldName The name of the field int the index that contains the vector
     * @param bool         $bulkWrite       Use bulk write operations
     * @param int          $dimensions      The number of dimensions of the vectors, used by setup()
     * @param Metric       $metric          The metric of the vector index, used by setup()
     * @param array<mixed> $indexFields     Extra fields of the vector index, like filter fields, used by setup()
     */
    public function __construct(
        private readonly Client $client,
        private readonly string $databaseName,
        private readonly string $collectionName,
        private readonly string $indexName,
        private readonly string $vectorFieldName = 'vector',
        private readonly bool $bulkWrite = false,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly int $dimensions = 1536,
        private readonly Metric $metric = Metric::Euclidean,
        private readonly array $indexFields = [],
    ) {
    }

    public function setup(array $options = []): void
    {
        if ([] !== $options) {
            throw new InvalidArgumentException('No supported options.');
        }

        // Atlas rejects an index definition that indexes the same path twice
        foreach ($this->indexFields as $field) {
            if (\is_array($field) && ($field['path'] ?? null) === $this->vectorFieldName) {
                throw new InvalidArgumentException(\sprintf('The index fields cannot define the vector field "%s", use the "dimensions" and "metric" arguments of the store instead.', $this->vectorFieldName));
            }
        }

        try {
            $this->client->selectDatabase($this->databaseName)->createCollection($this->collectionName);
        } catch (CommandException) {
            // Collection already exists
        }

        try {
            $this->getCollection()->createSearchIndex(
                [
                    'fields' => array_merge([
                        [
                            'numDimensions' => $this->dimensions,
                            'path' => $this->vectorFieldName,
                            'similarity' => $this->metric->value,
                            'type' => 'vector',
                        ],
                    ], $this->indexFields),
                ],
                [
                    'name' => $this->indexName,
                    'type' => 'vectorSearch',
                ],
            );
        } catch (CommandException $e) {
            $this->logger->warning($e->getMessage());
        }
    }

    public function drop(array $options = []): void
    {
        $this->getCollection()->drop();
    }

    public function count(): int
    {
        return $this->getCollection()->countDocuments();
    }

    public function add(VectorDocumentInterface|array $documents, array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        if ($documents instanceof VectorDocumentInterface) {
            $documents = [$documents];
        }

        $operations = [];

        foreach ($documents as $document) {
            $operation = [
                ['_id' => (string) $document->getId()],
                array_filter([
                    'metadata' => $document->getMetadata()->getArrayCopy(),
                    $this->vectorFieldName => $document->getVector()->getData(),
                ]),
                ['upsert' => true], // insert if not exists
            ];

            if ($this->bulkWrite) {
                $operations[] = ['replaceOne' => $operation];
                continue;
            }

            $this->getCollection()->replaceOne(...$operation);
        }

        if ($this->bulkWrite) {
            $this->getCollection()->bulkWrite($operations);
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

        $operations = [];

        foreach ($ids as $id) {
            $operation = [
                ['_id' => $id],
            ];

            if ($this->bulkWrite) {
                $operations[] = ['deleteOne' => $operation];
                continue;
            }

            $this->getCollection()->deleteOne(...$operation);
        }

        if ($this->bulkWrite) {
            $this->getCollection()->bulkWrite($operations);
        }
    }

    public function clear(array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        $this->getCollection()->deleteMany([]);
    }

    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        $result = $this->getCollection()->findOne(['_id' => $id], ['typeMap' => self::TYPE_MAP]);

        if (null === $result) {
            return null;
        }

        return $this->convertToVectorDocument($result);
    }

    public function supports(string $queryClass): bool
    {
        return \in_array($queryClass, [VectorQuery::class, SimilarQuery::class], true);
    }

    /**
     * @param array{
     *     limit?: positive-int,
     *     numCandidates?: positive-int,
     *     filter?: array<mixed>,
     *     minScore?: float,
     *     http_options?: array<string, mixed>,
     * } $options
     */
    public function query(QueryInterface $query, array $options = []): iterable
    {
        if ($query instanceof SimilarQuery) {
            if (isset($options['limit'], $options['numCandidates'])) {
                // the vector query fetches one more document, and rejects fewer candidates than documents
                $options['numCandidates'] = max($options['numCandidates'], $options['limit'] + 1);
            }

            yield from $this->querySimilar($query, $options);

            return;
        }

        if (!$query instanceof VectorQuery) {
            throw new UnsupportedQueryTypeException($query::class, $this);
        }

        $vector = $query->getVector();
        $minScore = null;
        if (\array_key_exists('minScore', $options)) {
            $minScore = $options['minScore'];
            unset($options['minScore']);
        }

        unset($options[StoreOptions::HTTP_OPTIONS]);

        $limit = $options['limit'] ?? 5;

        $pipeline = [
            [
                '$vectorSearch' => array_merge([
                    'index' => $this->indexName,
                    'path' => $this->vectorFieldName,
                    'queryVector' => $vector->getData(),
                    'numCandidates' => max($limit * 2, 200),
                    'limit' => $limit,
                ], $options),
            ],
            [
                '$addFields' => [
                    'score' => ['$meta' => 'vectorSearchScore'],
                ],
            ],
        ];

        if (null !== $minScore) {
            $pipeline[] = [
                '$match' => [
                    'score' => ['$gte' => $minScore],
                ],
            ];
        }

        $results = $this->getCollection()->aggregate(
            $pipeline,
            ['typeMap' => self::TYPE_MAP]
        );

        foreach ($results as $result) {
            yield $this->convertToVectorDocument($result, $result['score']);
        }
    }

    /**
     * @param array<string, mixed> $result
     */
    private function convertToVectorDocument(array $result, ?float $score = null): VectorDocument
    {
        return new VectorDocument(
            id: $result['_id'],
            vector: isset($result[$this->vectorFieldName]) ? new Vector($result[$this->vectorFieldName]) : new NullVector(),
            metadata: new Metadata($result['metadata'] ?? []),
            score: $score,
        );
    }

    private function getCollection(): Collection
    {
        return $this->client->getCollection($this->databaseName, $this->collectionName);
    }
}
