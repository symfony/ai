<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Weaviate;

use Composer\InstalledVersions;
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
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 */
final class Store implements ManagedStoreInterface, StoreInterface
{
    use SimilarQueryTrait;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $collection,
    ) {
    }

    public function setup(array $options = []): void
    {
        if ([] !== $options) {
            throw new InvalidArgumentException('No supported options.');
        }

        if ($this->collectionExists()) {
            return;
        }

        $this->request('POST', 'v1/schema', [
            'class' => $this->collection,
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

        $result = $this->request('POST', 'v1/batch/objects', [
            'fields' => [
                'ALL',
            ],
            'objects' => \array_map($this->convertToIndexableArray(...), $documents),
        ]);

        $this->assertBatchSucceeded($result);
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

        $whereConditions = \array_map(static fn (string $id) => [
            'path' => ['id'],
            'operator' => 'Equal',
            'valueText' => $id,
        ], $ids);

        $this->request('DELETE', 'v1/batch/objects', [
            'match' => [
                'class' => $this->collection,
                'where' => 1 === \count($whereConditions) ? $whereConditions[0] : [
                    'operator' => 'Or',
                    'operands' => $whereConditions,
                ],
            ],
        ]);
    }

    public function clear(array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        // Weaviate's batch delete requires a "where" filter, so a wildcard on the id matches every object of the
        // collection. A single call only deletes up to QUERY_MAXIMUM_RESULTS objects (10.000 by default, but
        // configurable), so it is repeated until the collection reports no objects left to delete.
        do {
            $response = $this->request('DELETE', 'v1/batch/objects', [
                'match' => [
                    'class' => $this->collection,
                    'where' => [
                        'path' => ['id'],
                        'operator' => 'Like',
                        'valueText' => '*',
                    ],
                ],
            ]);

            $results = \is_array($response['results'] ?? null) ? $response['results'] : [];
            $failed = \is_int($results['failed'] ?? null) ? $results['failed'] : 0;
            $successful = \is_int($results['successful'] ?? null) ? $results['successful'] : 0;

            if (0 !== $failed) {
                throw new RuntimeException(\sprintf('Failed to delete %d object(s) while clearing the "%s" collection.', $failed, $this->collection));
            }
        } while (0 !== $successful);
    }

    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        try {
            $response = $this->sendRequest('GET', \sprintf('v1/objects/%s/%s', $this->collection, rawurlencode($id)), []);

            if (404 === $response->getStatusCode()) {
                // a missing collection is answered with a 404 too, looking it up throws in that case
                $this->request('GET', \sprintf('v1/schema/%s', $this->collection), []);

                return null;
            }

            // 601 is the code of an id in path that is not a uuid, which no object can have
            if (422 === $response->getStatusCode() && 601 === (json_decode($response->getContent(false), true)['code'] ?? null)) {
                return null;
            }

            return $this->convertToVectorDocument($response->toArray()['properties']);
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }
    }

    public function supports(string $queryClass): bool
    {
        return \in_array($queryClass, [VectorQuery::class, SimilarQuery::class], true);
    }

    /**
     * @param array{limit?: positive-int} $options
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
        $results = $this->request('POST', 'v1/graphql', [
            'query' => \sprintf('{
                Get {
                    %s (
                        nearVector: {
                            vector: [%s]
                        }%s
                    ) {
                        uuid,
                        vector,
                        _metadata
                    }
                }
            }', $this->getGraphQlName(), implode(', ', $vector->getData()), isset($options['limit']) ? \sprintf(', limit: %d', $options['limit']) : ''),
        ]);

        // Weaviate only knows the properties of a collection once it has stored an object
        if (str_starts_with($results['errors'][0]['message'] ?? '', 'Cannot query field "uuid" on type') && 0 === $this->count()) {
            return;
        }

        $this->assertGraphQlSucceeded($results);

        foreach ($results['data']['Get'][$this->getGraphQlName()] as $item) {
            yield $this->convertToVectorDocument($item);
        }
    }

    public function drop(array $options = []): void
    {
        $this->request('DELETE', \sprintf('v1/schema/%s', $this->collection), []);
    }

    public function count(): int
    {
        $result = $this->request('POST', 'v1/graphql', [
            'query' => \sprintf('{
                Aggregate {
                    %s {
                        meta {
                            count
                        }
                    }
                }
            }', $this->getGraphQlName()),
        ]);

        $this->assertGraphQlSucceeded($result);

        return $result['data']['Aggregate'][$this->getGraphQlName()][0]['meta']['count'] ?? 0;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $endpoint, array $payload): array
    {
        try {
            $response = $this->sendRequest($method, $endpoint, $payload);

            if (200 === $response->getStatusCode() && '' === $response->getContent(false)) {
                return [];
            }

            return $response->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function sendRequest(string $method, string $endpoint, array $payload): ResponseInterface
    {
        $options = [
            'headers' => ['X-Weaviate-Client-Integration' => 'symfony-ai/'.self::resolveVersion()],
        ];

        if ([] !== $payload) {
            $options['json'] = $payload;
        }

        return $this->httpClient->request($method, $endpoint, $options);
    }

    /**
     * Weaviate capitalizes collection names, and only GraphQL is case-sensitive about it.
     */
    private function getGraphQlName(): string
    {
        return ucfirst($this->collection);
    }

    /**
     * A GraphQL request is answered with 200 even when it failed.
     *
     * @param array<string, mixed> $result
     */
    private function assertGraphQlSucceeded(array $result): void
    {
        if (!\is_array($result['errors'] ?? null) || [] === $result['errors']) {
            return;
        }

        throw new RuntimeException(\sprintf('The query on the "%s" collection failed: "%s".', $this->collection, implode('", "', array_column($result['errors'], 'message'))));
    }

    /**
     * A batch request is answered with 200 even when individual objects failed.
     *
     * @param array<mixed> $result
     */
    private function assertBatchSucceeded(array $result): void
    {
        $failures = array_values(array_filter($result, static fn (mixed $object): bool => \is_array($object) && 'FAILED' === ($object['result']['status'] ?? null)));

        if ([] === $failures) {
            return;
        }

        $message = \sprintf('Failed to add %d of %d object(s) to the "%s" collection', \count($failures), \count($result), $this->collection);

        $id = $failures[0]['id'] ?? null;
        $error = $failures[0]['result']['errors']['error'][0]['message'] ?? null;
        if (\is_string($error)) {
            $message .= \sprintf(', first error for object "%s": %s', \is_string($id) ? $id : '', $error);
        }

        throw new RuntimeException($message.'.');
    }

    /**
     * @return array<string, mixed>
     */
    private function convertToIndexableArray(VectorDocumentInterface $document): array
    {
        return [
            'class' => $this->collection,
            'id' => $document->getId(),
            'vector' => $document->getVector()->getData(),
            'properties' => [
                'uuid' => $document->getId(),
                'vector' => $document->getVector()->getData(),
                '_metadata' => json_encode($document->getMetadata()->getArrayCopy()),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function convertToVectorDocument(array $data): VectorDocumentInterface
    {
        $id = $data['uuid'] ?? throw new InvalidArgumentException('Missing "id" field in the document data.');

        $vector = !\array_key_exists('vector', $data) || null === $data['vector']
            ? new NullVector()
            : new Vector($data['vector']);

        return new VectorDocument($id, $vector, new Metadata(json_decode($data['_metadata'], true)));
    }

    private static function resolveVersion(): string
    {
        if (!class_exists(InstalledVersions::class) || !InstalledVersions::isInstalled('symfony/ai-weaviate-store')) {
            return 'unknown';
        }

        return ltrim(InstalledVersions::getPrettyVersion('symfony/ai-weaviate-store') ?? 'unknown', 'v');
    }

    private function collectionExists(): bool
    {
        $response = $this->request('GET', 'v1/schema', []);

        if (!isset($response['classes'])) {
            return false;
        }

        foreach ($response['classes'] as $class) {
            if (0 === strcasecmp($class['class'], $this->collection)) {
                return true;
            }
        }

        return false;
    }
}
