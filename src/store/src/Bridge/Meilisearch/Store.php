<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Meilisearch;

use Symfony\AI\Platform\Vector\NullVector;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\UnsupportedQueryTypeException;
use Symfony\AI\Store\HttpExceptionConverter;
use Symfony\AI\Store\ManagedStoreInterface;
use Symfony\AI\Store\Query\HybridQuery;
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
     * @param string $embedder        The name of the embedder where vectors are stored
     * @param string $vectorFieldName The name of the field in the index that contains the vector
     * @param float  $semanticRatio   The ratio between semantic (vector) and full-text search (0.0 to 1.0)
     *                                - 0.0 = 100% full-text search
     *                                - 0.5 = balanced hybrid search
     *                                - 1.0 = 100% semantic search (vector only)
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $indexName,
        private readonly string $embedder = 'default',
        private readonly string $vectorFieldName = '_vectors',
        private readonly int $dimensions = 1536,
        private readonly float $semanticRatio = 1.0,
    ) {
        if ($semanticRatio < 0.0 || $semanticRatio > 1.0) {
            throw new InvalidArgumentException(\sprintf('The semantic ratio must be between 0.0 and 1.0, "%s" given.', $semanticRatio));
        }
    }

    public function setup(array $options = []): void
    {
        if ([] !== $options) {
            throw new InvalidArgumentException('No supported options.');
        }

        $this->request('POST', 'indexes', [
            'uid' => $this->indexName,
            'primaryKey' => 'id',
        ]);

        $this->request('PATCH', \sprintf('indexes/%s/settings', $this->indexName), [
            'embedders' => [
                $this->embedder => [
                    'source' => 'userProvided',
                    'dimensions' => $this->dimensions,
                ],
            ],
        ]);
    }

    public function add(VectorDocumentInterface|array $documents, array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        if ($documents instanceof VectorDocumentInterface) {
            $documents = [$documents];
        }

        $this->request('PUT', \sprintf('indexes/%s/documents', $this->indexName), \array_map(
            $this->convertToIndexableArray(...), $documents)
        );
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

        $this->request('POST', \sprintf('indexes/%s/documents/delete-batch', $this->indexName), $ids);
    }

    public function clear(array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        $this->request('DELETE', \sprintf('indexes/%s/documents', $this->indexName), []);
    }

    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        try {
            $response = $this->httpClient->request('GET', \sprintf('indexes/%s/documents/%s', $this->indexName, rawurlencode($id)), [
                'query' => ['retrieveVectors' => 'true'],
            ]);

            if (404 === $response->getStatusCode() && 'document_not_found' === (json_decode($response->getContent(false), true)['code'] ?? null)) {
                return null;
            }

            return $this->convertToVectorDocument($response->toArray());
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }
    }

    public function supports(string $queryClass): bool
    {
        return \in_array($queryClass, [
            VectorQuery::class,
            HybridQuery::class,
            SimilarQuery::class,
        ], true);
    }

    public function query(QueryInterface $query, array $options = []): iterable
    {
        if ($query instanceof SimilarQuery) {
            yield from $this->querySimilar($query, $options);

            return;
        }

        if ($query instanceof HybridQuery) {
            $vector = $query->getVector();
            $text = $query->getText();
            $semanticRatio = $options['semanticRatio'] ?? $query->getSemanticRatio();
        } elseif ($query instanceof VectorQuery) {
            $vector = $query->getVector();
            $text = '';
            $semanticRatio = $options['semanticRatio'] ?? $this->semanticRatio;
        } else {
            throw new UnsupportedQueryTypeException($query::class, $this);
        }

        if ($semanticRatio < 0.0 || $semanticRatio > 1.0) {
            throw new InvalidArgumentException(\sprintf('The semantic ratio must be between 0.0 and 1.0, "%s" given.', $semanticRatio));
        }

        $payload = [
            'q' => $text,
            'vector' => $vector->getData(),
            'showRankingScore' => true,
            'retrieveVectors' => true,
            'hybrid' => [
                'embedder' => $this->embedder,
                'semanticRatio' => $semanticRatio,
            ],
        ];

        if (isset($options['limit'])) {
            $payload['limit'] = $options['limit'];
        }

        $result = $this->request('POST', \sprintf('indexes/%s/search', $this->indexName), $payload);

        foreach ($result['hits'] as $item) {
            yield $this->convertToVectorDocument($item);
        }
    }

    public function drop(array $options = []): void
    {
        $this->request('DELETE', \sprintf('indexes/%s', $this->indexName), []);
    }

    public function count(): int
    {
        $result = $this->request('GET', \sprintf('indexes/%s/stats', $this->indexName), []);

        return $result['numberOfDocuments'] ?? 0;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $endpoint, array $payload): array
    {
        try {
            return $this->httpClient->request($method, $endpoint, [
                'json' => $payload,
            ])->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function convertToIndexableArray(VectorDocumentInterface $document): array
    {
        return array_merge([
            'id' => $document->getId(),
            $this->vectorFieldName => [
                $this->embedder => [
                    'embeddings' => $document->getVector()->getData(),
                    'regenerate' => false,
                ],
            ],
        ], $document->getMetadata()->getArrayCopy());
    }

    /**
     * @param array<string, mixed> $data
     */
    private function convertToVectorDocument(array $data): VectorDocumentInterface
    {
        $id = $data['id'] ?? throw new InvalidArgumentException('Missing "id" field in the document data.');
        // Meilisearch returns a list of embeddings per embedder, as a document may have none or several
        $embedding = $data[$this->vectorFieldName][$this->embedder]['embeddings'][0] ?? null;
        $vector = null === $embedding ? new NullVector() : new Vector($embedding);

        $score = $data['_rankingScore'] ?? null;

        unset($data['id'], $data[$this->vectorFieldName], $data['_rankingScore']);

        return new VectorDocument($id, $vector, new Metadata($data), $score);
    }
}
