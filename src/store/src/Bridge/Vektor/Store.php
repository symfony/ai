<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Vektor;

use Centamiv\Vektor\Core\Config;
use Centamiv\Vektor\Services\Indexer;
use Centamiv\Vektor\Services\Optimizer;
use Centamiv\Vektor\Services\Searcher;
use Centamiv\Vektor\Storage\Binary\MetaFile;
use Centamiv\Vektor\Storage\Binary\PayloadFile;
use Centamiv\Vektor\Storage\Binary\VectorFile;
use Symfony\AI\Platform\Vector\NullVector;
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
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\AI\Store\SimilarQueryTrait;
use Symfony\AI\Store\StoreInterface;
use Symfony\AI\Store\StoreOptions;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 */
final class Store implements ManagedStoreInterface, StoreInterface
{
    use SimilarQueryTrait;

    public function __construct(
        private readonly string $storagePath,
        private readonly int $dimensions = 1536,
        private readonly Filesystem $filesystem = new Filesystem(),
    ) {
    }

    public function setup(array $options = []): void
    {
        if ([] !== $options) {
            throw new InvalidArgumentException('No supported options.');
        }

        $this->configure();

        if ($this->filesystem->exists($this->storagePath.'/vektor')) {
            return;
        }

        $this->filesystem->mkdir($this->storagePath.'/vektor');
    }

    public function drop(array $options = []): void
    {
        if ($options['optimize'] ?? false) {
            $this->configure();
            $optimizer = new Optimizer();
            $optimizer->run();

            return;
        }

        if (!$this->filesystem->exists($this->storagePath.'/vektor')) {
            return;
        }

        $this->filesystem->remove($this->storagePath.'/vektor');
    }

    public function add(VectorDocumentInterface|array $documents, array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        if ($documents instanceof VectorDocumentInterface) {
            $documents = [$documents];
        }

        foreach ($documents as $document) {
            $this->validateId((string) $document->getId());
            $this->validateMetadata($document);
        }

        $this->configure();
        $indexer = new Indexer();

        foreach ($documents as $document) {
            $indexer->insert(
                $document->getId(),
                $document->getVector()->getData(),
                $document->getMetadata()->getArrayCopy(),
            );
        }
    }

    public function remove(array|string $ids, array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        if (\is_string($ids)) {
            $ids = [$ids];
        }

        foreach ($ids as $id) {
            $this->validateId($id);
        }

        $this->configure();
        $indexer = new Indexer();

        foreach ($ids as $id) {
            $indexer->delete($id);
        }
    }

    public function clear(array $options = []): void
    {
        if ([] !== array_diff_key($options, [StoreOptions::HTTP_OPTIONS => true])) {
            throw new InvalidArgumentException('No supported options.');
        }

        // Vektor has no delete-all operation, but its index is the storage directory itself,
        // which is recreated from the configured dimensions right away
        $this->filesystem->remove($this->storagePath.'/vektor');

        $this->setup();
    }

    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        $this->configure();

        // Vektor has no get-by-id operation, so its files are read under the shared lock its Searcher takes
        $lock = fopen(Config::getLockFile(), 'c');
        if (false === $lock) {
            throw new RuntimeException(\sprintf('Failed to open the Vektor lock file "%s".', Config::getLockFile()));
        }

        flock($lock, \LOCK_SH);

        try {
            $entry = (new MetaFile())->findEntry($id);

            // a deleted document keeps its entry, with -1 as internal id
            if (null === $entry || -1 === $entry['id']) {
                return null;
            }

            $data = (new VectorFile())->read($entry['id']);

            if (null === $data) {
                return null;
            }

            $metadata = (new PayloadFile())->read($entry['payload_offset'], $entry['payload_length']);
        } finally {
            flock($lock, \LOCK_UN);
            fclose($lock);
        }

        return $this->convertToVectorDocument($data + ['metadata' => $metadata]);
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

        $this->configure();
        $searcher = new Searcher();

        $results = $searcher->search($query->getVector()->getData(), $options['limit'] ?? 10, true, true);

        foreach ($results as $result) {
            yield $this->convertToVectorDocument($result);
        }
    }

    public function supports(string $queryClass): bool
    {
        return \in_array($queryClass, [VectorQuery::class, SimilarQuery::class], true);
    }

    public function count(): int
    {
        // Vektor has no count operation, but the vector file only yields the entries
        // that are not soft-deleted, so scanning it gives the exact document count
        $this->configure();

        return iterator_count((new VectorFile())->scan());
    }

    private function validateId(string $id): void
    {
        // Vektor pads ids with NUL bytes to a fixed size and trims them when reading them back
        if (str_contains($id, "\0")) {
            throw new InvalidArgumentException(\sprintf('The Vektor store does not support NUL bytes in ids, "%s" given.', str_replace("\0", '\0', $id)));
        }

        if (\strlen($id) > Config::VECTOR_ID_SIZE) {
            throw new InvalidArgumentException(\sprintf('The Vektor store supports ids of at most %d bytes, "%s" has %d.', Config::VECTOR_ID_SIZE, $id, \strlen($id)));
        }
    }

    private function validateMetadata(VectorDocumentInterface $document): void
    {
        // Vektor 2.0.2+ writes the vector before encoding its metadata, so a failure there leaves it without metadata
        try {
            json_encode($document->getMetadata()->getArrayCopy(), \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RuntimeException(\sprintf('Cannot encode the metadata of document "%s" to JSON: "%s".', $document->getId(), $e->getMessage()), previous: $e);
        }
    }

    /**
     * Vektor's configuration is shared by every store in the process.
     */
    private function configure(): void
    {
        Config::setDataDir($this->storagePath.'/vektor');
        Config::setDimensions($this->dimensions);
    }

    /**
     * @param array{
     *     id: string,
     *     score?: float,
     *     vector: float[],
     *     metadata: mixed[]|null,
     * } $data
     */
    private function convertToVectorDocument(array $data): VectorDocumentInterface
    {
        $id = $data['id'] ?? throw new InvalidArgumentException('Missing "id" field in the document data.');

        $vector = !\array_key_exists('vector', $data) || null === $data['vector']
            ? new NullVector()
            : new Vector($data['vector']);

        return new VectorDocument($id, $vector, new Metadata($data['metadata'] ?? []), $data['score'] ?? null);
    }
}
