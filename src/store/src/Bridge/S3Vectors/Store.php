<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\S3Vectors;

use AsyncAws\S3Vectors\Enum\DataType;
use AsyncAws\S3Vectors\Enum\DistanceMetric;
use AsyncAws\S3Vectors\S3VectorsClient;
use AsyncAws\S3Vectors\ValueObject\PutInputVector;
use AsyncAws\S3Vectors\ValueObject\VectorDataMemberFloat32;
use Symfony\AI\Platform\Vector\Vector;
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
 * AWS S3 Vectors store implementation using AsyncAws.
 *
 * @author AUH Nahvi <aszenz@gmail.com>
 */
final class Store implements ManagedStoreInterface, StoreInterface
{
    use SimilarQueryTrait;

    private const BATCH_SIZE = 500;
    private const DELETE_MAX_KEYS = 500;

    /**
     * @param array<string, mixed>                $filter
     * @param DistanceMetric::*                   $metric
     * @param DataType::*                         $dataType
     * @param array<string, array<string, mixed>> $metadataConfiguration
     * @param array<string, string>               $tags
     */
    public function __construct(
        private readonly S3VectorsClient $client,
        private readonly string $vectorBucketName,
        private readonly string $indexName,
        private readonly array $filter = [],
        private readonly int $limit = 3,
        private readonly int $dimensions = 1536,
        private readonly string $metric = DistanceMetric::COSINE,
        private readonly string $dataType = DataType::FLOAT_32,
        private readonly array $metadataConfiguration = [],
        private readonly ?string $kmsKeyId = null,
        private readonly array $tags = [],
    ) {
    }

    public function setup(array $options = []): void
    {
        if ([] !== $options) {
            throw new InvalidArgumentException('No supported options.');
        }

        // Create vector bucket if it doesn't exist
        try {
            $this->client->getVectorBucket([
                'vectorBucketName' => $this->vectorBucketName,
            ]);
        } catch (\Exception) {
            $bucketInput = [
                'vectorBucketName' => $this->vectorBucketName,
            ];

            if (null !== $this->kmsKeyId) {
                $bucketInput['encryptionConfiguration'] = [
                    'kmsKeyId' => $this->kmsKeyId,
                ];
            }

            if ([] !== $this->tags) {
                $bucketInput['tags'] = $this->tags;
            }

            $this->client->createVectorBucket($bucketInput);
        }

        // Create index
        $indexInput = [
            'vectorBucketName' => $this->vectorBucketName,
            'indexName' => $this->indexName,
            'dimension' => $this->dimensions,
            'distanceMetric' => $this->metric,
            'dataType' => $this->dataType,
        ];

        if ([] !== $this->metadataConfiguration) {
            $indexInput['metadataConfiguration'] = $this->metadataConfiguration;
        }

        if (null !== $this->kmsKeyId) {
            $indexInput['encryptionConfiguration'] = [
                'kmsKeyId' => $this->kmsKeyId,
            ];
        }

        if ([] !== $this->tags) {
            $indexInput['tags'] = $this->tags;
        }

        $this->client->createIndex($indexInput);
    }

    public function supports(string $queryClass): bool
    {
        return \in_array($queryClass, [VectorQuery::class, SimilarQuery::class], true);
    }

    public function add(VectorDocumentInterface|array $documents, array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        if ($documents instanceof VectorDocumentInterface) {
            $documents = [$documents];
        }

        if ([] === $documents) {
            return;
        }

        $vectors = [];
        foreach ($documents as $document) {
            $vector = [
                'key' => (string) $document->getId(),
                'data' => new VectorDataMemberFloat32(['float32' => $document->getVector()->getData()]),
            ];

            if ([] !== $document->getMetadata()->getArrayCopy()) {
                $vector['metadata'] = $document->getMetadata()->getArrayCopy();
            }

            $vectors[] = PutInputVector::create($vector);
        }

        $this->client->putVectors([
            'vectorBucketName' => $this->vectorBucketName,
            'indexName' => $this->indexName,
            'vectors' => $vectors,
        ]);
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

        $this->client->deleteVectors([
            'vectorBucketName' => $this->vectorBucketName,
            'indexName' => $this->indexName,
            'keys' => $ids,
        ]);
    }

    /**
     * @param array{batch_size?: int} $options
     */
    public function clear(array $options = []): void
    {
        // S3 Vectors has no delete-all operation, so the vectors are listed and deleted page by page. The
        // pagination token must not be carried across those deletes: it encodes a position in the index, and
        // deleting a page moves every later vector towards the start, so resuming at the token skips as many
        // vectors as were just deleted. Listing the first page over and over deletes the index empty instead.
        $batchSize = $this->getBatchSize($options);

        do {
            $result = $this->client->listVectors([
                'vectorBucketName' => $this->vectorBucketName,
                'indexName' => $this->indexName,
                'maxResults' => $batchSize,
            ]);

            $keys = [];
            foreach ($result->getVectors(true) as $vector) {
                $keys[] = $vector->getKey();
            }

            if ([] !== $keys) {
                $this->deleteKeys($keys);
            }
        } while ([] !== $keys);
    }

    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        $result = $this->client->getVectors([
            'vectorBucketName' => $this->vectorBucketName,
            'indexName' => $this->indexName,
            'keys' => [$id],
            'returnData' => true,
            'returnMetadata' => true,
        ]);

        $outputVector = $result->getVectors()[0] ?? null;
        if (null === $outputVector) {
            return null;
        }

        $data = $outputVector->getData();
        if (!$data instanceof VectorDataMemberFloat32) {
            throw new RuntimeException(\sprintf('The S3 Vectors data of the vector "%s" is not float32.', $id));
        }

        return new VectorDocument(
            id: $outputVector->getKey(),
            // @phpstan-ignore argument.type (async-aws types the float32 data as float[] but always builds it as a list)
            vector: new Vector($data->getFloat32()),
            metadata: $this->createMetadata($outputVector->getMetadata()),
        );
    }

    /**
     * @param array{
     *     filter?: array<string, mixed>,
     *     limit?: int,
     *     returnMetadata?: bool,
     *     returnDistance?: bool,
     * } $options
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

        $limit = $options['limit'] ?? $this->limit;
        $input = [
            'vectorBucketName' => $this->vectorBucketName,
            'indexName' => $this->indexName,
            'queryVector' => new VectorDataMemberFloat32(['float32' => $query->getVector()->getData()]),
            'topK' => $limit,
            'filter' => $options['filter'] ?? $this->filter,
            'returnMetadata' => $options['returnMetadata'] ?? true,
            'returnDistance' => $options['returnDistance'] ?? true,
        ];
        $count = 0;

        do {
            $result = $this->client->queryVectors($input);

            foreach ($result->getVectors(true) as $outputVector) {
                yield new VectorDocument(
                    id: $outputVector->getKey(),
                    vector: $query->getVector(),
                    metadata: $this->createMetadata($outputVector->getMetadata()),
                    score: $outputVector->getDistance(),
                );
                ++$count;
            }

            $input['nextToken'] = $result->getNextToken();
        } while (null !== $input['nextToken'] && $count < $limit);
    }

    public function drop(array $options = []): void
    {
        // The bucket can hold the indexes of other stores, setup() only creates it when missing
        $this->client->deleteIndex([
            'vectorBucketName' => $this->vectorBucketName,
            'indexName' => $this->indexName,
        ]);
    }

    public function count(): int
    {
        return iterator_count($this->client->listVectors([
            'vectorBucketName' => $this->vectorBucketName,
            'indexName' => $this->indexName,
        ])->getVectors());
    }

    /**
     * @param bool|string|int|float|list<mixed>|array<string, mixed>|null $metadata
     */
    private function createMetadata(bool|string|int|float|array|null $metadata): Metadata
    {
        /** @var array<string, mixed> $metadataArray */
        $metadataArray = \is_array($metadata) ? $metadata : [];

        return new Metadata($metadataArray);
    }

    /**
     * @param string[] $keys
     */
    private function deleteKeys(array $keys): void
    {
        // DeleteVectors accepts at most 500 keys per call, independently of how many were listed
        foreach (array_chunk($keys, self::DELETE_MAX_KEYS) as $chunk) {
            $this->client->deleteVectors([
                'vectorBucketName' => $this->vectorBucketName,
                'indexName' => $this->indexName,
                'keys' => $chunk,
            ]);
        }
    }

    /**
     * @param array{batch_size?: int} $options
     */
    private function getBatchSize(array $options): int
    {
        if ([] !== array_diff(array_keys($options), ['batch_size', StoreOptions::HTTP_OPTIONS])) {
            throw new InvalidArgumentException('Only the "batch_size" option is supported.');
        }

        $batchSize = $options['batch_size'] ?? self::BATCH_SIZE;

        if ($batchSize < 1) {
            throw new InvalidArgumentException('The "batch_size" option must be a positive integer.');
        }

        return $batchSize;
    }
}
