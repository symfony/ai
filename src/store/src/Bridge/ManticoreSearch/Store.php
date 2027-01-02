<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\ManticoreSearch;

use Symfony\AI\Platform\Vector\NullVector;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\UnsupportedQueryTypeException;
use Symfony\AI\Store\HttpExceptionConverter;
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
     * @param HttpClientInterface $httpClient HTTP client scoped to the ManticoreSearch instance, see {@see StoreFactory}
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $table,
        private readonly string $field = '_vectors',
        private readonly string $type = 'hnsw',
        private readonly string $metric = 'cosine',
        private readonly int $dimensions = 1536,
        private readonly string $quantization = '8bit',
    ) {
    }

    public function setup(array $options = []): void
    {
        if ([] !== $options) {
            throw new InvalidArgumentException('No supported options.');
        }

        // uuid needs to be a string attribute, not a text field, since documents are removed by
        // an "equals" filter on it, which Manticore Search does not support on stored text fields
        $this->request('cli', \sprintf(
            "CREATE TABLE %s (uuid STRING, metadata JSON, %s FLOAT_VECTOR KNN_TYPE='%s' KNN_DIMS='%s' HNSW_SIMILARITY='%s' QUANTIZATION='%s')",
            $this->table, $this->field, $this->type, $this->dimensions, $this->metric, $this->quantization,
        ));
    }

    public function drop(array $options = []): void
    {
        $this->request('cli', \sprintf('DROP TABLE %s', $this->table));
    }

    public function count(): int
    {
        $result = $this->request('sql', \sprintf('SELECT COUNT(*) AS cnt FROM %s', $this->table));

        return (int) ($result[0]['data'][0]['cnt'] ?? 0);
    }

    /**
     * @throws \Random\RandomException {@see random_int()}
     */
    public function add(VectorDocumentInterface|array $documents, array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        if ($documents instanceof VectorDocumentInterface) {
            $documents = [$documents];
        }

        $payload = \array_map(
            fn (VectorDocumentInterface $document): array => [
                'insert' => [
                    'table' => $this->table,
                    'id' => random_int(0, \PHP_INT_MAX),
                    'doc' => [
                        'uuid' => $document->getId(),
                        $this->field => $document->getVector()->getData(),
                        'metadata' => json_encode($document->getMetadata()->getArrayCopy()),
                    ],
                ],
            ],
            $documents,
        );

        $this->request('bulk', static function () use ($payload) {
            foreach ($payload as $document) {
                yield json_encode($document).\PHP_EOL;
            }
        });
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

        // ManticoreSearch doesn't have a limit on the number of IDs per DELETE request
        // But we'll chunk them for better performance and to avoid potential issues
        $chunksIds = array_chunk($ids, 1000);

        foreach ($chunksIds as $chunkIds) {
            $payload = \array_map(
                fn (string $id): array => [
                    'delete' => [
                        'table' => $this->table,
                        'query' => ['equals' => ['uuid' => $id]],
                    ],
                ],
                $chunkIds,
            );

            $this->request('bulk', static function () use ($payload) {
                foreach ($payload as $delete) {
                    yield json_encode($delete).\PHP_EOL;
                }
            });
        }
    }

    public function clear(array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        $this->request('cli', \sprintf('TRUNCATE TABLE %s', $this->table));
    }

    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        $documents = $this->request('search', [
            'table' => $this->table,
            'query' => ['equals' => ['uuid' => $id]],
            'limit' => 1,
        ]);

        $document = $documents['hits']['hits'][0] ?? null;
        if (null === $document) {
            return null;
        }

        return $this->convertToVectorDocument($document);
    }

    public function supports(string $queryClass): bool
    {
        return \in_array($queryClass, [VectorQuery::class, SimilarQuery::class], true);
    }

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
        $payload = [
            'table' => $this->table,
            'knn' => [
                'field' => $this->field,
                'query' => $vector->getData(),
                'k' => $options['limit'] ?? 250,
                'ef' => $options['ef'] ?? 1000,
            ],
        ];

        // the hits are capped by "limit", which defaults to 20
        if (isset($options['limit'])) {
            $payload['limit'] = $options['limit'];
        }

        $documents = $this->request('search', $payload);

        foreach ($documents['hits']['hits'] as $item) {
            yield $this->convertToVectorDocument($item);
        }
    }

    /**
     * @param \Closure|array<string, mixed>|string $query
     *
     * @return array<string, mixed>
     */
    private function request(string $route, \Closure|array|string $query): array
    {
        $options = match ($route) {
            'cli' => [
                'body' => $query,
            ],
            'sql' => [
                'body' => ['mode' => 'raw', 'query' => $query],
            ],
            'bulk' => [
                'headers' => [
                    'Content-Type' => 'application/x-ndjson',
                ],
                'body' => $query(),
            ],
            'search' => [
                'json' => $query,
            ],
            default => throw new InvalidArgumentException(\sprintf('The endpoint "%s" is not supported', $route)),
        };

        try {
            $response = $this->httpClient->request('POST', $route, $options);

            return 'cli' === $route ? [
                'result' => $response->getContent(),
            ] : $response->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }
    }

    /**
     * @param array{
     *     _id: int,
     *     _score: int,
     *     _knn_dist?: float,
     *     _source: array<string, mixed>,
     * } $data
     */
    private function convertToVectorDocument(array $data): VectorDocumentInterface
    {
        $payload = $data['_source'];

        if (!\array_key_exists('uuid', $payload)) {
            throw new InvalidArgumentException('Missing "uuid" field in the document data.');
        }

        $vector = !\array_key_exists($this->field, $payload) || null === $payload[$this->field]
            ? new NullVector()
            : new Vector($payload[$this->field]);

        return new VectorDocument(
            id: $payload['uuid'],
            vector: $vector,
            metadata: new Metadata($payload['metadata'] ?? []),
            score: $data['_knn_dist'] ?? null
        );
    }
}
