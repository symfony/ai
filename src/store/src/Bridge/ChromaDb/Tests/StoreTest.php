<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\ChromaDb\Tests;

use Codewithkyrian\ChromaDB\Client;
use Codewithkyrian\ChromaDB\Embeddings\EmbeddingFunction;
use Codewithkyrian\ChromaDB\Models\Collection;
use Codewithkyrian\ChromaDB\Responses\GetItemsResponse;
use Codewithkyrian\ChromaDB\Responses\QueryItemsResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Bridge\ChromaDb\Store;
use Symfony\AI\Store\Bridge\ChromaDb\StoreFactory;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\UnsupportedQueryTypeException;
use Symfony\AI\Store\Query\HybridQuery;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\TextQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\Component\Uid\Uuid;

final class StoreTest extends TestCase
{
    private const DEFAULT_QUERY_LIMIT = 10;
    private const DEFAULT_INCLUDE = ['embeddings', 'metadatas', 'distances', 'documents'];
    private const CUSTOM_QUERY_LIMIT = 6;

    /**
     * @param array<VectorDocument>            $documents
     * @param array<string>                    $expectedIds
     * @param array<array<float>>              $expectedVectors
     * @param array<array<string, mixed>|null> $expectedMetadata
     * @param array<string>                    $expectedOriginalDocuments
     */
    #[DataProvider('addDocumentsProvider')]
    public function testAddDocumentsSuccessfully(
        array $documents,
        array $expectedIds,
        array $expectedVectors,
        array $expectedMetadata,
        array $expectedOriginalDocuments,
    ): void {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->method('get')
            ->willReturn(new GetItemsResponse([], [], null, null));

        $collection->expects($this->once())
            ->method('upsert')
            ->with($expectedIds, $expectedVectors, $expectedMetadata, $expectedOriginalDocuments);

        $store = StoreFactory::create($client, 'test-collection');

        $store->add($documents);
    }

    /**
     * @return \Iterator<string, array{
     *     documents: array<VectorDocument>,
     *     expectedIds: array<string>,
     *     expectedVectors: array<array<float>>,
     *     expectedMetadata: array<array<string, mixed>|null>,
     *     expectedOriginalDocuments: array<string>
     * }>
     */
    public static function addDocumentsProvider(): \Iterator
    {
        yield 'multiple documents with and without metadata' => [
            'documents' => [
                new VectorDocument(
                    Uuid::fromString('01234567-89ab-cdef-0123-456789abcdef'),
                    new Vector([0.1, 0.2, 0.3]),
                ),
                new VectorDocument(
                    Uuid::fromString('fedcba98-7654-3210-fedc-ba9876543210'),
                    new Vector([0.4, 0.5, 0.6]),
                    new Metadata(['title' => 'Test Document']),
                ),
            ],
            'expectedIds' => ['01234567-89ab-cdef-0123-456789abcdef', 'fedcba98-7654-3210-fedc-ba9876543210'],
            'expectedVectors' => [[0.1, 0.2, 0.3], [0.4, 0.5, 0.6]],
            'expectedMetadata' => [null, ['title' => 'Test Document']],
            'expectedOriginalDocuments' => ['', ''],
        ];

        yield 'single document with metadata' => [
            'documents' => [
                new VectorDocument(
                    Uuid::fromString('01234567-89ab-cdef-0123-456789abcdef'),
                    new Vector([0.1, 0.2, 0.3]),
                    new Metadata(['title' => 'Test Document', 'category' => 'test']),
                ),
            ],
            'expectedIds' => ['01234567-89ab-cdef-0123-456789abcdef'],
            'expectedVectors' => [[0.1, 0.2, 0.3]],
            'expectedMetadata' => [['title' => 'Test Document', 'category' => 'test']],
            'expectedOriginalDocuments' => [''],
        ];

        yield 'documents with text content' => [
            'documents' => [
                new VectorDocument(
                    Uuid::fromString('01234567-89ab-cdef-0123-456789abcdef'),
                    new Vector([0.1, 0.2, 0.3]),
                    new Metadata(['_text' => 'This is the content of document 1', 'title' => 'Document 1'])
                ),
                new VectorDocument(
                    Uuid::fromString('fedcba98-7654-3210-fedc-ba9876543210'),
                    new Vector([0.4, 0.5, 0.6]),
                    new Metadata(['_text' => 'This is the content of document 2', 'title' => 'Document 2', 'category' => 'test']),
                ),
            ],
            'expectedIds' => ['01234567-89ab-cdef-0123-456789abcdef', 'fedcba98-7654-3210-fedc-ba9876543210'],
            'expectedVectors' => [[0.1, 0.2, 0.3], [0.4, 0.5, 0.6]],
            'expectedMetadata' => [['title' => 'Document 1'], ['title' => 'Document 2', 'category' => 'test']],
            'expectedOriginalDocuments' => ['This is the content of document 1', 'This is the content of document 2'],
        ];

        yield 'document with only text' => [
            'documents' => [
                new VectorDocument(
                    Uuid::fromString('01234567-89ab-cdef-0123-456789abcdef'),
                    new Vector([0.1, 0.2, 0.3]),
                    new Metadata(['_text' => 'This is the content of document 1']),
                ),
            ],
            'expectedIds' => ['01234567-89ab-cdef-0123-456789abcdef'],
            'expectedVectors' => [[0.1, 0.2, 0.3]],
            'expectedMetadata' => [null],
            'expectedOriginalDocuments' => ['This is the content of document 1'],
        ];

        yield 'document with null text' => [
            'documents' => [
                new VectorDocument(
                    Uuid::fromString('01234567-89ab-cdef-0123-456789abcdef'),
                    new Vector([0.1, 0.2, 0.3]),
                    new Metadata(['_text' => null, 'title' => 'Test Document']),
                ),
            ],
            'expectedIds' => ['01234567-89ab-cdef-0123-456789abcdef'],
            'expectedVectors' => [[0.1, 0.2, 0.3]],
            'expectedMetadata' => [['title' => 'Test Document']],
            'expectedOriginalDocuments' => [''],
        ];
    }

    public function testAddSendsNullForMetadataKeysThatAreGone()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createStub(Client::class);
        $client->method('getOrCreateCollection')->willReturn($collection);

        $collection->expects($this->once())
            ->method('get')
            ->with(['changed', 'emptied', 'new'], null, null, null, null, ['metadatas'])
            ->willReturn(new GetItemsResponse(['emptied', 'changed'], [['title' => 'old'], ['title' => 'old', 'tenant' => 'x']], null, null));

        $collection->expects($this->once())
            ->method('upsert')
            ->with(
                ['changed', 'emptied', 'new'],
                [[0.1], [0.2], [0.3]],
                [['title' => 'new', 'tenant' => null], ['title' => null], null],
                ['', '', ''],
            );

        $store = StoreFactory::create($client, 'test-collection');

        $store->add([
            new VectorDocument('changed', new Vector([0.1]), new Metadata(['title' => 'new'])),
            new VectorDocument('emptied', new Vector([0.2]), new Metadata([])),
            new VectorDocument('new', new Vector([0.3]), new Metadata([])),
        ]);
    }

    public function testQueryWithoutFilters()
    {
        $queryVector = new Vector([0.15, 0.25, 0.35]);
        $queryResponse = new QueryItemsResponse(
            ids: [['01234567-89ab-cdef-0123-456789abcdef', 'fedcba98-7654-3210-fedc-ba9876543210']],
            embeddings: [[[0.1, 0.2, 0.3], [0.4, 0.5, 0.6]]],
            metadatas: [[['title' => 'Doc 1'], ['title' => 'Doc 2']]],
            documents: null,
            data: null,
            uris: null,
            distances: null
        );

        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('query')
            ->with(
                [[0.15, 0.25, 0.35]],  // queryEmbeddings
                null,                  // queryTexts
                self::DEFAULT_QUERY_LIMIT, // nResults
                null,                  // where
                null,                  // whereDocument
                self::DEFAULT_INCLUDE  // include
            )
            ->willReturn($queryResponse);

        $store = StoreFactory::create($client, 'test-collection');
        $documents = iterator_to_array($store->query(new VectorQuery($queryVector)));

        $this->assertCount(2, $documents);
        $this->assertSame('01234567-89ab-cdef-0123-456789abcdef', (string) $documents[0]->getId());
        $this->assertSame([0.1, 0.2, 0.3], $documents[0]->getVector()->getData());
        $this->assertSame(['title' => 'Doc 1'], $documents[0]->getMetadata()->getArrayCopy());
    }

    public function testQueryWithConfiguredLimitOption()
    {
        $queryVector = new Vector([0.15, 0.25, 0.35]);
        $queryResponse = new QueryItemsResponse(
            ids: [['01234567-89ab-cdef-0123-456789abcdef']],
            embeddings: [[[0.1, 0.2, 0.3]]],
            metadatas: [[['title' => 'Doc 1']]],
            documents: null,
            data: null,
            uris: null,
            distances: null
        );

        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('query')
            ->with(
                [[0.15, 0.25, 0.35]],  // queryEmbeddings
                null,                  // queryTexts
                self::CUSTOM_QUERY_LIMIT, // nResults
                null,                  // where
                null,                  // whereDocument
                self::DEFAULT_INCLUDE  // include
            )
            ->willReturn($queryResponse);

        $store = StoreFactory::create($client, 'test-collection');
        $documents = iterator_to_array($store->query(new VectorQuery($queryVector), ['limit' => self::CUSTOM_QUERY_LIMIT]));

        $this->assertCount(1, $documents);
        $this->assertSame('01234567-89ab-cdef-0123-456789abcdef', (string) $documents[0]->getId());
    }

    public function testQueryWithWhereFilter()
    {
        $queryVector = new Vector([0.15, 0.25, 0.35]);
        $whereFilter = ['category' => 'technology'];

        $queryResponse = new QueryItemsResponse(
            ids: [['01234567-89ab-cdef-0123-456789abcdef']],
            embeddings: [[[0.1, 0.2, 0.3]]],
            metadatas: [[['title' => 'Tech Doc', 'category' => 'technology']]],
            documents: null,
            data: null,
            uris: null,
            distances: null
        );

        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('query')
            ->with(
                [[0.15, 0.25, 0.35]],  // queryEmbeddings
                null,                  // queryTexts
                self::DEFAULT_QUERY_LIMIT, // nResults
                ['category' => 'technology'],  // where
                null,                  // whereDocument
                self::DEFAULT_INCLUDE  // include
            )
            ->willReturn($queryResponse);

        $store = StoreFactory::create($client, 'test-collection');
        $documents = iterator_to_array($store->query(new VectorQuery($queryVector), ['where' => $whereFilter]));

        $this->assertCount(1, $documents);
        $this->assertSame('01234567-89ab-cdef-0123-456789abcdef', (string) $documents[0]->getId());
        $this->assertSame(['title' => 'Tech Doc', 'category' => 'technology'], $documents[0]->getMetadata()->getArrayCopy());
    }

    public function testQueryWithWhereDocumentFilter()
    {
        $queryVector = new Vector([0.15, 0.25, 0.35]);
        $whereDocumentFilter = ['$contains' => 'machine learning'];

        $queryResponse = new QueryItemsResponse(
            ids: [['01234567-89ab-cdef-0123-456789abcdef', 'fedcba98-7654-3210-fedc-ba9876543210']],
            embeddings: [[[0.1, 0.2, 0.3], [0.4, 0.5, 0.6]]],
            metadatas: [[['title' => 'ML Doc 1'], ['title' => 'ML Doc 2']]],
            documents: null,
            data: null,
            uris: null,
            distances: null
        );

        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('query')
            ->with(
                [[0.15, 0.25, 0.35]],  // queryEmbeddings
                null,                  // queryTexts
                self::DEFAULT_QUERY_LIMIT, // nResults
                null,                  // where
                ['$contains' => 'machine learning'],  // whereDocument
                self::DEFAULT_INCLUDE  // include
            )
            ->willReturn($queryResponse);

        $store = StoreFactory::create($client, 'test-collection');
        $documents = iterator_to_array($store->query(new VectorQuery($queryVector), ['whereDocument' => $whereDocumentFilter]));

        $this->assertCount(2, $documents);
        $this->assertSame('01234567-89ab-cdef-0123-456789abcdef', (string) $documents[0]->getId());
        $this->assertSame('fedcba98-7654-3210-fedc-ba9876543210', (string) $documents[1]->getId());
    }

    public function testQueryWithBothFilters()
    {
        $queryVector = new Vector([0.15, 0.25, 0.35]);
        $whereFilter = ['category' => 'AI', 'status' => 'published'];
        $whereDocumentFilter = ['$contains' => 'neural networks'];

        $queryResponse = new QueryItemsResponse(
            ids: [['01234567-89ab-cdef-0123-456789abcdef']],
            embeddings: [[[0.1, 0.2, 0.3]]],
            metadatas: [[['title' => 'AI Neural Networks', 'category' => 'AI', 'status' => 'published']]],
            documents: null,
            data: null,
            uris: null,
            distances: null
        );

        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('query')
            ->with(
                [[0.15, 0.25, 0.35]],  // queryEmbeddings
                null,                  // queryTexts
                self::DEFAULT_QUERY_LIMIT, // nResults
                ['category' => 'AI', 'status' => 'published'],  // where
                ['$contains' => 'neural networks'],  // whereDocument
                self::DEFAULT_INCLUDE  // include
            )
            ->willReturn($queryResponse);

        $store = StoreFactory::create($client, 'test-collection');
        $documents = iterator_to_array($store->query(new VectorQuery($queryVector), [
            'where' => $whereFilter,
            'whereDocument' => $whereDocumentFilter,
        ]));

        $this->assertCount(1, $documents);
        $this->assertSame('01234567-89ab-cdef-0123-456789abcdef', (string) $documents[0]->getId());
        $this->assertSame(['title' => 'AI Neural Networks', 'category' => 'AI', 'status' => 'published'], $documents[0]->getMetadata()->getArrayCopy());
    }

    public function testQueryWithEmptyResults()
    {
        $queryVector = new Vector([0.15, 0.25, 0.35]);
        $whereFilter = ['category' => 'nonexistent'];

        $queryResponse = new QueryItemsResponse(
            ids: [[]],
            embeddings: [[]],
            metadatas: [[]],
            documents: null,
            data: null,
            uris: null,
            distances: null
        );

        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('query')
            ->with(
                [[0.15, 0.25, 0.35]],  // queryEmbeddings
                null,                  // queryTexts
                self::DEFAULT_QUERY_LIMIT, // nResults
                ['category' => 'nonexistent'],  // where
                null,                  // whereDocument
                self::DEFAULT_INCLUDE  // include
            )
            ->willReturn($queryResponse);

        $store = StoreFactory::create($client, 'test-collection');
        $documents = iterator_to_array($store->query(new VectorQuery($queryVector), ['where' => $whereFilter]));

        $this->assertCount(0, $documents);
    }

    public function testQueryReturnsDistancesAsScore()
    {
        $queryVector = new Vector([0.15, 0.25, 0.35]);
        $queryResponse = new QueryItemsResponse(
            ids: [['01234567-89ab-cdef-0123-456789abcdef', 'fedcba98-7654-3210-fedc-ba9876543210']],
            embeddings: [[[0.1, 0.2, 0.3], [0.4, 0.5, 0.6]]],
            metadatas: [[['title' => 'Doc 1'], ['title' => 'Doc 2']]],
            documents: null,
            data: null,
            uris: null,
            distances: [[0.123, 0.456]]
        );

        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('query')
            ->willReturn($queryResponse);

        $store = StoreFactory::create($client, 'test-collection');
        $documents = iterator_to_array($store->query(new VectorQuery($queryVector)));

        $this->assertCount(2, $documents);
        $this->assertSame(0.123, $documents[0]->getScore());
        $this->assertSame(0.456, $documents[1]->getScore());
    }

    public function testQueryReturnsNullScoreWhenDistancesNotAvailable()
    {
        $queryVector = new Vector([0.15, 0.25, 0.35]);
        $queryResponse = new QueryItemsResponse(
            ids: [['01234567-89ab-cdef-0123-456789abcdef']],
            embeddings: [[[0.1, 0.2, 0.3]]],
            metadatas: [[['title' => 'Doc 1']]],
            documents: null,
            data: null,
            uris: null,
            distances: null
        );

        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('query')
            ->willReturn($queryResponse);

        $store = StoreFactory::create($client, 'test-collection');
        $documents = iterator_to_array($store->query(new VectorQuery($queryVector)));

        $this->assertCount(1, $documents);
        $this->assertNull($documents[0]->getScore());
    }

    /**
     * @param array{where?: array<string, string>, whereDocument?: array<string, mixed>} $options
     * @param array<string, mixed>|null                                                  $expectedWhere
     * @param array<string, mixed>|null                                                  $expectedWhereDocument
     */
    #[DataProvider('queryFilterProvider')]
    public function testQueryWithVariousFilterCombinations(
        array $options,
        ?array $expectedWhere,
        ?array $expectedWhereDocument,
    ): void {
        $queryVector = new Vector([0.1, 0.2, 0.3]);

        $queryResponse = new QueryItemsResponse(
            ids: [['01234567-89ab-cdef-0123-456789abcdef']],
            embeddings: [[[0.1, 0.2, 0.3]]],
            metadatas: [[['title' => 'Test Doc']]],
            documents: null,
            data: null,
            uris: null,
            distances: null
        );

        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('query')
            ->with(
                [[0.1, 0.2, 0.3]],     // queryEmbeddings
                null,                  // queryTexts
                self::DEFAULT_QUERY_LIMIT, // nResults
                $expectedWhere,        // where
                $expectedWhereDocument,// whereDocument
                self::DEFAULT_INCLUDE  // include
            )
            ->willReturn($queryResponse);

        $store = StoreFactory::create($client, 'test-collection');
        $documents = iterator_to_array($store->query(new VectorQuery($queryVector), $options));

        $this->assertCount(1, $documents);
    }

    public function testQueryReturnsTheTextOfTheDocumentsWithoutInclude()
    {
        $queryVector = new Vector([0.15, 0.25, 0.35]);
        $queryResponse = new QueryItemsResponse(
            ids: [['01234567-89ab-cdef-0123-456789abcdef']],
            embeddings: [[[0.1, 0.2, 0.3]]],
            metadatas: [[['title' => 'Doc 1']]],
            documents: [['Document content here']],
            data: null,
            uris: null,
            distances: null
        );

        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('query')
            ->with(
                [[0.15, 0.25, 0.35]],  // queryEmbeddings
                null,                  // queryTexts
                self::DEFAULT_QUERY_LIMIT, // nResults
                null,                  // where
                null,                  // whereDocument
                self::DEFAULT_INCLUDE  // include
            )
            ->willReturn($queryResponse);

        $store = StoreFactory::create($client, 'test-collection');
        $documents = iterator_to_array($store->query(new VectorQuery($queryVector)));

        $this->assertCount(1, $documents);
        $this->assertSame('01234567-89ab-cdef-0123-456789abcdef', (string) $documents[0]->getId());
        $this->assertSame([0.1, 0.2, 0.3], $documents[0]->getVector()->getData());
        $this->assertSame('Document content here', $documents[0]->getMetadata()->getText());
        $this->assertSame(['title' => 'Doc 1', '_text' => 'Document content here'], $documents[0]->getMetadata()->getArrayCopy());
    }

    public function testQueryReturnsMetadatasEmbeddingsDistanceWithOnlyDocuments()
    {
        $queryVector = new Vector([0.15, 0.25, 0.35]);
        $queryResponse = new QueryItemsResponse(
            ids: [['01234567-89ab-cdef-0123-456789abcdef']],
            embeddings: [[[0.1, 0.2, 0.3]]],
            metadatas: [[['title' => 'Doc 1']]],
            documents: [['Document content here']],
            data: null,
            uris: null,
            distances: null
        );

        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('query')
            ->willReturn($queryResponse);

        $store = StoreFactory::create($client, 'test-collection');
        $documents = iterator_to_array($store->query(new VectorQuery($queryVector), ['include' => ['documents']]));

        $this->assertCount(1, $documents);
        $this->assertSame('01234567-89ab-cdef-0123-456789abcdef', (string) $documents[0]->getId());
        $this->assertSame([0.1, 0.2, 0.3], $documents[0]->getVector()->getData());
        $this->assertSame(['title' => 'Doc 1', '_text' => 'Document content here'], $documents[0]->getMetadata()->getArrayCopy());
    }

    public function testQueryReturnsMetadatasEmbeddingsDistanceWithAll()
    {
        $queryVector = new Vector([0.15, 0.25, 0.35]);
        $queryResponse = new QueryItemsResponse(
            ids: [['01234567-89ab-cdef-0123-456789abcdef']],
            embeddings: [[[0.1, 0.2, 0.3]]],
            metadatas: [[['title' => 'Doc 1']]],
            documents: [['Document content here']],
            data: null,
            uris: null,
            distances: null
        );

        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('query')
            ->willReturn($queryResponse);

        $store = StoreFactory::create($client, 'test-collection');
        $documents = iterator_to_array($store->query(new VectorQuery($queryVector), ['include' => ['embeddings', 'metadatas', 'distances', 'documents']]));

        $this->assertCount(1, $documents);
        $this->assertSame('01234567-89ab-cdef-0123-456789abcdef', (string) $documents[0]->getId());
        $this->assertSame([0.1, 0.2, 0.3], $documents[0]->getVector()->getData());
        $this->assertSame(['title' => 'Doc 1', '_text' => 'Document content here'], $documents[0]->getMetadata()->getArrayCopy());
    }

    /**
     * @return \Iterator<string, array{
     *     options: array{where?: array<string, string>, whereDocument?: array<string, mixed>},
     *     expectedWhere: array<string, mixed>|null,
     *     expectedWhereDocument: array<string, mixed>|null
     * }>
     */
    public static function queryFilterProvider(): \Iterator
    {
        yield 'empty options' => [
            'options' => [],
            'expectedWhere' => null,
            'expectedWhereDocument' => null,
        ];

        yield 'only where filter' => [
            'options' => ['where' => ['type' => 'article']],
            'expectedWhere' => ['type' => 'article'],
            'expectedWhereDocument' => null,
        ];

        yield 'only whereDocument filter' => [
            'options' => ['whereDocument' => ['$contains' => 'search term']],
            'expectedWhere' => null,
            'expectedWhereDocument' => ['$contains' => 'search term'],
        ];

        yield 'both filters' => [
            'options' => [
                'where' => ['status' => 'active'],
                'whereDocument' => ['$not_contains' => 'draft'],
            ],
            'expectedWhere' => ['status' => 'active'],
            'expectedWhereDocument' => ['$not_contains' => 'draft'],
        ];

        yield 'complex where filter' => [
            'options' => [
                'where' => [
                    'category' => 'technology',
                    'author' => 'john.doe',
                    'status' => 'published',
                ],
            ],
            'expectedWhere' => [
                'category' => 'technology',
                'author' => 'john.doe',
                'status' => 'published',
            ],
            'expectedWhereDocument' => null,
        ];

        yield 'complex whereDocument filter' => [
            'options' => [
                'whereDocument' => [
                    '$and' => [
                        ['$contains' => 'AI'],
                        ['$contains' => 'machine learning'],
                    ],
                ],
            ],
            'expectedWhere' => null,
            'expectedWhereDocument' => [
                '$and' => [
                    ['$contains' => 'AI'],
                    ['$contains' => 'machine learning'],
                ],
            ],
        ];
    }

    public function testRemoveSingleDocument()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $vectorId = 'vector-id';

        $collection->expects($this->once())
            ->method('delete')
            ->with([$vectorId]);

        $store = StoreFactory::create($client, 'test-collection');
        $store->remove($vectorId);
    }

    public function testRemoveRejectsOptions()
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('getOrCreateCollection');

        $store = StoreFactory::create($client, 'test-collection');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->remove('vector-id', ['foo' => 'bar']);
    }

    public function testRemoveMultipleDocuments()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $vectorIds = ['vector-id-1', 'vector-id-2', 'vector-id-3'];

        $collection->expects($this->once())
            ->method('delete')
            ->with($vectorIds);

        $store = StoreFactory::create($client, 'test-collection');
        $store->remove($vectorIds);
    }

    public function testRemoveWithEmptyArray()
    {
        $client = $this->createMock(Client::class);

        $client->expects($this->never())
            ->method('getOrCreateCollection');

        $store = StoreFactory::create($client, 'test-collection');
        $store->remove([]);
    }

    public function testClearDeletesAllDocumentsOfCollection()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('get')
            ->willReturn(new GetItemsResponse(
                ids: ['01234567-89ab-cdef-0123-456789abcdef', 'abcdef01-2345-6789-abcd-ef0123456789'],
                metadatas: null,
                embeddings: null,
                documents: null,
            ));

        $collection->expects($this->once())
            ->method('delete')
            ->with(['01234567-89ab-cdef-0123-456789abcdef', 'abcdef01-2345-6789-abcd-ef0123456789']);

        $store = StoreFactory::create($client, 'test-collection');
        $store->clear();
    }

    public function testClearPaginatesThroughLargeCollections()
    {
        // a full batch means there can be more documents, so the collection is fetched and deleted
        // page by page instead of loading every id of the collection into memory at once
        $firstBatch = array_map(static fn (int $i): string => \sprintf('id-%d', $i), range(1, 1000));
        $secondBatch = ['id-1001'];

        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->exactly(2))
            ->method('get')
            ->willReturnOnConsecutiveCalls(
                new GetItemsResponse(ids: $firstBatch, metadatas: null, embeddings: null, documents: null),
                new GetItemsResponse(ids: $secondBatch, metadatas: null, embeddings: null, documents: null),
            );

        $deleted = [];
        $collection->expects($this->exactly(2))
            ->method('delete')
            ->willReturnCallback(static function (array $ids) use (&$deleted): array {
                $deleted[] = $ids;

                return $ids;
            });

        $store = StoreFactory::create($client, 'test-collection');
        $store->clear();

        $this->assertSame([$firstBatch, $secondBatch], $deleted);
    }

    public function testClearWithCustomBatchSize()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('get')
            ->with(null, null, null, 250, null, [])
            ->willReturn(new GetItemsResponse(ids: [], metadatas: null, embeddings: null, documents: null));

        $store = StoreFactory::create($client, 'test-collection');
        $store->clear(['batch_size' => 250]);
    }

    public function testClearWithInvalidBatchSize()
    {
        $store = StoreFactory::create($this->createMock(Client::class), 'test-collection');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "batch_size" option must be a positive integer.');
        $store->clear(['batch_size' => 0]);
    }

    public function testClearWithUnsupportedOption()
    {
        $store = StoreFactory::create($this->createMock(Client::class), 'test-collection');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only the "batch_size" option is supported.');
        $store->clear(['foo' => 'bar']);
    }

    public function testClearWithEmptyCollection()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('get')
            ->willReturn(new GetItemsResponse(ids: [], metadatas: null, embeddings: null, documents: null));

        $collection->expects($this->never())
            ->method('delete');

        $store = StoreFactory::create($client, 'test-collection');
        $store->clear();
    }

    public function testFindReturnsTheDocumentWithItsVector()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('get')
            ->with(['01234567-89ab-cdef-0123-456789abcdef'], null, null, null, null, ['embeddings', 'metadatas', 'documents'])
            ->willReturn(new GetItemsResponse(
                ids: ['01234567-89ab-cdef-0123-456789abcdef'],
                metadatas: [['title' => 'Doc 1']],
                embeddings: [[0.1, 0.2, 0.3]],
                documents: ['The text of the first document'],
            ));

        $store = StoreFactory::create($client, 'test-collection');
        $document = $store->find('01234567-89ab-cdef-0123-456789abcdef');

        $this->assertNotNull($document);
        $this->assertSame('01234567-89ab-cdef-0123-456789abcdef', $document->getId());
        $this->assertSame([0.1, 0.2, 0.3], $document->getVector()->getData());
        $this->assertSame('Doc 1', $document->getMetadata()['title']);
        $this->assertSame('The text of the first document', $document->getMetadata()->getText());
        $this->assertNull($document->getScore());
    }

    public function testDocumentsWithoutMetadataAreReturned()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->method('getOrCreateCollection')->willReturn($collection);
        $collection->method('get')->willReturn(GetItemsResponse::fromArray([
            'ids' => ['01234567-89ab-cdef-0123-456789abcdef'],
            'metadatas' => [null],
            'embeddings' => [[0.1, 0.2, 0.3]],
        ]));
        $collection->method('query')->willReturn(new QueryItemsResponse(
            ids: [['01234567-89ab-cdef-0123-456789abcdef']],
            embeddings: [[[0.1, 0.2, 0.3]]],
            metadatas: [[null]],
            documents: null,
            data: null,
            uris: null,
            distances: null,
        ));

        $store = StoreFactory::create($client, 'test-collection');
        $found = $store->find('01234567-89ab-cdef-0123-456789abcdef');
        $queried = iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertNotNull($found);
        $this->assertSame([], $found->getMetadata()->getArrayCopy());
        $this->assertCount(1, $queried);
        $this->assertSame([], $queried[0]->getMetadata()->getArrayCopy());
    }

    public function testFindReturnsNullForAnUnknownId()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('get')
            ->willReturn(new GetItemsResponse(ids: [], metadatas: [], embeddings: [], documents: []));

        $store = StoreFactory::create($client, 'test-collection');

        $this->assertNull($store->find('01234567-89ab-cdef-0123-456789abcdef'));
    }

    public function testSimilarQueryLeavesTheDocumentOut()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->exactly(2))
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('get')
            ->willReturn(new GetItemsResponse(
                ids: ['01234567-89ab-cdef-0123-456789abcdef'],
                metadatas: [['title' => 'Doc 1']],
                embeddings: [[0.1, 0.2, 0.3]],
                documents: [''],
            ));

        $collection->expects($this->once())
            ->method('query')
            ->with([[0.1, 0.2, 0.3]], null, 3, null, null, null)
            ->willReturn(new QueryItemsResponse(
                ids: [['01234567-89ab-cdef-0123-456789abcdef', 'fedcba98-7654-3210-fedc-ba9876543210', 'abcdef01-2345-6789-abcd-ef0123456789']],
                embeddings: [[[0.1, 0.2, 0.3], [0.1, 0.2, 0.4], [0.1, 0.3, 0.4]]],
                metadatas: [[['title' => 'Doc 1'], ['title' => 'Doc 2'], ['title' => 'Doc 3']]],
                documents: null,
                data: null,
                uris: null,
                distances: [[0.0, 0.01, 0.02]],
            ));

        $store = StoreFactory::create($client, 'test-collection');

        $ids = [];
        foreach ($store->query(new SimilarQuery('01234567-89ab-cdef-0123-456789abcdef'), ['limit' => 2]) as $document) {
            $ids[] = $document->getId();
        }

        $this->assertSame(['fedcba98-7654-3210-fedc-ba9876543210', 'abcdef01-2345-6789-abcd-ef0123456789'], $ids);
    }

    public function testQueryWithTextQuery()
    {
        $queryResponse = new QueryItemsResponse(
            ids: [['01234567-89ab-cdef-0123-456789abcdef']],
            embeddings: [[[0.1, 0.2, 0.3]]],
            metadatas: [[['title' => 'Doc 1']]],
            documents: null,
            data: null,
            uris: null,
            distances: [[0.123]]
        );

        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);
        $embeddingFunction = $this->createMock(EmbeddingFunction::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection', null, $embeddingFunction)
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('query')
            ->with(
                null,                          // queryEmbeddings
                ['search for this text'],      // queryTexts
                self::DEFAULT_QUERY_LIMIT,     // nResults
                null,                          // where
                null,                          // whereDocument
                self::DEFAULT_INCLUDE          // include
            )
            ->willReturn($queryResponse);

        $store = StoreFactory::create($client, 'test-collection', $embeddingFunction);
        $documents = iterator_to_array($store->query(new TextQuery('search for this text')));

        $this->assertCount(1, $documents);
        $this->assertSame('01234567-89ab-cdef-0123-456789abcdef', (string) $documents[0]->getId());
        $this->assertSame([0.1, 0.2, 0.3], $documents[0]->getVector()->getData());
        $this->assertSame(0.123, $documents[0]->getScore());
    }

    public function testStoreSupportsVectorQuery()
    {
        $client = $this->createMock(Client::class);
        $store = StoreFactory::create($client, 'test-collection');

        $this->assertTrue($store->supports(VectorQuery::class));
        $this->assertTrue($store->supports(SimilarQuery::class));
    }

    public function testStoreSupportsTextQuery()
    {
        $client = $this->createMock(Client::class);
        $store = StoreFactory::create($client, 'test-collection', $this->createMock(EmbeddingFunction::class));

        $this->assertTrue($store->supports(TextQuery::class));
    }

    public function testStoreDoesNotSupportTextQueryWithoutEmbeddingFunction()
    {
        $client = $this->createMock(Client::class);
        $store = StoreFactory::create($client, 'test-collection');

        $this->assertFalse($store->supports(TextQuery::class));
    }

    public function testQueryWithTextQueryThrowsWithoutEmbeddingFunction()
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('getOrCreateCollection');

        $store = StoreFactory::create($client, 'test-collection');

        $this->expectException(UnsupportedQueryTypeException::class);

        $store->query(new TextQuery('search for this text'));
    }

    public function testStoreNotSupportsHybridQuery()
    {
        $client = $this->createMock(Client::class);
        $store = StoreFactory::create($client, 'test-collection');

        $this->assertFalse($store->supports(HybridQuery::class));
    }

    public function testCountReturnsDocumentCount()
    {
        $collection = $this->createMock(Collection::class);
        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('getOrCreateCollection')
            ->with('test-collection')
            ->willReturn($collection);

        $collection->expects($this->once())
            ->method('count')
            ->willReturn(42);

        $store = new Store($client, 'test-collection');

        $this->assertSame(42, $store->count());
    }
}
