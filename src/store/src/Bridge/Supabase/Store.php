<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Supabase;

use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\RuntimeException;
use Symfony\AI\Store\Exception\UnsupportedQueryTypeException;
use Symfony\AI\Store\HttpOptions;
use Symfony\AI\Store\Query\QueryInterface;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\AI\Store\SimilarQueryTrait;
use Symfony\AI\Store\StoreInterface;
use Symfony\AI\Store\StoreOptions;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Junaid Farooq <ulislam.junaid125@gmail.com>
 *
 * Supabase vector store implementation using REST API and pgvector.
 *
 * This store provides vector storage capabilities through Supabase's REST API
 * with pgvector extension support.
 *
 * This store does not implement {@see ManagedStoreInterface} because Supabase
 * manages schemas through its Dashboard or SQL migrations, not through the REST
 * API. The required table and similarity search function must be created
 * beforehand by the user.
 *
 * @see https://github.com/pgvector/pgvector pgvector extension documentation
 * @see https://supabase.com/docs/guides/ai/vector-columns Supabase vector guide
 */
final class Store implements StoreInterface
{
    use SimilarQueryTrait;

    /**
     * @param HttpClientInterface $httpClient HTTP client scoped to the Supabase instance, see {@see StoreFactory}
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $table = 'documents',
        private readonly string $vectorFieldName = 'embedding',
        private readonly int $dimensions = 1536,
        private readonly string $functionName = 'match_documents',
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

        if (0 === \count($documents)) {
            return;
        }

        $rows = [];

        foreach ($documents as $document) {
            if (\count($document->getVector()->getData()) !== $this->dimensions) {
                continue;
            }

            $rows[] = [
                'id' => $document->getId(),
                $this->vectorFieldName => $document->getVector()->getData(),
                'metadata' => $document->getMetadata()->getArrayCopy(),
            ];
        }

        $chunkSize = 200;

        foreach (array_chunk($rows, $chunkSize) as $chunk) {
            $response = $this->httpClient->request(
                'POST',
                \sprintf('rest/v1/%s', $this->table),
                HttpOptions::merge($options[StoreOptions::HTTP_OPTIONS] ?? [], [
                    'headers' => $this->getHeaders() + ['Prefer' => 'resolution=merge-duplicates'],
                    'json' => $chunk,
                ])
            );

            if ($response->getStatusCode() >= 400) {
                throw new RuntimeException('Supabase insert failed: '.$response->getContent(false));
            }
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

        if (0 === \count($ids)) {
            return;
        }

        // Supabase REST API supports batch deletes using the 'in' filter
        // We'll chunk the ids to avoid potential URL length limits
        $chunkSize = 200;

        foreach (array_chunk($ids, $chunkSize) as $chunk) {
            $idsString = implode(',', \array_map(static fn ($id) => '"'.str_replace('"', '""', $id).'"', $chunk));

            $response = $this->httpClient->request(
                'DELETE',
                \sprintf('rest/v1/%s', $this->table),
                HttpOptions::merge($options[StoreOptions::HTTP_OPTIONS] ?? [], [
                    'headers' => $this->getHeaders(),
                    'query' => [
                        'id' => \sprintf('in.(%s)', $idsString),
                    ],
                ])
            );

            if ($response->getStatusCode() >= 400) {
                throw new RuntimeException('Supabase delete failed: '.$response->getContent(false));
            }
        }
    }

    /**
     * @param array{http_options?: array<string, mixed>} $options
     */
    public function clear(array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        // PostgREST refuses a DELETE without filter. Only the "is" operator treats "null" as SQL NULL,
        // every other one binds it as the string "null" - which fails to cast on a uuid or bigint id.
        $response = $this->httpClient->request(
            'DELETE',
            \sprintf('rest/v1/%s', $this->table),
            HttpOptions::merge($options[StoreOptions::HTTP_OPTIONS] ?? [], [
                'headers' => $this->getHeaders(),
                'query' => [
                    'id' => 'not.is.null',
                ],
            ])
        );

        if ($response->getStatusCode() >= 400) {
            throw new RuntimeException('Supabase clear failed: '.$response->getContent(false));
        }
    }

    /**
     * @param array{http_options?: array<string, mixed>} $options
     */
    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        $response = $this->httpClient->request(
            'GET',
            \sprintf('rest/v1/%s', $this->table),
            HttpOptions::merge($options[StoreOptions::HTTP_OPTIONS] ?? [], [
                'headers' => $this->getHeaders(),
                'query' => [
                    'select' => \sprintf('id,%s,metadata', $this->vectorFieldName),
                    'id' => 'eq.'.$id,
                ],
            ])
        );

        // 22P02 is raised by an id that does not cast to the type of the id column, so no record has it
        if (400 === $response->getStatusCode() && '22P02' === (json_decode($response->getContent(false), true)['code'] ?? null)) {
            return null;
        }

        if ($response->getStatusCode() >= 400) {
            throw new RuntimeException('Supabase find failed: '.$response->getContent(false));
        }

        $records = json_decode($response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        if ([] === $records) {
            return null;
        }

        return $this->createVectorDocument($records[0]);
    }

    public function supports(string $queryClass): bool
    {
        return \in_array($queryClass, [VectorQuery::class, SimilarQuery::class], true);
    }

    /**
     * @param array{
     *      limit?: int,
     *      min_score?: float,
     *      http_options?: array<string, mixed>
     *  } $options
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
        if (\count($vector->getData()) !== $this->dimensions) {
            throw new InvalidArgumentException("Vector dimension mismatch: expected {$this->dimensions}.");
        }

        $matchCount = $options['limit'] ?? 10;
        $threshold = $options['min_score'] ?? 0.0;

        $response = $this->httpClient->request(
            'POST',
            \sprintf('rest/v1/rpc/%s', $this->functionName),
            HttpOptions::merge($options[StoreOptions::HTTP_OPTIONS] ?? [], [
                'headers' => $this->getHeaders(),
                'json' => [
                    'query_embedding' => $vector->getData(),
                    'match_count' => $matchCount,
                    'match_threshold' => $threshold,
                ],
            ])
        );

        if ($response->getStatusCode() >= 400) {
            throw new RuntimeException('Supabase query failed: '.$response->getContent(false));
        }

        $records = json_decode($response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        foreach ($records as $record) {
            if (!isset($record['id'], $record[$this->vectorFieldName], $record['metadata'], $record['score']) || !\is_string($record['id'])) {
                continue;
            }

            yield $this->createVectorDocument($record, (float) $record['score']);
        }
    }

    public function count(): int
    {
        $response = $this->httpClient->request(
            'GET',
            \sprintf('rest/v1/%s?select=count', $this->table),
            [
                'headers' => [
                    'Prefer' => 'count=exact',
                ],
            ]
        );

        $countHeader = $response->getHeaders()['content-range'][0] ?? '';

        if (preg_match('/\/(\d+)$/', $countHeader, $matches)) {
            return (int) $matches[1];
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function createVectorDocument(array $record, ?float $score = null): VectorDocumentInterface
    {
        $embedding = \is_array($record[$this->vectorFieldName]) ? $record[$this->vectorFieldName] : json_decode($record[$this->vectorFieldName] ?? '{}', true, 512, \JSON_THROW_ON_ERROR);
        $metadata = \is_array($record['metadata']) ? $record['metadata'] : json_decode($record['metadata'] ?? '{}', true, 512, \JSON_THROW_ON_ERROR);

        return new VectorDocument(
            id: $record['id'],
            vector: new Vector($embedding),
            metadata: new Metadata($metadata),
            score: $score,
        );
    }

    /**
     * @return array<string, string>
     */
    private function getHeaders(): array
    {
        return [
            'Content-Type' => 'application/json',
        ];
    }
}
