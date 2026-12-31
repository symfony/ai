<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Pinecone;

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

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class Store implements ManagedStoreInterface, StoreInterface
{
    use SimilarQueryTrait;

    private const API_VERSION = '2026-07';

    private ?string $resolvedIndexHost = null;

    /**
     * @param array<string, mixed>                   $filter
     * @param 'cosine'|'euclidean'|'dotproduct'|null $metric
     * @param string|null                            $indexHost       URL of the index, looked up through the control plane when null
     * @param string                                 $controlPlaneUrl URL of the Pinecone control plane
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly string $indexName,
        private readonly ?string $namespace = null,
        private readonly array $filter = [],
        private readonly int $limit = 3,
        private readonly int $dimensions = 1536,
        private readonly ?string $metric = null,
        private readonly ?string $cloud = null,
        private readonly ?string $region = null,
        private readonly ?string $indexHost = null,
        private readonly string $controlPlaneUrl = 'https://api.pinecone.io',
    ) {
    }

    public function setup(array $options = []): void
    {
        if ([] !== $options) {
            throw new InvalidArgumentException('No supported options.');
        }

        $this->request('POST', $this->controlPlaneUrl().'/indexes', [
            'name' => $this->indexName,
            'deployment' => [
                'deployment_type' => 'managed',
                'cloud' => $this->cloud ?? 'aws',
                'region' => $this->region ?? 'us-west-2',
            ],
            // A schema with only the "_values" field creates a vector index, served by the "/vectors" endpoints
            'schema' => [
                'fields' => [
                    '_values' => [
                        'type' => 'dense_vector',
                        'dimension' => $this->dimensions,
                        'metric' => $this->metric ?? 'cosine',
                    ],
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

        $vectors = [];
        foreach ($documents as $document) {
            $vector = [
                'id' => (string) $document->getId(),
                'values' => $document->getVector()->getData(),
            ];

            $metadata = $document->getMetadata()->getArrayCopy();
            if ([] !== $metadata) {
                $vector['metadata'] = $metadata;
            }

            $vectors[] = $vector;
        }

        if ([] === $vectors) {
            return;
        }

        $payload = ['vectors' => $vectors];
        if (null !== $namespace = $this->namespace()) {
            $payload['namespace'] = $namespace;
        }

        $this->request('POST', $this->indexUrl().'/vectors/upsert', $payload);
    }

    /**
     * @param array{
     *     deleteAll?: bool,
     *     http_options?: array<string, mixed>,
     * } $options
     */
    public function remove(string|array $ids, array $options = []): void
    {
        if ([] !== array_diff(array_keys($options), ['deleteAll', StoreOptions::HTTP_OPTIONS])) {
            throw new InvalidArgumentException('Only the "deleteAll" option is supported.');
        }

        if (\is_string($ids)) {
            $ids = [$ids];
        }

        if ($options['deleteAll'] ?? false) {
            $this->deleteVectors(['deleteAll' => true]);

            return;
        }

        // The API allows a maximum of 1000 ids per request
        foreach (array_chunk($ids, 1000) as $chunkIds) {
            $this->deleteVectors(['ids' => $chunkIds]);
        }
    }

    public function clear(array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        $this->deleteVectors(['deleteAll' => true]);
    }

    /**
     * @param array{namespace?: string} $options
     */
    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        $query = ['ids' => $id];
        if (null !== $namespace = $this->namespace($options)) {
            $query['namespace'] = $namespace;
        }

        $result = $this->request('GET', $this->indexUrl().'/vectors/fetch', query: $query);

        $vector = $result['vectors'][$id] ?? null;
        if (null === $vector) {
            return null;
        }

        return new VectorDocument(
            id: $vector['id'],
            vector: new Vector($vector['values']),
            metadata: new Metadata($vector['metadata'] ?? []),
        );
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

        $payload = [
            'vector' => $query->getVector()->getData(),
            'topK' => $options['limit'] ?? $this->limit,
            'includeMetadata' => $options['includeMetadata'] ?? true,
            'includeValues' => $options['includeValues'] ?? false,
        ];

        if (null !== $namespace = $this->namespace($options)) {
            $payload['namespace'] = $namespace;
        }

        $filter = $options['filter'] ?? $this->filter;
        if ([] !== $filter) {
            $payload['filter'] = $filter;
        }

        $result = $this->request('POST', $this->indexUrl().'/query', $payload);

        foreach ($result['matches'] ?? [] as $match) {
            $vector = isset($match['values']) && [] !== $match['values']
                ? new Vector($match['values'])
                : new NullVector();

            yield new VectorDocument(
                id: $match['id'],
                vector: $vector,
                metadata: new Metadata($match['metadata'] ?? []),
                score: $match['score'],
            );
        }
    }

    public function drop(array $options = []): void
    {
        $this->request('DELETE', $this->controlPlaneUrl().'/indexes/'.rawurlencode($this->indexName));

        $this->resolvedIndexHost = null;
    }

    public function count(): int
    {
        // Pinecone Local rejects the request without a body, and an empty array would be encoded as "[]"
        $stats = $this->request('POST', $this->indexUrl().'/describe_index_stats', new \stdClass());

        if (null !== $namespace = $this->namespace()) {
            return $stats['namespaces'][$namespace]['vectorCount'] ?? 0;
        }

        return $stats['totalVectorCount'] ?? 0;
    }

    /**
     * @param array{ids?: list<string>, deleteAll?: bool} $payload
     */
    private function deleteVectors(array $payload): void
    {
        if (null !== $namespace = $this->namespace()) {
            $payload['namespace'] = $namespace;
        }

        $this->request('POST', $this->indexUrl().'/vectors/delete', $payload);
    }

    /**
     * @param array{namespace?: string} $options
     */
    private function namespace(array $options = []): ?string
    {
        $namespace = $options['namespace'] ?? $this->namespace;
        if (null === $namespace || '' === $namespace) {
            return null;
        }

        return $namespace;
    }

    private function controlPlaneUrl(): string
    {
        return rtrim($this->controlPlaneUrl, '/');
    }

    private function indexUrl(): string
    {
        if (null !== $this->indexHost) {
            return rtrim($this->indexHost, '/');
        }

        if (null !== $this->resolvedIndexHost) {
            return $this->resolvedIndexHost;
        }

        $index = $this->request('GET', $this->controlPlaneUrl().'/indexes/'.rawurlencode($this->indexName));

        $host = $index['host'] ?? throw new RuntimeException(\sprintf('The host of the Pinecone index "%s" is unknown.', $this->indexName));

        // Pinecone Local reports the host without a scheme, so the one of the control plane is used
        if (!str_contains($host, '://')) {
            $host = (parse_url($this->controlPlaneUrl, \PHP_URL_SCHEME) ?: 'https').'://'.$host;
        }

        return $this->resolvedIndexHost = rtrim($host, '/');
    }

    /**
     * @param array<string, mixed>|\stdClass|null $payload
     * @param array<string, string>               $query
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $url, array|\stdClass|null $payload = null, array $query = []): array
    {
        $options = [
            'headers' => [
                'Api-Key' => $this->apiKey,
                'X-Pinecone-Api-Version' => self::API_VERSION,
            ],
        ];

        if (null !== $payload) {
            $options['json'] = $payload;
        }

        if ([] !== $query) {
            $options['query'] = $query;
        }

        try {
            $content = $this->httpClient->request($method, $url, $options)->getContent();

            // Deleting an index has no body, and Pinecone Local answers deleting vectors with an empty JSON string
            if ('' === $content) {
                return [];
            }

            $data = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);

            return \is_array($data) ? $data : [];
        } catch (HttpClientExceptionInterface|\JsonException $e) {
            throw HttpExceptionConverter::convert($e);
        }
    }
}
