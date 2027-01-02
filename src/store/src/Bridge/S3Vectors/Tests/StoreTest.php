<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\S3Vectors\Tests;

use AsyncAws\Core\Test\ResultMockFactory;
use AsyncAws\S3Vectors\Enum\DataType;
use AsyncAws\S3Vectors\Enum\DistanceMetric;
use AsyncAws\S3Vectors\Input\ListVectorsInput;
use AsyncAws\S3Vectors\Result\DeleteVectorsOutput;
use AsyncAws\S3Vectors\Result\GetVectorsOutput;
use AsyncAws\S3Vectors\Result\ListVectorsOutput;
use AsyncAws\S3Vectors\Result\QueryVectorsOutput;
use AsyncAws\S3Vectors\S3VectorsClient;
use AsyncAws\S3Vectors\ValueObject\GetOutputVector;
use AsyncAws\S3Vectors\ValueObject\ListOutputVector;
use AsyncAws\S3Vectors\ValueObject\QueryOutputVector;
use AsyncAws\S3Vectors\ValueObject\VectorDataMemberFloat32;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Bridge\S3Vectors\Store;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\Component\Uid\Uuid;

final class StoreTest extends TestCase
{
    public function testAddSingleDocument()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $uuid = Uuid::v4();

        $client->expects($this->once())
            ->method('putVectors')
            ->with($this->callback(static function ($input) use ($uuid) {
                return 'test-bucket' === $input['vectorBucketName']
                    && 'test-index' === $input['indexName']
                    && 1 === \count($input['vectors'])
                    && (string) $uuid === $input['vectors'][0]->getKey()
                    && [0.1, 0.2, 0.3] === $input['vectors'][0]->getData()->requestBody()['float32'];
            }));

        $document = new VectorDocument($uuid, new Vector([0.1, 0.2, 0.3]), new Metadata(['title' => 'Test Document']));
        self::createStore($client)->add($document);
    }

    public function testAddMultipleDocuments()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $uuid1 = Uuid::v4();
        $uuid2 = Uuid::v4();

        $client->expects($this->once())
            ->method('putVectors')
            ->with($this->callback(static function ($input) use ($uuid1, $uuid2) {
                return 'test-bucket' === $input['vectorBucketName']
                    && 'test-index' === $input['indexName']
                    && 2 === \count($input['vectors'])
                    && (string) $uuid1 === $input['vectors'][0]->getKey()
                    && (string) $uuid2 === $input['vectors'][1]->getKey();
            }));

        $document1 = new VectorDocument($uuid1, new Vector([0.1, 0.2, 0.3]));
        $document2 = new VectorDocument($uuid2, new Vector([0.4, 0.5, 0.6]), new Metadata(['title' => 'Second Document']));

        self::createStore($client)->add([$document1, $document2]);
    }

    public function testAddWithEmptyDocuments()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $client->expects($this->never())
            ->method('putVectors');

        self::createStore($client)->add([]);
    }

    public function testRemoveSingleDocument()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $vectorId = 'vector-id';

        $client->expects($this->once())
            ->method('deleteVectors')
            ->with($this->callback(static function ($input) use ($vectorId) {
                return 'test-bucket' === $input['vectorBucketName']
                    && 'test-index' === $input['indexName']
                    && $input['keys'] === [$vectorId];
            }));

        self::createStore($client)->remove($vectorId);
    }

    public function testRemoveMultipleDocuments()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $documents = ['vector-id-1', 'vector-id-2', 'vector-id-3'];

        $client->expects($this->once())
            ->method('deleteVectors')
            ->with($this->callback(static function ($input) use ($documents) {
                return 'test-bucket' === $input['vectorBucketName']
                    && 'test-index' === $input['indexName']
                    && $input['keys'] === $documents;
            }));

        self::createStore($client)->remove($documents);
    }

    public function testRemoveWithEmptyDocuments()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $client->expects($this->never())
            ->method('deleteVectors');

        self::createStore($client)->remove([]);
    }

    public function testRemoveRejectsOptions()
    {
        $client = $this->createMock(S3VectorsClient::class);
        $client->expects($this->never())->method('deleteVectors');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        self::createStore($client)->remove(['id-1'], ['filter' => ['category' => 'test']]);
    }

    public function testClearListsAndDeletesAllVectors()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $pages = [
            ResultMockFactory::create(ListVectorsOutput::class, [
                'vectors' => [
                    new ListOutputVector(['key' => 'vector-id-1']),
                    new ListOutputVector(['key' => 'vector-id-2']),
                ],
                'nextToken' => null,
            ]),
            ResultMockFactory::create(ListVectorsOutput::class, [
                'vectors' => [],
                'nextToken' => null,
            ]),
        ];

        $client->expects($this->exactly(2))
            ->method('listVectors')
            ->with($this->callback(static function ($input) {
                return 'test-bucket' === $input['vectorBucketName']
                    && 'test-index' === $input['indexName'];
            }))
            ->willReturnCallback(static function () use (&$pages) {
                return array_shift($pages);
            });

        $client->expects($this->once())
            ->method('deleteVectors')
            ->with($this->callback(static function ($input) {
                return 'test-bucket' === $input['vectorBucketName']
                    && 'test-index' === $input['indexName']
                    && ['vector-id-1', 'vector-id-2'] === $input['keys'];
            }));

        self::createStore($client)->clear();
    }

    public function testClearChunksDeletesToTheMaximumKeysPerCall()
    {
        // DeleteVectors accepts at most 500 keys, so a larger batch size must not end up in a single call
        $client = $this->createMock(S3VectorsClient::class);

        $vectors = [];
        for ($i = 0; $i < 600; ++$i) {
            $vectors[] = new ListOutputVector(['key' => \sprintf('vector-id-%d', $i)]);
        }

        $pages = [
            ResultMockFactory::create(ListVectorsOutput::class, [
                'vectors' => $vectors,
                'nextToken' => null,
            ]),
            ResultMockFactory::create(ListVectorsOutput::class, [
                'vectors' => [],
                'nextToken' => null,
            ]),
        ];

        $client->expects($this->exactly(2))
            ->method('listVectors')
            ->with($this->callback(static fn ($input): bool => 1000 === $input['maxResults']))
            ->willReturnCallback(static function () use (&$pages) {
                return array_shift($pages);
            });

        $deletedCounts = [];
        $client->expects($this->exactly(2))
            ->method('deleteVectors')
            ->willReturnCallback(static function ($input) use (&$deletedCounts) {
                $deletedCounts[] = \count($input['keys']);

                return ResultMockFactory::create(DeleteVectorsOutput::class);
            });

        self::createStore($client)->clear(['batch_size' => 1000]);

        $this->assertSame([500, 100], $deletedCounts);
    }

    public function testClearWithInvalidBatchSize()
    {
        $store = self::createStore($this->createMock(S3VectorsClient::class));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "batch_size" option must be a positive integer.');
        $store->clear(['batch_size' => 0]);
    }

    public function testClearWithUnsupportedOption()
    {
        $store = self::createStore($this->createMock(S3VectorsClient::class));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only the "batch_size" option is supported.');
        $store->clear(['foo' => 'bar']);
    }

    public function testClearIgnoresThePaginationTokenAndListsTheIndexEmpty()
    {
        $client = $this->createMock(S3VectorsClient::class);

        // resuming at the token would skip whatever the previous round deleted, so clear() has to list the
        // index from the start again after every delete, until nothing is left to delete
        $pages = [
            ResultMockFactory::create(ListVectorsOutput::class, [
                'vectors' => [new ListOutputVector(['key' => 'vector-id-1'])],
                'nextToken' => 'token-2',
            ]),
            ResultMockFactory::create(ListVectorsOutput::class, [
                'vectors' => [new ListOutputVector(['key' => 'vector-id-2'])],
                'nextToken' => 'token-3',
            ]),
            ResultMockFactory::create(ListVectorsOutput::class, [
                'vectors' => [],
                'nextToken' => null,
            ]),
        ];

        $listInputs = [];
        $client->expects($this->exactly(3))
            ->method('listVectors')
            ->willReturnCallback(static function ($input) use (&$listInputs, &$pages) {
                $listInputs[] = $input;

                return array_shift($pages);
            });

        $deleted = [];
        $client->expects($this->exactly(2))
            ->method('deleteVectors')
            ->willReturnCallback(static function ($input) use (&$deleted) {
                $deleted[] = $input['keys'];

                return ResultMockFactory::create(DeleteVectorsOutput::class);
            });

        self::createStore($client)->clear();

        $this->assertSame([['vector-id-1'], ['vector-id-2']], $deleted);

        foreach ($listInputs as $listInput) {
            $this->assertArrayNotHasKey('nextToken', $listInput);
        }
    }

    public function testClearWithEmptyIndex()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $client->expects($this->once())
            ->method('listVectors')
            ->willReturn(ResultMockFactory::create(ListVectorsOutput::class, ['vectors' => [], 'nextToken' => null]));

        $client->expects($this->never())
            ->method('deleteVectors');

        self::createStore($client)->clear();
    }

    public function testFindGetsTheVectorWithItsDataAndMetadata()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $client->expects($this->once())
            ->method('getVectors')
            ->with([
                'vectorBucketName' => 'test-bucket',
                'indexName' => 'test-index',
                'keys' => ['vector-id'],
                'returnData' => true,
                'returnMetadata' => true,
            ])
            ->willReturn(ResultMockFactory::create(GetVectorsOutput::class, [
                'vectors' => [
                    new GetOutputVector([
                        'key' => 'vector-id',
                        'data' => new VectorDataMemberFloat32(['float32' => [0.1, 0.2, 0.3]]),
                        'metadata' => ['title' => 'Test Document'],
                    ]),
                ],
            ]));

        $document = self::createStore($client)->find('vector-id');

        $this->assertNotNull($document);
        $this->assertSame('vector-id', $document->getId());
        $this->assertSame([0.1, 0.2, 0.3], $document->getVector()->getData());
        $this->assertSame(['title' => 'Test Document'], $document->getMetadata()->getArrayCopy());
        $this->assertNull($document->getScore());
    }

    public function testFindReturnsNullForAnUnknownId()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $client->expects($this->once())
            ->method('getVectors')
            ->willReturn(ResultMockFactory::create(GetVectorsOutput::class, ['vectors' => []]));

        $this->assertNull(self::createStore($client)->find('unknown-id'));
    }

    public function testSimilarQueryLeavesTheDocumentOut()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $client->expects($this->once())
            ->method('getVectors')
            ->willReturn(ResultMockFactory::create(GetVectorsOutput::class, [
                'vectors' => [
                    new GetOutputVector([
                        'key' => 'vector-id',
                        'data' => new VectorDataMemberFloat32(['float32' => [0.1, 0.2, 0.3]]),
                    ]),
                ],
            ]));

        $client->expects($this->once())
            ->method('queryVectors')
            ->with($this->callback(static function ($input) {
                return [0.1, 0.2, 0.3] === $input['queryVector']->requestBody()['float32']
                    && 2 === $input['topK'];
            }))
            ->willReturn(ResultMockFactory::create(QueryVectorsOutput::class, [
                'vectors' => [
                    new QueryOutputVector(['key' => 'vector-id', 'distance' => 0.0]),
                    new QueryOutputVector(['key' => 'other-id', 'distance' => 0.1]),
                ],
                'distanceMetric' => DistanceMetric::COSINE,
            ]));

        $store = self::createStore($client);

        $this->assertTrue($store->supports(SimilarQuery::class));

        $results = iterator_to_array($store->query(new SimilarQuery('vector-id'), ['limit' => 1]), false);

        $this->assertCount(1, $results);
        $this->assertSame('other-id', $results[0]->getId());
    }

    public function testQueryReturnsDocuments()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $uuid1 = Uuid::v4();
        $uuid2 = Uuid::v4();

        $result = ResultMockFactory::create(QueryVectorsOutput::class, [
            'vectors' => [
                new QueryOutputVector([
                    'key' => (string) $uuid1,
                    'metadata' => ['title' => 'First Document'],
                    'distance' => 0.95,
                ]),
                new QueryOutputVector([
                    'key' => (string) $uuid2,
                    'metadata' => ['title' => 'Second Document'],
                    'distance' => 0.85,
                ]),
            ],
            'distanceMetric' => DistanceMetric::COSINE,
        ]);

        $client->expects($this->once())
            ->method('queryVectors')
            ->with($this->callback(static function ($input) {
                return 'test-bucket' === $input['vectorBucketName']
                    && 'test-index' === $input['indexName']
                    && [0.1, 0.2, 0.3] === $input['queryVector']->requestBody()['float32']
                    && 3 === $input['topK']
                    && true === $input['returnMetadata']
                    && true === $input['returnDistance'];
            }))
            ->willReturn($result);

        $results = iterator_to_array(self::createStore($client)->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertCount(2, $results);
        $this->assertInstanceOf(VectorDocument::class, $results[0]);
        $this->assertInstanceOf(VectorDocument::class, $results[1]);
        $this->assertEquals($uuid1, $results[0]->getId());
        $this->assertEquals($uuid2, $results[1]->getId());
        $this->assertSame(0.95, $results[0]->getScore());
        $this->assertSame(0.85, $results[1]->getScore());
        $this->assertSame('First Document', $results[0]->getMetadata()['title']);
        $this->assertSame('Second Document', $results[1]->getMetadata()['title']);
    }

    public function testQueryWithCustomOptions()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $result = ResultMockFactory::create(QueryVectorsOutput::class, [
            'vectors' => [],
            'distanceMetric' => DistanceMetric::COSINE,
        ]);

        $client->expects($this->once())
            ->method('queryVectors')
            ->with($this->callback(static function ($input) {
                return 'test-bucket' === $input['vectorBucketName']
                    && 'test-index' === $input['indexName']
                    && 10 === $input['topK']
                    && ['type' => 'document'] === $input['filter'];
            }))
            ->willReturn($result);

        $results = iterator_to_array(self::createStore($client)->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), [
            'limit' => 10,
            'filter' => ['type' => 'document'],
        ]));

        $this->assertCount(0, $results);
    }

    public function testQueryWithEmptyResults()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $result = ResultMockFactory::create(QueryVectorsOutput::class, [
            'vectors' => [],
            'distanceMetric' => DistanceMetric::COSINE,
        ]);

        $client->expects($this->once())
            ->method('queryVectors')
            ->willReturn($result);

        $results = iterator_to_array(self::createStore($client)->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));

        $this->assertCount(0, $results);
    }

    public function testQueryReadsAllThePages()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $tokens = [];
        $client->expects($this->exactly(2))
            ->method('queryVectors')
            ->willReturnCallback(static function (array $input) use (&$tokens): QueryVectorsOutput {
                $tokens[] = $input['nextToken'] ?? null;

                return ResultMockFactory::create(QueryVectorsOutput::class, [
                    'vectors' => [new QueryOutputVector(['key' => 'vector-'.\count($tokens), 'distance' => 0.1])],
                    'distanceMetric' => DistanceMetric::COSINE,
                    'nextToken' => 1 === \count($tokens) ? 'second-page' : null,
                ]);
            });

        $results = iterator_to_array(self::createStore($client)->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), ['limit' => 100]), false);

        $this->assertSame([null, 'second-page'], $tokens);
        $this->assertSame(['vector-1', 'vector-2'], \array_map(static fn (VectorDocumentInterface $document) => $document->getId(), $results));
    }

    public function testSetup()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $client->expects($this->once())
            ->method('getVectorBucket')
            ->with($this->callback(static function ($input) {
                return 'test-bucket' === $input['vectorBucketName'];
            }))
            ->willThrowException(new \Exception('Bucket not found'));

        $client->expects($this->once())
            ->method('createVectorBucket')
            ->with($this->callback(static function ($input) {
                return 'test-bucket' === $input['vectorBucketName'];
            }));

        $client->expects($this->once())
            ->method('createIndex')
            ->with($this->callback(static function ($input) {
                return 'test-bucket' === $input['vectorBucketName']
                    && 'test-index' === $input['indexName']
                    && 1536 === $input['dimension']
                    && DistanceMetric::COSINE === $input['distanceMetric']
                    && DataType::FLOAT_32 === $input['dataType'];
            }));

        self::createStore($client)->setup();
    }

    public function testSetupWithCustomConfiguration()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $client->expects($this->once())
            ->method('getVectorBucket')
            ->willThrowException(new \Exception('Bucket not found'));

        $client->expects($this->once())
            ->method('createVectorBucket')
            ->with($this->callback(static function ($input) {
                return 'test-bucket' === $input['vectorBucketName']
                    && isset($input['encryptionConfiguration'])
                    && 'test-key' === $input['encryptionConfiguration']['kmsKeyId']
                    && ['env' => 'test'] === $input['tags'];
            }));

        $client->expects($this->once())
            ->method('createIndex')
            ->with($this->callback(static function ($input) {
                return 'test-bucket' === $input['vectorBucketName']
                    && 'test-index' === $input['indexName']
                    && 384 === $input['dimension']
                    && DistanceMetric::EUCLIDEAN === $input['distanceMetric']
                    && isset($input['encryptionConfiguration'])
                    && 'test-key' === $input['encryptionConfiguration']['kmsKeyId']
                    && ['env' => 'test'] === $input['tags'];
            }));

        $store = new Store(
            $client,
            'test-bucket',
            'test-index',
            [],
            3,
            384,
            DistanceMetric::EUCLIDEAN,
            DataType::FLOAT_32,
            [],
            'test-key',
            ['env' => 'test'],
        );
        $store->setup();
    }

    public function testSetupRejectsOptions()
    {
        $client = $this->createMock(S3VectorsClient::class);
        $client->expects($this->never())->method('createIndex');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        self::createStore($client)->setup(['dimension' => 1536]);
    }

    public function testDrop()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $client->expects($this->once())
            ->method('deleteIndex')
            ->with($this->callback(static function ($input) {
                return 'test-bucket' === $input['vectorBucketName']
                    && 'test-index' === $input['indexName'];
            }));

        $client->expects($this->never())
            ->method('deleteVectorBucket');

        self::createStore($client)->drop();
    }

    public function testCountReturnsDocumentCount()
    {
        $client = $this->createMock(S3VectorsClient::class);

        $result = ResultMockFactory::create(ListVectorsOutput::class, [
            'input' => new ListVectorsInput(),
            'vectors' => [
                new ListOutputVector(['key' => 'doc-1']),
                new ListOutputVector(['key' => 'doc-2']),
            ],
        ]);

        $client->expects($this->once())
            ->method('listVectors')
            ->with($this->callback(static function ($input) {
                return 'test-bucket' === $input['vectorBucketName']
                    && 'test-index' === $input['indexName'];
            }))
            ->willReturn($result);

        $this->assertSame(2, self::createStore($client)->count());
    }

    /**
     * @param array<string, mixed> $filter
     */
    private static function createStore(S3VectorsClient $client, string $vectorBucketName = 'test-bucket', string $indexName = 'test-index', array $filter = [], int $limit = 3): Store
    {
        return new Store($client, $vectorBucketName, $indexName, $filter, $limit);
    }
}
