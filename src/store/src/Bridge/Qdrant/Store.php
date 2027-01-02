<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Qdrant;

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
use Symfony\AI\Store\StoreInterface;
use Symfony\AI\Store\StoreOptions;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 */
final class Store implements ManagedStoreInterface, StoreInterface
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $collectionName,
        private readonly int $dimensions = 1536,
        private readonly string $metric = 'Cosine',
        private readonly bool $async = false,
    ) {
    }

    public function setup(array $options = []): void
    {
        if ([] !== $options) {
            throw new InvalidArgumentException('No supported options.');
        }

        $collectionExistResponse = $this->request('GET', \sprintf('collections/%s/exists', $this->collectionName));

        if ($collectionExistResponse['result']['exists']) {
            return;
        }

        $this->request('PUT', \sprintf('collections/%s', $this->collectionName), [
            'vectors' => [
                'size' => $this->dimensions,
                'distance' => $this->metric,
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

        $this->request(
            'PUT',
            \sprintf('collections/%s/points', $this->collectionName),
            [
                'points' => \array_map(static fn (VectorDocumentInterface $document): array => [
                    'id' => $document->getId(),
                    'vector' => $document->getVector()->getData(),
                    // an empty array would be sent as a list, which Qdrant rejects
                    'payload' => (object) $document->getMetadata()->getArrayCopy(),
                ], $documents),
            ],
            ['wait' => $this->async ? 'false' : 'true'],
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

        $this->request(
            'POST',
            \sprintf('collections/%s/points/delete', $this->collectionName),
            [
                'points' => $ids,
            ],
            ['wait' => $this->async ? 'false' : 'true'],
        );
    }

    public function clear(array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        $this->request(
            'POST',
            \sprintf('collections/%s/points/delete', $this->collectionName),
            [
                'filter' => [
                    'must' => [],
                ],
            ],
            ['wait' => $this->async ? 'false' : 'true'],
        );
    }

    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        try {
            $response = $this->httpClient->request('POST', \sprintf('collections/%s/points', $this->collectionName), [
                'json' => [
                    'ids' => [$this->toPointId($id)],
                    'with_payload' => true,
                    'with_vector' => true,
                ],
            ]);

            // a point id is an unsigned integer or a uuid, so no point has another id
            if ($this->isError($response, 400, 'is not a valid point ID')) {
                return null;
            }

            $result = $response->toArray()['result'];
            if ([] === $result) {
                return null;
            }

            return $this->convertToVectorDocument($result[0]);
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
     *     filter?: array<string, mixed>,
     *     limit?: positive-int,
     *     offset?: positive-int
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

        $response = $this->request('POST', \sprintf('collections/%s/points/query', $this->collectionName), $this->createQueryPayload($query->getVector()->getData(), $options));

        foreach ($response['result']['points'] as $item) {
            yield $this->convertToVectorDocument($item);
        }
    }

    public function drop(array $options = []): void
    {
        $this->request('DELETE', \sprintf('collections/%s', $this->collectionName));
    }

    public function count(): int
    {
        // the collection info reports an estimated "points_count" derived from segment metadata,
        // so the dedicated count endpoint is asked for an exact figure instead
        $response = $this->request(
            'POST',
            \sprintf('collections/%s/points/count', $this->collectionName),
            ['exact' => true],
        );

        return $response['result']['count'] ?? 0;
    }

    /**
     * Qdrant reads the vector of the point itself, and leaves that point out of the results.
     *
     * @param array{
     *     filter?: array<string, mixed>,
     *     limit?: positive-int,
     *     offset?: positive-int
     * } $options
     *
     * @return iterable<VectorDocumentInterface>
     */
    private function querySimilar(SimilarQuery $query, array $options): iterable
    {
        try {
            $response = $this->httpClient->request('POST', \sprintf('collections/%s/points/query', $this->collectionName), [
                'json' => $this->createQueryPayload($this->toPointId($query->getId()), $options),
            ]);

            if ($this->isError($response, 404, 'No point with id') || $this->isError($response, 400, 'Expected some form of vector, id')) {
                return;
            }

            $points = $response->toArray()['result']['points'];
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }

        foreach ($points as $item) {
            yield $this->convertToVectorDocument($item);
        }
    }

    /**
     * @param list<float>|int|string $query a vector, or the id of a point
     * @param array{
     *     filter?: array<string, mixed>,
     *     limit?: positive-int,
     *     offset?: positive-int
     * } $options
     *
     * @return array<string, mixed>
     */
    private function createQueryPayload(array|int|string $query, array $options): array
    {
        $payload = [
            'query' => $query,
            'with_payload' => true,
            'with_vector' => true,
        ];

        if (isset($options['filter'])) {
            $payload['filter'] = $options['filter'];
        }

        if (\array_key_exists('limit', $options)) {
            $payload['limit'] = $options['limit'];
        }

        if (\array_key_exists('offset', $options)) {
            $payload['offset'] = $options['offset'];
        }

        return $payload;
    }

    /**
     * Qdrant only accepts an integer id as an integer.
     */
    private function toPointId(string $id): int|string
    {
        return (string) (int) $id === $id ? (int) $id : $id;
    }

    private function isError(ResponseInterface $response, int $statusCode, string $message): bool
    {
        return $statusCode === $response->getStatusCode() && str_contains(json_decode($response->getContent(false), true)['status']['error'] ?? '', $message);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $queryParameters
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $endpoint, array $payload = [], array $queryParameters = []): array
    {
        try {
            return $this->httpClient->request($method, $endpoint, [
                'query' => $queryParameters,
                'json' => $payload,
            ])->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function convertToVectorDocument(array $data): VectorDocumentInterface
    {
        $id = $data['id'] ?? throw new InvalidArgumentException('Missing "id" field in the document data.');

        $vector = !\array_key_exists('vector', $data) || null === $data['vector']
            ? new NullVector()
            : new Vector($data['vector']);

        return new VectorDocument(
            id: $id,
            vector: $vector,
            metadata: new Metadata($data['payload']),
            score: $data['score'] ?? null
        );
    }
}
