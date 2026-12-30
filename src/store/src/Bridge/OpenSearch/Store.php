<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\OpenSearch;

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

    /**
     * @param HttpClientInterface $httpClient HTTP client scoped to the OpenSearch instance, see {@see StoreFactory}
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $indexName,
        private readonly string $vectorsField = '_vectors',
        private readonly int $dimensions = 1536,
        private readonly string $metric = 'l2',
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
            'settings' => [
                'index.knn' => true,
            ],
            'mappings' => [
                'properties' => [
                    $this->vectorsField => [
                        'type' => 'knn_vector',
                        'dimension' => $this->dimensions,
                        'space_type' => $this->metric,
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

        return $result['count'] ?? 0;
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
        }, $options[StoreOptions::HTTP_OPTIONS] ?? []);

        $this->assertBulkSucceeded($result);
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

        $result = $this->request('POST', '_bulk', function () use ($ids) {
            foreach ($ids as $id) {
                yield json_encode([
                    'delete' => [
                        '_index' => $this->indexName,
                        '_id' => $id,
                    ],
                ]).\PHP_EOL;
            }
        }, $options[StoreOptions::HTTP_OPTIONS] ?? []);

        $this->assertBulkSucceeded($result);
    }

    /**
     * @param array{http_options?: array<string, mixed>} $options
     */
    public function clear(array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        // "conflicts=proceed" keeps a concurrent write from aborting the deletion halfway through, and
        // the scroll size is raised since OpenSearch defaults to 100, which means a lot of round trips
        $result = $this->request('POST', \sprintf('%s/_delete_by_query?refresh=true&conflicts=proceed&scroll_size=1000', $this->indexName), [
            'query' => [
                'match_all' => new \stdClass(),
            ],
        ], $options[StoreOptions::HTTP_OPTIONS] ?? []);

        // a delete-by-query is answered with 200 even when deleting individual documents failed
        if (\is_array($result['failures'] ?? null) && [] !== $result['failures']) {
            throw new RuntimeException(\sprintf('Failed to delete %d document(s) while clearing the "%s" index.', \count($result['failures']), $this->indexName));
        }
    }

    /**
     * @param array{http_options?: array<string, mixed>} $options
     */
    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        try {
            $response = $this->httpClient->request('GET', \sprintf('%s/_doc/%s', $this->indexName, rawurlencode($id)), $options[StoreOptions::HTTP_OPTIONS] ?? []);

            if (404 === $response->getStatusCode() && false === (json_decode($response->getContent(false), true)['found'] ?? null)) {
                return null;
            }

            return $this->convertToVectorDocument($response->toArray());
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }
    }

    public function supports(string $queryClass): bool
    {
        return \in_array($queryClass, [VectorQuery::class, SimilarQuery::class], true);
    }

    /**
     * @param array{
     *     limit?: positive-int,
     *     k?: positive-int,
     * } $options The "k" option sets the number of neighbors searched per shard and defaults to "limit"
     */
    public function query(QueryInterface $query, array $options = []): iterable
    {
        if ($query instanceof SimilarQuery) {
            if (isset($options['k'])) {
                // the document itself is one of the "k" nearest documents
                ++$options['k'];
            }

            yield from $this->querySimilar($query, $options);

            return;
        }

        if (!$query instanceof VectorQuery) {
            throw new UnsupportedQueryTypeException($query::class, $this);
        }

        $limit = $options['limit'] ?? 100;

        $vector = $query->getVector();
        $documents = $this->request('POST', \sprintf('%s/_search', $this->indexName), [
            'size' => $limit,
            'query' => [
                'knn' => [
                    $this->vectorsField => [
                        'vector' => $vector->getData(),
                        'k' => $options['k'] ?? $limit,
                    ],
                ],
            ],
        ], $options[StoreOptions::HTTP_OPTIONS] ?? []);

        foreach ($documents['hits']['hits'] as $document) {
            yield $this->convertToVectorDocument($document);
        }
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
     * @param array<string, mixed>          $httpOptions
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, \Closure|array $payload = [], array $httpOptions = []): array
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
            return $this->httpClient->request($method, $path, HttpOptions::merge($httpOptions, $finalOptions))->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }
    }

    /**
     * A bulk request is answered with 200 even when individual operations failed.
     *
     * @param array{
     *     errors?: bool,
     *     items?: list<array<string, array{
     *         _id?: string,
     *         error?: array{type?: string, reason?: string, caused_by?: array{type?: string, reason?: string}},
     *     }>>,
     * } $result
     */
    private function assertBulkSucceeded(array $result): void
    {
        if (true !== ($result['errors'] ?? false)) {
            return;
        }

        $items = $result['items'] ?? [];
        $failures = [];
        foreach ($items as $item) {
            $operation = current($item);
            if (false !== $operation && isset($operation['error'])) {
                $failures[] = $operation;
            }
        }

        $message = \sprintf('Failed to process %d of %d bulk operation(s) on the "%s" index', \count($failures), \count($items), $this->indexName);

        if ([] !== $failures) {
            $error = $failures[0]['error'];
            $message .= \sprintf(', first error for document "%s": [%s] %s', $failures[0]['_id'] ?? '', $error['type'] ?? 'unknown', $error['reason'] ?? 'no reason given');

            if (isset($error['caused_by'])) {
                $message .= \sprintf(' (caused by [%s] %s)', $error['caused_by']['type'] ?? 'unknown', $error['caused_by']['reason'] ?? 'no reason given');
            }
        }

        throw new RuntimeException($message);
    }

    /**
     * @param array{
     *     '_id'?: string,
     *     '_source': array<string, mixed>,
     *     '_score'?: float,
     * } $document
     */
    private function convertToVectorDocument(array $document): VectorDocumentInterface
    {
        $id = $document['_id'] ?? throw new InvalidArgumentException('Missing "_id" field in the document data.');

        $vector = !\array_key_exists($this->vectorsField, $document['_source']) || null === $document['_source'][$this->vectorsField]
            ? new NullVector()
            : new Vector($document['_source'][$this->vectorsField]);

        return new VectorDocument($id, $vector, new Metadata(json_decode($document['_source']['metadata'], true)), $document['_score'] ?? null);
    }
}
