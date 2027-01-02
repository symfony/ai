<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\SurrealDb;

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

    private string $authenticationToken = '';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $user,
        #[\SensitiveParameter] private readonly string $password,
        private readonly string $namespace,
        private readonly string $database,
        private readonly string $table = 'vectors',
        private readonly string $vectorFieldName = '_vectors',
        private readonly string $metric = 'cosine',
        private readonly int $dimensions = 1536,
        private readonly bool $isNamespacedUser = false,
    ) {
    }

    /**
     * @param array{
     *     forceDatabaseCreation?: bool,
     * } $options
     */
    public function setup(array $options = []): void
    {
        if (\array_key_exists('forceDatabaseCreation', $options) && $options['forceDatabaseCreation']) {
            $this->request('POST', 'sql', \sprintf(
                'DEFINE NAMESPACE IF NOT EXISTS %s; DEFINE DATABASE IF NOT EXISTS %s;',
                $this->escapeIdentifier($this->namespace), $this->escapeIdentifier($this->database),
            ));
        }

        $this->request('POST', 'sql', \sprintf(
            'DEFINE INDEX %s_vectors ON %s FIELDS %s HNSW DIMENSION %d DIST %s TYPE F32',
            $this->table, $this->table, $this->vectorFieldName, $this->dimensions, $this->metric
        ));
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
            $this->request('POST', \sprintf('key/%s', $this->table), $this->convertToIndexableArray($document), $options[StoreOptions::HTTP_OPTIONS] ?? []);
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

        $recordIds = \array_map(fn (string $id) => \sprintf('%s:%s', $this->table, $this->escapeIdentifier($id)), $ids);
        $this->request('POST', 'sql', \sprintf('DELETE %s;', implode(', ', $recordIds)), $options[StoreOptions::HTTP_OPTIONS] ?? []);
    }

    /**
     * Fails with a transaction conflict while SurrealDB still compacts recent writes into the HNSW index.
     *
     * @param array{http_options?: array<string, mixed>} $options
     *
     * @throws RuntimeException
     */
    public function clear(array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        $this->request('POST', 'sql', \sprintf('DELETE %s;', $this->table), $options[StoreOptions::HTTP_OPTIONS] ?? []);
    }

    /**
     * @param array{http_options?: array<string, mixed>} $options
     */
    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        $recordIds = [\sprintf('%s:%s', $this->table, $this->escapeIdentifier($id))];
        if ((string) (int) $id === $id) {
            // an integer id is stored as an integer, which is another record than its string
            $recordIds[] = \sprintf('%s:%d', $this->table, $id);
        }

        $rows = $this->fetchRows(\sprintf(
            'SELECT id, %s, _metadata FROM %s;',
            $this->vectorFieldName, implode(', ', $recordIds),
        ), $options[StoreOptions::HTTP_OPTIONS] ?? []);

        $row = $rows[0] ?? null;
        if (null === $row) {
            return null;
        }

        return $this->convertToVectorDocument($row);
    }

    public function supports(string $queryClass): bool
    {
        return \in_array($queryClass, [VectorQuery::class, SimilarQuery::class], true);
    }

    /**
     * @param array{limit?: positive-int, ef?: positive-int, http_options?: array<string, mixed>} $options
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
        $vectors = json_encode($vector->getData());
        $limit = $options['limit'] ?? 5;

        // SurrealDB 2 returns at most EF results, whatever the limit
        $ef = max($options['ef'] ?? 40, $limit);

        $rows = $this->fetchRows(\sprintf(
            'SELECT id, %s, _metadata, vector::distance::knn() AS distance FROM %s WHERE %s <|%d,%d|> %s ORDER BY distance;',
            $this->vectorFieldName, $this->table, $this->vectorFieldName, $limit, $ef, $vectors,
        ), $options[StoreOptions::HTTP_OPTIONS] ?? []);

        foreach ($rows as $item) {
            $distance = $item['distance'] ?? null;
            if (!\is_int($distance) && !\is_float($distance)) {
                throw new InvalidArgumentException('The document "distance" field must be a number.');
            }

            yield $this->convertToVectorDocument($item)->withScore((float) $distance);
        }
    }

    public function drop(array $options = []): void
    {
        $this->request('POST', 'sql', \sprintf('REMOVE TABLE IF EXISTS %s;', $this->table));
    }

    public function count(): int
    {
        $results = $this->request('POST', 'sql', \sprintf('SELECT count() FROM %s GROUP ALL;', $this->table));

        $statement = $results[0] ?? null;
        if (!\is_array($statement)) {
            return 0;
        }

        $rows = $statement['result'] ?? null;
        if (!\is_array($rows)) {
            return 0;
        }

        $row = $rows[0] ?? null;
        if (!\is_array($row)) {
            return 0;
        }

        $count = $row['count'] ?? null;
        if (!\is_int($count)) {
            return 0;
        }

        return max(0, $count);
    }

    /**
     * Escapes a value as a backtick-quoted SurrealQL identifier or record key so it
     * cannot break out of its context, even when sourced from untrusted input.
     */
    private function escapeIdentifier(string $value): string
    {
        return '`'.str_replace(['\\', '`'], ['\\\\', '\\`'], $value).'`';
    }

    /**
     * @param array<string, mixed> $httpOptions
     *
     * @return list<array<mixed>>
     */
    private function fetchRows(string $sql, array $httpOptions): array
    {
        $results = $this->request('POST', 'sql', $sql, $httpOptions);

        $statement = $results[0] ?? null;
        if (!\is_array($statement)) {
            throw new RuntimeException('The SurrealDB query response is malformed.');
        }

        $rows = $statement['result'] ?? null;
        if (!\is_array($rows)) {
            throw new RuntimeException('The SurrealDB query response does not contain a result set.');
        }

        $items = [];
        foreach ($rows as $item) {
            if (!\is_array($item)) {
                throw new RuntimeException('The SurrealDB query response contains an invalid row.');
            }

            $items[] = $item;
        }

        return $items;
    }

    /**
     * @param array<string, mixed>|string $payload
     * @param array<string, mixed>        $httpOptions
     *
     * @return array<string|int, mixed>
     */
    private function request(string $method, string $endpoint, array|string $payload, array $httpOptions = []): array
    {
        $this->authenticate($httpOptions);

        $finalPayload = [];

        if (\is_array($payload) && [] !== $payload) {
            $finalPayload = [
                'json' => $payload,
            ];
        }

        if (\is_string($payload)) {
            $finalPayload = [
                'body' => $payload,
            ];
        }

        try {
            $result = $this->httpClient->request($method, $endpoint, HttpOptions::merge($httpOptions, [
                ...$finalPayload,
                'headers' => [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'Surreal-NS' => $this->namespace,
                    'Surreal-DB' => $this->database,
                    'Authorization' => \sprintf('Bearer %s', $this->authenticationToken),
                ],
            ]))->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }

        // a failing statement is answered with 200 and reported per statement in the body
        foreach ($result as $statement) {
            if (\is_array($statement) && isset($statement['status']) && 'OK' !== $statement['status']) {
                $message = $statement['result'] ?? 'Unknown error';

                throw new RuntimeException(\sprintf('SurrealDB statement failed: "%s".', \is_string($message) ? $message : 'Unknown error'));
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function convertToIndexableArray(VectorDocumentInterface $document): array
    {
        return [
            'id' => $document->getId(),
            $this->vectorFieldName => $document->getVector()->getData(),
            '_metadata' => array_merge($document->getMetadata()->getArrayCopy(), [
                '_id' => $document->getId(),
            ]),
        ];
    }

    /**
     * @param array<mixed> $data
     */
    private function convertToVectorDocument(array $data): VectorDocument
    {
        $rawMetadata = $data['_metadata'] ?? null;
        if (!\is_array($rawMetadata)) {
            throw new InvalidArgumentException('Missing "_metadata" field in the document data.');
        }

        $metadata = [];
        foreach ($rawMetadata as $key => $value) {
            if (!\is_string($key)) {
                throw new InvalidArgumentException('The document metadata must be keyed by strings.');
            }

            $metadata[$key] = $value;
        }

        $id = $metadata['_id'] ?? throw new InvalidArgumentException('Missing "id" field in the document data.');
        if (!\is_string($id) && !\is_int($id)) {
            throw new InvalidArgumentException('The document "id" field must be a string or an integer.');
        }

        $rawVector = $data[$this->vectorFieldName] ?? null;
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

        unset($metadata['_id']);

        return new VectorDocument(
            id: $id,
            vector: $vector,
            metadata: new Metadata($metadata),
        );
    }

    /**
     * @param array<string, mixed> $httpOptions
     */
    private function authenticate(array $httpOptions): void
    {
        if ('' !== $this->authenticationToken) {
            return;
        }

        $authenticationPayload = [
            'user' => $this->user,
            'pass' => $this->password,
        ];

        if ($this->isNamespacedUser) {
            $authenticationPayload['ns'] = $this->namespace;
            $authenticationPayload['db'] = $this->database;
        }

        try {
            $payload = $this->httpClient->request('POST', 'signin', HttpOptions::merge($httpOptions, [
                'headers' => [
                    'Accept' => 'application/json',
                ],
                'json' => $authenticationPayload,
            ]))->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw HttpExceptionConverter::convert($e);
        }

        $token = $payload['token'] ?? null;
        if (!\is_string($token)) {
            throw new RuntimeException('The SurrealDB authentication response does not contain a valid token.');
        }

        $this->authenticationToken = $token;
    }
}
