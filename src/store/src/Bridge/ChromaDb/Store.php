<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\ChromaDb;

use Codewithkyrian\ChromaDB\Client;
use Codewithkyrian\ChromaDB\Embeddings\EmbeddingFunction;
use Codewithkyrian\ChromaDB\Exceptions\ChromaException;
use Codewithkyrian\ChromaDB\Responses\QueryItemsResponse;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\RuntimeException;
use Symfony\AI\Store\Exception\UnsupportedQueryTypeException;
use Symfony\AI\Store\ManagedStoreInterface;
use Symfony\AI\Store\Query\QueryInterface;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\TextQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\AI\Store\SimilarQueryTrait;
use Symfony\AI\Store\StoreInterface;
use Symfony\AI\Store\StoreOptions;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class Store implements ManagedStoreInterface, StoreInterface
{
    use SimilarQueryTrait;

    private const BATCH_SIZE = 1000;
    private const DEFAULT_QUERY_LIMIT = 10;

    public function __construct(
        private readonly Client $client,
        private readonly string $collectionName,
        private readonly ?EmbeddingFunction $embeddingFunction = null,
    ) {
    }

    public function setup(array $options = []): void
    {
        try {
            $this->client->createCollection($this->collectionName);
        } catch (ChromaException $e) {
            throw new RuntimeException(\sprintf('Could not create collection "%s".', $this->collectionName), previous: $e);
        }
    }

    public function drop(array $options = []): void
    {
        try {
            $this->client->deleteCollection($this->collectionName);
        } catch (ChromaException $e) {
            throw new RuntimeException(\sprintf('Could not delete collection "%s".', $this->collectionName), previous: $e);
        }
    }

    public function count(): int
    {
        $collection = $this->client->getOrCreateCollection($this->collectionName);

        return max(0, $collection->count());
    }

    public function add(VectorDocumentInterface|array $documents, array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        if ($documents instanceof VectorDocumentInterface) {
            $documents = [$documents];
        }

        $ids = [];
        $vectors = [];
        $metadata = [];
        $originalDocuments = [];
        foreach ($documents as $document) {
            $ids[] = (string) $document->getId();
            $vectors[] = $document->getVector()->getData();
            $metadataCopy = $document->getMetadata()->getArrayCopy();
            $originalDocuments[] = $document->getMetadata()->getText() ?? '';
            unset($metadataCopy[Metadata::KEY_TEXT]);
            $metadata[] = $metadataCopy;
        }

        $collection = $this->client->getOrCreateCollection($this->collectionName);

        // Chroma merges metadata on upsert, so keys that are gone have to be sent as null to be removed
        $existing = $collection->get(ids: $ids, include: ['metadatas']);
        $existingMetadata = array_combine($existing->ids, $existing->metadatas ?? []);
        foreach ($ids as $i => $id) {
            $metadata[$i] += array_fill_keys(array_keys($existingMetadata[$id] ?? []), null);
            // an empty array would be sent as a list, which Chroma rejects
            $metadata[$i] = [] === $metadata[$i] ? null : $metadata[$i];
        }

        // @phpstan-ignore argument.type (chromadb-php library has incorrect PHPDoc type for $metadatas parameter)
        $collection->upsert($ids, $vectors, $metadata, $originalDocuments);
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

        $collection = $this->client->getOrCreateCollection($this->collectionName);
        $collection->delete(ids: $ids);
    }

    /**
     * @param array{batch_size?: int} $options
     */
    public function clear(array $options = []): void
    {
        $batchSize = $this->getBatchSize($options);
        $collection = $this->client->getOrCreateCollection($this->collectionName);

        // ChromaDb rejects a delete request that carries neither ids nor a filter, so the ids are fetched
        // and deleted page by page - fetching them all at once would load the whole collection into memory
        do {
            $items = $collection->get(limit: $batchSize, include: []);

            if ([] === $items->ids) {
                return;
            }

            $collection->delete(ids: $items->ids);
        } while ($batchSize === \count($items->ids));
    }

    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        $collection = $this->client->getOrCreateCollection($this->collectionName);

        // the text of the document is stored as the Chroma document, not in the metadata
        $items = $collection->get(ids: [$id], include: ['embeddings', 'metadatas', 'documents']);

        if ([] === $items->ids) {
            return null;
        }

        return $this->createDocument($items->ids[0], $items->metadatas[0] ?? null, $items->embeddings[0] ?? null, $items->documents[0] ?? null, null);
    }

    public function supports(string $queryClass): bool
    {
        if (\in_array($queryClass, [VectorQuery::class, SimilarQuery::class], true)) {
            return true;
        }

        // A TextQuery is embedded client-side by the collection's embedding function; without one the
        // ChromaDB client fatals on a null embedding function before a request is ever sent.
        if (TextQuery::class === $queryClass) {
            return null !== $this->embeddingFunction;
        }

        return false;
    }

    /**
     * @param array{where?: array<string, string>, whereDocument?: array<string, mixed>, include?: array<string>, limit?: positive-int} $options
     */
    public function query(QueryInterface $query, array $options = []): iterable
    {
        if (!$this->supports($query::class)) {
            throw new UnsupportedQueryTypeException($query::class, $this);
        }

        return match (true) {
            $query instanceof VectorQuery => $this->queryVector($query, $options),
            $query instanceof TextQuery => $this->queryText($query, $options),
            $query instanceof SimilarQuery => $this->querySimilar($query, $options),
            default => throw new UnsupportedQueryTypeException($query::class, $this),
        };
    }

    /**
     * @param array{batch_size?: int} $options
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
     * @param array{where?: array<string, string>, whereDocument?: array<string, mixed>, include?: array<string>, limit?: positive-int} $options
     *
     * @return iterable<VectorDocumentInterface>
     */
    private function queryVector(VectorQuery $query, array $options): iterable
    {
        $include = $this->buildInclude($options);

        $collection = $this->client->getOrCreateCollection($this->collectionName);
        $queryResponse = $collection->query(
            queryEmbeddings: [$query->getVector()->getData()],
            nResults: $options['limit'] ?? self::DEFAULT_QUERY_LIMIT,
            where: $options['where'] ?? null,
            whereDocument: $options['whereDocument'] ?? null,
            include: $include,
        );

        yield from $this->transformResponse($queryResponse);
    }

    /**
     * @param array{where?: array<string, string>, whereDocument?: array<string, mixed>, include?: array<string>, limit?: positive-int} $options
     *
     * @return iterable<VectorDocumentInterface>
     */
    private function queryText(TextQuery $query, array $options): iterable
    {
        $include = $this->buildInclude($options);

        $collection = $this->client->getOrCreateCollection($this->collectionName, embeddingFunction: $this->embeddingFunction);
        $queryResponse = $collection->query(
            queryTexts: $query->getTexts(),
            nResults: $options['limit'] ?? self::DEFAULT_QUERY_LIMIT,
            where: $options['where'] ?? null,
            whereDocument: $options['whereDocument'] ?? null,
            include: $include,
        );

        yield from $this->transformResponse($queryResponse);
    }

    /**
     * @param array{where?: array<string, string>, whereDocument?: array<string, mixed>, include?: array<string>, limit?: positive-int} $options
     *
     * @return list<string>
     */
    private function buildInclude(array $options): array
    {
        // add() keeps the text of a document as the Chroma document, which a query only returns when asked for
        return array_values(array_unique(array_merge(['embeddings', 'metadatas', 'distances', 'documents'], $options['include'] ?? [])));
    }

    /**
     * @return iterable<VectorDocumentInterface>
     */
    private function transformResponse(QueryItemsResponse $queryResponse): iterable
    {
        $ids = $this->extractRow($queryResponse->ids);
        $metadatas = $this->extractRow($queryResponse->metadatas);
        $embeddings = $this->extractRow($queryResponse->embeddings);
        $documents = $this->extractRow($queryResponse->documents);
        $distances = $this->extractRow($queryResponse->distances);

        foreach ($metadatas as $i => $rawMetadata) {
            yield $this->createDocument($ids[$i] ?? null, $rawMetadata, $embeddings[$i] ?? null, $documents[$i] ?? null, $distances[$i] ?? null);
        }
    }

    private function createDocument(mixed $id, mixed $rawMetadata, mixed $rawVector, mixed $document, mixed $score): VectorDocument
    {
        if (null !== $rawMetadata && !\is_array($rawMetadata)) {
            throw new RuntimeException('ChromaDB returned an invalid metadata entry.');
        }

        $metadata = [];
        foreach ($rawMetadata ?? [] as $key => $value) {
            if (!\is_string($key)) {
                throw new RuntimeException('ChromaDB returned a non-string metadata key.');
            }
            $metadata[$key] = $value;
        }
        $metaData = new Metadata($metadata);

        if (\is_string($document)) {
            $metaData->setText($document);
        }

        if (!\is_string($id) && !\is_int($id)) {
            throw new RuntimeException('ChromaDB returned an invalid document id.');
        }

        if (!\is_array($rawVector)) {
            throw new RuntimeException('ChromaDB returned an invalid embedding entry.');
        }
        $vector = [];
        foreach ($rawVector as $component) {
            if (!\is_float($component) && !\is_int($component)) {
                throw new RuntimeException('ChromaDB returned a non-numeric embedding component.');
            }
            $vector[] = (float) $component;
        }

        if (null !== $score && !\is_float($score) && !\is_int($score)) {
            throw new RuntimeException('ChromaDB returned a non-numeric distance.');
        }

        return new VectorDocument(
            id: $id,
            vector: new Vector($vector),
            metadata: $metaData,
            score: null === $score ? null : (float) $score,
        );
    }

    /**
     * @param array<mixed>|null $matrix
     *
     * @return array<int|string, mixed>
     */
    private function extractRow(?array $matrix): array
    {
        if (null === $matrix) {
            return [];
        }

        $row = $matrix[0] ?? [];
        if (!\is_array($row)) {
            throw new RuntimeException('ChromaDB returned a malformed response row.');
        }

        return $row;
    }
}
