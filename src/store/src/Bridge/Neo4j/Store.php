<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Neo4j;

use Symfony\AI\Platform\Vector\NullVector;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\RuntimeException;
use Symfony\AI\Store\Exception\UnsupportedQueryTypeException;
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
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 */
final class Store implements ManagedStoreInterface, StoreInterface
{
    use SimilarQueryTrait;

    private const BATCH_SIZE = 10000;

    /**
     * @param HttpClientInterface $httpClient HTTP client scoped to the Neo4j instance, see {@see StoreFactory}
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $databaseName,
        private readonly string $vectorIndexName,
        private readonly string $nodeName,
        private readonly string $embeddingsField = 'embeddings',
        private readonly int $dimensions = 1536,
        private readonly string $metric = 'cosine',
        private readonly bool $quantization = false,
    ) {
    }

    public function setup(array $options = []): void
    {
        $this->request('POST', \sprintf('db/%s/query/v2', $this->databaseName), [
            'statement' => \sprintf(
                'CREATE VECTOR INDEX %s IF NOT EXISTS FOR (n:%s) ON n.%s OPTIONS { indexConfig: {`vector.dimensions`: %d, `vector.similarity_function`: "%s", `vector.quantization.enabled`: %s}}',
                $this->vectorIndexName, $this->nodeName, $this->embeddingsField, $this->dimensions, $this->metric, $this->quantization ? 'true' : 'false',
            ),
        ]);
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

        foreach ($documents as $document) {
            $this->request('POST', \sprintf('db/%s/query/v2', $this->databaseName), [
                'statement' => \sprintf('CREATE (n:%s {id: $id, metadata: $metadata, %s: $embeddings}) RETURN n', $this->nodeName, $this->embeddingsField),
                'parameters' => [
                    'id' => $document->getId(),
                    'metadata' => json_encode($document->getMetadata()->getArrayCopy()),
                    'embeddings' => $document->getVector()->getData(),
                ],
            ], $options[StoreOptions::HTTP_OPTIONS] ?? []);
        }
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

        $this->request('POST', \sprintf('db/%s/query/v2', $this->databaseName), [
            'statement' => \sprintf('MATCH (n:%s) WHERE n.id IN $ids DELETE n', $this->nodeName),
            'parameters' => [
                'ids' => $ids,
            ],
        ], $options[StoreOptions::HTTP_OPTIONS] ?? []);
    }

    /**
     * @param array{batch_size?: int, http_options?: array<string, mixed>} $options
     */
    public function clear(array $options = []): void
    {
        // Deleting every node in one transaction runs out of heap on larger stores, so the deletion is
        // committed in batches. This requires an implicit transaction, which "db/{name}/query/v2" is.
        $this->request('POST', \sprintf('db/%s/query/v2', $this->databaseName), [
            'statement' => \sprintf(
                'MATCH (n:`%s`) CALL (n) { DETACH DELETE n } IN TRANSACTIONS OF %d ROWS',
                $this->nodeName,
                $this->getBatchSize($options),
            ),
        ], $options[StoreOptions::HTTP_OPTIONS] ?? []);
    }

    /**
     * @param array{http_options?: array<string, mixed>} $options
     */
    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        $response = $this->request('POST', \sprintf('db/%s/query/v2', $this->databaseName), [
            'statement' => \sprintf('MATCH (n:%s) WHERE n.id IN $ids RETURN n LIMIT 1', $this->nodeName),
            'parameters' => [
                // an integer id is stored as an integer, which is not equal to its string in Cypher
                'ids' => (string) (int) $id === $id ? [$id, (int) $id] : [$id],
            ],
        ], $options[StoreOptions::HTTP_OPTIONS] ?? []);

        $item = $response['data']['values'][0] ?? null;
        if (null === $item) {
            return null;
        }

        return $this->convertToVectorDocument($item);
    }

    public function supports(string $queryClass): bool
    {
        return \in_array($queryClass, [VectorQuery::class, SimilarQuery::class], true);
    }

    /**
     * @param array{limit?: positive-int, http_options?: array<string, mixed>} $options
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

        $vector = $query->getVector();
        $response = $this->request('POST', \sprintf('db/%s/query/v2', $this->databaseName), [
            'statement' => \sprintf('CALL db.index.vector.queryNodes("%s", $limit, $vectors) YIELD node, score RETURN node, score', $this->vectorIndexName),
            'parameters' => [
                'limit' => $options['limit'] ?? 5,
                'vectors' => $vector->getData(),
            ],
        ], $options[StoreOptions::HTTP_OPTIONS] ?? []);

        foreach ($response['data']['values'] as $item) {
            yield $this->convertToVectorDocument($item);
        }
    }

    /**
     * @param array{batch_size?: int} $options
     */
    public function drop(array $options = []): void
    {
        // the database can hold other data, so only the store's nodes are deleted
        $this->clear($options);

        $this->request('POST', \sprintf('db/%s/query/v2', $this->databaseName), [
            'statement' => \sprintf('DROP INDEX %s IF EXISTS', $this->vectorIndexName),
        ]);
    }

    public function count(): int
    {
        $response = $this->request('POST', \sprintf('db/%s/query/v2', $this->databaseName), [
            'statement' => \sprintf('MATCH (n:%s) RETURN count(n) AS count', $this->nodeName),
        ]);

        return $response['data']['values'][0][0] ?? 0;
    }

    /**
     * @param array{batch_size?: int, http_options?: array<string, mixed>} $options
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

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $httpOptions
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $payload = [], array $httpOptions = []): array
    {
        try {
            $result = $this->httpClient->request($method, $path, HttpOptions::merge($httpOptions, [
                'json' => $payload,
            ]))->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }

        // the Query API answers with 202 whether the statement succeeded or not, the failure is in the body
        if (\is_array($result['errors'] ?? null) && [] !== $result['errors']) {
            $messages = \array_map(
                static fn (mixed $error): string => \is_array($error) && \is_string($error['message'] ?? null) ? $error['message'] : 'Unknown error',
                $result['errors'],
            );

            throw new RuntimeException(\sprintf('Neo4j request failed: "%s".', implode('", "', $messages)));
        }

        return $result;
    }

    /**
     * @param array<string|int, mixed> $data
     */
    private function convertToVectorDocument(array $data): VectorDocumentInterface
    {
        $payload = $data[0];

        $id = $payload['properties']['id'] ?? throw new InvalidArgumentException('Missing "id" field in the document data.');

        $vector = !\array_key_exists($this->embeddingsField, $payload['properties']) || null === $payload['properties'][$this->embeddingsField]
            ? new NullVector()
            : new Vector($payload['properties'][$this->embeddingsField]);

        return new VectorDocument(
            id: $id,
            vector: $vector,
            metadata: new Metadata(json_decode($payload['properties']['metadata'], true)),
            score: $data[1] ?? null
        );
    }
}
