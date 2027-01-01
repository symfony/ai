<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\AzureSearch;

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
use Symfony\AI\Store\Query\QueryInterface;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\AI\Store\SimilarQueryTrait;
use Symfony\AI\Store\StoreInterface;
use Symfony\AI\Store\StoreOptions;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class SearchStore implements StoreInterface
{
    use SimilarQueryTrait;

    private const BATCH_SIZE = 1000;
    private const MAX_UNCHANGED_BATCHES = 10;
    private const INDEX_CATCH_UP_DELAY = 200000;

    /**
     * @param string $vectorFieldName The name of the field int the index that contains the vector
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $indexName,
        private readonly string $vectorFieldName = 'vector',
    ) {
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

        $this->request('index', [
            'value' => array_map(fn (VectorDocumentInterface $document): array => array_merge([
                'id' => $document->getId(),
                $this->vectorFieldName => $document->getVector()->getData(),
            ], $document->getMetadata()->getArrayCopy()), $documents),
        ], $options[StoreOptions::HTTP_OPTIONS] ?? []);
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

        $documents = array_map(static fn (string $id): array => [
            'id' => $id,
            '@search.action' => 'delete',
        ], $ids);

        $this->request('index', [
            'value' => $documents,
        ], $options[StoreOptions::HTTP_OPTIONS] ?? []);
    }

    /**
     * @param array{batch_size?: int, http_options?: array<string, mixed>} $options
     */
    public function clear(array $options = []): void
    {
        // Azure AI Search has no delete-all operation, so the documents are searched and deleted batch by
        // batch until the index reports no documents left. Deletions are not visible immediately, so an
        // already deleted document can show up in the search result again - it is simply deleted a second
        // time. Only a batch that does not change at all is treated as the index not catching up, and the
        // store waits for it instead of spinning on the same ids forever.
        $batchSize = $this->getBatchSize($options);
        $previousIds = null;
        $unchangedBatches = 0;

        while (true) {
            $result = $this->request('search', [
                'search' => '*',
                'select' => 'id',
                'top' => $batchSize,
            ], $options[StoreOptions::HTTP_OPTIONS] ?? []);

            $ids = array_column($result['value'], 'id');

            if ([] === $ids) {
                return;
            }

            $this->remove($ids, array_intersect_key($options, [StoreOptions::HTTP_OPTIONS => true]));

            if ($ids !== $previousIds) {
                $unchangedBatches = 0;
            } elseif (++$unchangedBatches >= self::MAX_UNCHANGED_BATCHES) {
                throw new RuntimeException(\sprintf('The "%s" index still returns the same %d document(s) after deleting them repeatedly.', $this->indexName, \count($ids)));
            } else {
                usleep(self::INDEX_CATCH_UP_DELAY);
            }

            $previousIds = $ids;
        }
    }

    /**
     * @param array{http_options?: array<string, mixed>} $options
     */
    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        try {
            $response = $this->httpClient->request('GET', \sprintf('indexes/%s/docs/%s', $this->indexName, rawurlencode($id)), $options[StoreOptions::HTTP_OPTIONS] ?? []);

            if (404 === $response->getStatusCode()) {
                // a missing index is answered with a 404 too, counting its documents throws in that case
                $this->countDocuments($options[StoreOptions::HTTP_OPTIONS] ?? []);

                return null;
            }

            $data = $response->toArray();

            if (null === ($data[$this->vectorFieldName] ?? null)) {
                throw new RuntimeException(\sprintf('The "%s" field of the "%s" index must be retrievable to find a document with its vector.', $this->vectorFieldName, $this->indexName));
            }

            return $this->convertToVectorDocument($data);
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }
    }

    public function supports(string $queryClass): bool
    {
        return \in_array($queryClass, [VectorQuery::class, SimilarQuery::class], true);
    }

    /**
     * @param array{limit?: positive-int, exhaustive?: bool, http_options?: array<string, mixed>} $options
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

        $vectorQuery = [
            'kind' => 'vector',
            'vector' => $query->getVector()->getData(),
            'fields' => $this->vectorFieldName,
            'k' => $options['limit'] ?? 5,
        ];

        // an exhaustive KNN compares the vector with every document instead of using the HNSW graph,
        // which is only worth it to measure the recall of the approximate search
        if ($options['exhaustive'] ?? false) {
            $vectorQuery['exhaustive'] = true;
        }

        $result = $this->request('search', [
            'vectorQueries' => [$vectorQuery],
            // a response has 50 results by default, even with a greater "k"
            'top' => $vectorQuery['k'],
        ], $options[StoreOptions::HTTP_OPTIONS] ?? []);

        foreach ($result['value'] as $item) {
            yield $this->convertToVectorDocument($item);
        }
    }

    public function count(): int
    {
        return $this->countDocuments([]);
    }

    /**
     * @param array<string, mixed> $httpOptions
     */
    private function countDocuments(array $httpOptions): int
    {
        $result = $this->request('search', [
            'search' => '*',
            'top' => 0,
            'count' => true,
        ], $httpOptions);

        return $result['@odata.count'] ?? 0;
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
    private function request(string $endpoint, array $payload, array $httpOptions = []): array
    {
        try {
            $result = $this->httpClient->request('POST', \sprintf('indexes/%s/docs/%s', $this->indexName, $endpoint), HttpOptions::merge($httpOptions, [
                'json' => $payload,
            ]))->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }

        // indexing actions are answered with 207 and a per-document status, so a failed delete or upload
        // does not show up in the status code but only in the body
        $failures = [];
        foreach ($result['value'] ?? [] as $item) {
            if (\is_array($item) && false === ($item['status'] ?? null)) {
                $failures[] = \sprintf('%s: %s', $item['key'] ?? 'unknown', $item['errorMessage'] ?? 'unknown error');
            }
        }

        if ([] !== $failures) {
            throw new RuntimeException(\sprintf('Azure Search request failed for %d document(s): "%s".', \count($failures), implode('", "', $failures)));
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function convertToVectorDocument(array $data): VectorDocumentInterface
    {
        $score = $data['@search.score'] ?? null;

        // add() writes the metadata next to the id and the vector, and a hit also carries @search.* annotations
        $metadata = array_filter(
            $data,
            fn (int|string $key): bool => 'id' !== $key && $this->vectorFieldName !== $key && !str_starts_with((string) $key, '@search.'),
            \ARRAY_FILTER_USE_KEY,
        );

        return new VectorDocument(
            id: $data['id'],
            vector: !\array_key_exists($this->vectorFieldName, $data) || null === $data[$this->vectorFieldName]
                ? new NullVector()
                : new Vector($data[$this->vectorFieldName]),
            metadata: new Metadata($metadata),
            score: \is_int($score) || \is_float($score) ? (float) $score : null,
        );
    }
}
