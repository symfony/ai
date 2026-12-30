<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Typesense;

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

    // the hits are capped by "per_page", which defaults to 10 and can't exceed 250
    private const MAX_LIMIT = 250;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $collection,
        private readonly string $vectorFieldName = '_vectors',
        private readonly int $dimensions = 1536,
    ) {
    }

    public function setup(array $options = []): void
    {
        if ([] !== $options) {
            throw new InvalidArgumentException('No supported options.');
        }

        $this->request('POST', 'collections', [
            'name' => $this->collection,
            'fields' => [
                [
                    'name' => 'id',
                    'type' => 'string',
                ],
                [
                    'name' => $this->vectorFieldName,
                    'type' => 'float[]',
                    'num_dim' => $this->dimensions,
                ],
                [
                    'name' => 'metadata',
                    'type' => 'string',
                ],
            ],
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
            $this->request('POST', \sprintf('collections/%s/documents', $this->collection), $this->convertToIndexableArray($document), $options[StoreOptions::HTTP_OPTIONS] ?? []);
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

        foreach ($ids as $id) {
            if (1 !== preg_match('/^[\w.-]+$/', (string) $id)) {
                throw new InvalidArgumentException(\sprintf('The document id "%s" contains unsupported characters; only letters, digits, "-", "_" and "." are allowed.', $id));
            }
        }

        $this->request('DELETE', \sprintf(
            'collections/%s/documents?filter_by=id:[%s]',
            $this->collection,
            implode(',', $ids),
        ), [], $options[StoreOptions::HTTP_OPTIONS] ?? []);
    }

    /**
     * @param array{http_options?: array<string, mixed>} $options
     */
    public function clear(array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        // "truncate" removes all documents while keeping the collection and its schema in place,
        // in contrast to "filter_by" it does not walk the filter index.
        $this->request('DELETE', \sprintf('collections/%s/documents?truncate=true', $this->collection), [], $options[StoreOptions::HTTP_OPTIONS] ?? []);
    }

    /**
     * @param array{http_options?: array<string, mixed>} $options
     */
    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        try {
            $response = $this->httpClient->request('GET', \sprintf('collections/%s/documents/%s', $this->collection, rawurlencode($id)), $options[StoreOptions::HTTP_OPTIONS] ?? []);

            if (404 === $response->getStatusCode()) {
                // a missing collection is answered with a 404 too, looking it up throws in that case
                $this->request('GET', \sprintf('collections/%s', $this->collection), [], $options[StoreOptions::HTTP_OPTIONS] ?? []);

                return null;
            }

            return $this->convertToVectorDocument(['document' => $response->toArray()]);
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }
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
            // the vector query fetches one more document, as the document itself is left out
            if (\is_int($options['limit'] ?? null) && $options['limit'] >= self::MAX_LIMIT) {
                throw new InvalidArgumentException(\sprintf('The "limit" option must not exceed %d, %d given.', self::MAX_LIMIT - 1, $options['limit']));
            }

            yield from $this->querySimilar($query, $options);

            return;
        }

        if (!$query instanceof VectorQuery) {
            throw new UnsupportedQueryTypeException($query::class, $this);
        }

        $vector = $query->getVector();

        $k = $options['limit'] ?? 10;
        if (!\is_int($k)) {
            throw new InvalidArgumentException('The "limit" option must be an integer.');
        }

        if ($k > self::MAX_LIMIT) {
            throw new InvalidArgumentException(\sprintf('The "limit" option must not exceed %d, %d given.', self::MAX_LIMIT, $k));
        }

        $search = [
            'collection' => $this->collection,
            'q' => '*',
            'vector_query' => \sprintf('%s:([%s], k:%d)', $this->vectorFieldName, implode(', ', $vector->getData()), $k),
        ];

        if (isset($options['limit'])) {
            $search['per_page'] = $k;
        }

        $documents = $this->request('POST', 'multi_search', [
            'searches' => [$search],
        ], $options[StoreOptions::HTTP_OPTIONS] ?? []);

        $results = $documents['results'] ?? null;
        if (!\is_array($results)) {
            throw new RuntimeException('The Typesense search response is malformed.');
        }

        $firstResult = $results[0] ?? null;
        if (!\is_array($firstResult)) {
            throw new RuntimeException('The Typesense search response does not contain a result set.');
        }

        $hits = $firstResult['hits'] ?? null;
        if (!\is_array($hits)) {
            throw new RuntimeException('The Typesense search response does not contain hits.');
        }

        foreach ($hits as $item) {
            if (!\is_array($item)) {
                throw new RuntimeException('The Typesense search response contains an invalid hit.');
            }

            yield $this->convertToVectorDocument($item);
        }
    }

    public function drop(array $options = []): void
    {
        $this->request('DELETE', \sprintf('collections/%s', $this->collection), []);
    }

    public function count(): int
    {
        $result = $this->request('GET', \sprintf('collections/%s', $this->collection), []);

        $count = $result['num_documents'] ?? null;
        if (!\is_int($count)) {
            return 0;
        }

        return max(0, $count);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $httpOptions
     *
     * @return array<mixed>
     */
    private function request(string $method, string $endpoint, array $payload, array $httpOptions = []): array
    {
        try {
            return $this->httpClient->request($method, $endpoint, HttpOptions::merge($httpOptions, [
                'json' => [] !== $payload ? $payload : new \stdClass(),
            ]))->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function convertToIndexableArray(VectorDocumentInterface $document): array
    {
        return [
            'id' => $document->getId(),
            $this->vectorFieldName => $document->getVector()->getData(),
            'metadata' => json_encode($document->getMetadata()->getArrayCopy()),
        ];
    }

    /**
     * @param array<mixed> $data
     */
    private function convertToVectorDocument(array $data): VectorDocumentInterface
    {
        $document = $data['document'] ?? throw new InvalidArgumentException('Missing "document" field in the document data.');
        if (!\is_array($document)) {
            throw new InvalidArgumentException('The "document" field must be an array.');
        }

        $id = $document['id'] ?? throw new InvalidArgumentException('Missing "id" field in the document data.');
        if (!\is_string($id) && !\is_int($id)) {
            throw new InvalidArgumentException('The document "id" field must be a string or an integer.');
        }

        $rawVector = $document[$this->vectorFieldName] ?? null;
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

        $rawMetadata = $document['metadata'] ?? null;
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

        $score = $data['vector_distance'] ?? null;
        if (null !== $score && !\is_int($score) && !\is_float($score)) {
            throw new InvalidArgumentException('The document "vector_distance" field must be a number.');
        }

        return new VectorDocument(
            $id,
            $vector,
            new Metadata($normalizedMetadata),
            null === $score ? null : (float) $score,
        );
    }
}
