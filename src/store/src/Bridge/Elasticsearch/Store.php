<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Elasticsearch;

use Symfony\AI\Platform\Vector\NullVector;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\RuntimeException;
use Symfony\AI\Store\Exception\UnsupportedQueryTypeException;
use Symfony\AI\Store\HttpExceptionConverter;
use Symfony\AI\Store\ManagedStoreInterface;
use Symfony\AI\Store\Query\QueryInterface;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\AI\Store\SimilarQueryTrait;
use Symfony\AI\Store\StoreInterface;
use Symfony\AI\Store\StoreOptions;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class Store implements ManagedStoreInterface, StoreInterface
{
    use SimilarQueryTrait;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $indexName,
        private readonly string $vectorsField = '_vectors',
        private readonly int $dimensions = 1536,
        private readonly string $metric = 'cosine',
    ) {
    }

    public function setup(array $options = []): void
    {
        if ([] !== $options) {
            throw new InvalidArgumentException('No supported options.');
        }

        if (200 === $this->getIndexStatusCode()) {
            return;
        }

        $this->request('PUT', $this->indexName, [
            'mappings' => [
                'properties' => [
                    $this->vectorsField => [
                        'type' => 'dense_vector',
                        'dims' => $this->dimensions,
                        'similarity' => $this->metric,
                    ],
                ],
            ],
        ]);
    }

    public function drop(array $options = []): void
    {
        if (404 === $this->getIndexStatusCode()) {
            throw new InvalidArgumentException(\sprintf('The index "%s" does not exist.', $this->indexName));
        }

        $this->request('DELETE', $this->indexName);
    }

    public function count(): int
    {
        $result = $this->request('GET', \sprintf('%s/_count', $this->indexName));

        $count = $result['count'] ?? null;
        if (!\is_int($count)) {
            return 0;
        }

        return max(0, $count);
    }

    public function add(VectorDocumentInterface|array $documents, array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        if ($documents instanceof VectorDocumentInterface) {
            $documents = [$documents];
        }

        $documentToIndex = fn (VectorDocumentInterface $document): array => [
            'index' => [
                '_index' => $this->indexName,
                '_id' => $document->getId(),
            ],
        ];

        $documentToPayload = fn (VectorDocumentInterface $document): array => [
            $this->vectorsField => $document->getVector()->getData(),
            'metadata' => json_encode($document->getMetadata()->getArrayCopy()),
        ];

        $result = $this->request('POST', '_bulk', static function () use ($documents, $documentToIndex, $documentToPayload) {
            foreach ($documents as $document) {
                yield json_encode($documentToIndex($document)).\PHP_EOL.json_encode($documentToPayload($document)).\PHP_EOL;
            }
        });

        $this->assertBulkSucceeded($result);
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

        $documentToDelete = fn (string $id): array => [
            'delete' => [
                '_index' => $this->indexName,
                '_id' => $id,
            ],
        ];

        $result = $this->request('POST', '_bulk', static function () use ($ids, $documentToDelete) {
            foreach ($ids as $id) {
                yield json_encode($documentToDelete($id)).\PHP_EOL;
            }
        });

        $this->assertBulkSucceeded($result);
    }

    public function clear(array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        // "conflicts=proceed" keeps a concurrent write from aborting the deletion halfway through,
        // which would leave the store with an arbitrary subset of its documents removed
        $result = $this->request('POST', \sprintf('%s/_delete_by_query?refresh=true&conflicts=proceed', $this->indexName), [
            'query' => [
                'match_all' => new \stdClass(),
            ],
        ]);

        // a delete-by-query is answered with 200 even when deleting individual documents failed
        if (\is_array($result['failures'] ?? null) && [] !== $result['failures']) {
            throw new RuntimeException(\sprintf('Failed to delete %d document(s) while clearing the "%s" index.', \count($result['failures']), $this->indexName));
        }
    }

    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        // "fields" returns the vector on every version, while "_source" leaves it out since Elasticsearch 9.2
        $hits = $this->searchHits([
            'query' => ['ids' => ['values' => [$id]]],
            'fields' => [$this->vectorsField],
            'size' => 1,
        ]);

        $hit = $hits[0] ?? null;
        if (null === $hit) {
            return null;
        }

        $source = $hit['_source'] ?? null;
        if (!\is_array($source)) {
            throw new InvalidArgumentException('Missing "_source" field in the document data.');
        }

        $fields = $hit['fields'] ?? null;
        $source[$this->vectorsField] = \is_array($fields) ? ($fields[$this->vectorsField] ?? null) : null;

        return $this->convertToVectorDocument(['_id' => $hit['_id'] ?? null, '_source' => $source]);
    }

    public function supports(string $queryClass): bool
    {
        return \in_array($queryClass, [VectorQuery::class, SimilarQuery::class], true);
    }

    public function query(QueryInterface $query, array $options = []): iterable
    {
        if ($query instanceof SimilarQuery) {
            if (\is_int($options['limit'] ?? null) && \is_int($options['num_candidates'] ?? null)) {
                // the vector query fetches one more document, and rejects fewer candidates than documents
                $options['num_candidates'] = max($options['num_candidates'], $options['limit'] + 1);
            }

            yield from $this->querySimilar($query, $options);

            return;
        }

        if (!$query instanceof VectorQuery) {
            throw new UnsupportedQueryTypeException($query::class, $this);
        }

        $vector = $query->getVector();

        $k = $options['limit'] ?? 100;
        if (!\is_int($k)) {
            throw new InvalidArgumentException('The "limit" option must be an integer.');
        }

        $numCandidates = $options['num_candidates'] ?? max($k * 2, 100);
        if (!\is_int($numCandidates)) {
            throw new InvalidArgumentException('The "num_candidates" option must be an integer.');
        }

        $payload = [
            'knn' => [
                'field' => $this->vectorsField,
                'query_vector' => $vector->getData(),
                'k' => $k,
                'num_candidates' => $numCandidates,
            ],
        ];

        // the hits are capped by "size", which defaults to 10
        if (isset($options['limit'])) {
            $payload['size'] = $k;
        }

        foreach ($this->searchHits($payload) as $document) {
            yield $this->convertToVectorDocument($document);
        }
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<array<mixed>>
     */
    private function searchHits(array $payload): array
    {
        $documents = $this->request('POST', \sprintf('%s/_search', $this->indexName), $payload);

        $hits = $documents['hits'] ?? null;
        if (!\is_array($hits)) {
            throw new RuntimeException('The Elasticsearch search response is malformed.');
        }

        $innerHits = $hits['hits'] ?? null;
        if (!\is_array($innerHits)) {
            throw new RuntimeException('The Elasticsearch search response does not contain a result set.');
        }

        $documents = [];
        foreach ($innerHits as $document) {
            if (!\is_array($document)) {
                throw new RuntimeException('The Elasticsearch search response contains an invalid hit.');
            }

            $documents[] = $document;
        }

        return $documents;
    }

    private function getIndexStatusCode(): int
    {
        try {
            return $this->httpClient->request('HEAD', $this->indexName)->getStatusCode();
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }
    }

    /**
     * @param \Closure|array<string, mixed> $payload
     *
     * @return array<mixed>
     */
    private function request(string $method, string $path, \Closure|array $payload = []): array
    {
        $finalOptions = [];

        if (\is_array($payload) && [] !== $payload) {
            $finalOptions['json'] = $payload;
        }

        if ($payload instanceof \Closure) {
            $finalOptions = [
                'headers' => [
                    'Content-Type' => 'application/x-ndjson',
                ],
                'body' => $payload(),
            ];
        }

        try {
            return $this->httpClient->request($method, $path, $finalOptions)->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }
    }

    /**
     * A bulk request is answered with 200 even when individual operations failed.
     *
     * @param array<mixed> $result
     */
    private function assertBulkSucceeded(array $result): void
    {
        if (true !== ($result['errors'] ?? false)) {
            return;
        }

        $items = \is_array($result['items'] ?? null) ? $result['items'] : [];
        $failures = [];
        foreach ($items as $item) {
            $operation = \is_array($item) ? current($item) : false;
            if (\is_array($operation) && \is_array($operation['error'] ?? null)) {
                $failures[] = $operation;
            }
        }

        $message = \sprintf('Failed to process %d of %d bulk operation(s) on the "%s" index', \count($failures), \count($items), $this->indexName);

        if ([] !== $failures) {
            $id = $failures[0]['_id'] ?? '';
            $message .= \sprintf(', first error for document "%s": %s', \is_string($id) ? $id : '', $this->describeError($failures[0]['error']));

            $cause = $failures[0]['error']['caused_by'] ?? null;
            if (\is_array($cause)) {
                $message .= \sprintf(' (caused by %s)', $this->describeError($cause));
            }
        }

        throw new RuntimeException($message.'.');
    }

    /**
     * @param array<mixed> $error
     */
    private function describeError(array $error): string
    {
        $type = $error['type'] ?? null;
        $reason = $error['reason'] ?? null;

        return \sprintf('[%s] %s', \is_string($type) ? $type : 'unknown', \is_string($reason) ? $reason : 'no reason given');
    }

    /**
     * @param array<mixed> $document
     */
    private function convertToVectorDocument(array $document): VectorDocumentInterface
    {
        $id = $document['_id'] ?? throw new InvalidArgumentException('Missing "_id" field in the document data.');
        if (!\is_string($id)) {
            throw new InvalidArgumentException('The document "_id" field must be a string.');
        }

        $source = $document['_source'] ?? null;
        if (!\is_array($source)) {
            throw new InvalidArgumentException('Missing "_source" field in the document data.');
        }

        $rawVector = $source[$this->vectorsField] ?? null;
        if (null === $rawVector) {
            $vector = new NullVector();
        } else {
            if (!\is_array($rawVector)) {
                throw new InvalidArgumentException('The document vector must be an array of numbers.');
            }

            $components = [];
            foreach ($rawVector as $component) {
                if (!\is_int($component) && !\is_float($component)) {
                    throw new InvalidArgumentException('The document vector must contain only numbers.');
                }

                $components[] = (float) $component;
            }

            $vector = new Vector($components);
        }

        $rawMetadata = $source['metadata'] ?? null;
        if (!\is_string($rawMetadata)) {
            throw new InvalidArgumentException('The document metadata must be a JSON encoded string.');
        }

        $metadata = json_decode($rawMetadata, true);
        if (!\is_array($metadata)) {
            throw new InvalidArgumentException('The document metadata is not a valid JSON object.');
        }

        $normalizedMetadata = [];
        foreach ($metadata as $key => $value) {
            if (!\is_string($key)) {
                throw new InvalidArgumentException('The document metadata must be keyed by strings.');
            }

            $normalizedMetadata[$key] = $value;
        }

        $score = $document['_score'] ?? null;
        if (null !== $score && !\is_int($score) && !\is_float($score)) {
            throw new InvalidArgumentException('The document "_score" field must be a number.');
        }

        return new VectorDocument(
            Uuid::fromString($id),
            $vector,
            new Metadata($normalizedMetadata),
            null === $score ? null : (float) $score,
        );
    }
}
