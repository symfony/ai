<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Supabase\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Bridge\Supabase\Store as SupabaseStore;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\RuntimeException;
use Symfony\AI\Store\Query\HybridQuery;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\TextQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\Uid\Uuid;

class StoreTest extends TestCase
{
    public function testAddThrowsExceptionOnHttpError()
    {
        $httpClient = new MockHttpClient(new MockResponse('Error message', ['http_code' => 400]));
        $store = $this->createStore($httpClient);
        $doc = new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2]), new Metadata([]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Supabase insert failed: Error message');
        $store->add($doc);
    }

    public function testAddEmptyDocumentsDoesNothing()
    {
        $httpClient = new MockHttpClient();
        $store = $this->createStore($httpClient);

        $store->add([]);

        $this->assertSame(0, $httpClient->getRequestsCount());
    }

    public function testAddSingleDocument()
    {
        $httpClient = new MockHttpClient(new MockResponse('', ['http_code' => 201]));
        $store = $this->createStore($httpClient, 3);
        $doc = new VectorDocument(
            Uuid::v4(),
            new Vector([0.1, 0.2, 0.3]),
            new Metadata(['foo' => 'bar'])
        );

        $store->add($doc);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testAddMultipleDocuments()
    {
        $httpClient = new MockHttpClient(new MockResponse('', ['http_code' => 201]));
        $store = $this->createStore($httpClient);

        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2]), new Metadata(['a' => '1'])),
            new VectorDocument(Uuid::v4(), new Vector([0.3, 0.4]), new Metadata(['b' => '2'])),
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testAddSkipsDocumentsWithWrongDimension()
    {
        $httpClient = new MockHttpClient(new MockResponse('', ['http_code' => 201]));
        $store = $this->createStore($httpClient);

        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2]), new Metadata(['valid' => true])),
            new VectorDocument(Uuid::v4(), new Vector([0.1]), new Metadata(['invalid' => true])),
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testQueryThrowsExceptionOnHttpError()
    {
        $httpClient = new MockHttpClient(new MockResponse('Query failed', ['http_code' => 500]));
        $store = $this->createStore($httpClient);
        $queryVector = new Vector([1.0, 2.0]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Supabase query failed: Query failed');
        iterator_to_array($store->query(new VectorQuery($queryVector)));
    }

    public function testQueryWithDefaultOptions()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([]));
        $store = $this->createStore($httpClient);
        $result = iterator_to_array($store->query(new VectorQuery(new Vector([1.0, 2.0]))));

        $this->assertSame([], $result);
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testQueryHandlesLimitOption()
    {
        $response = new JsonMockResponse([]);
        $httpClient = new MockHttpClient($response);
        $store = $this->createStore($httpClient);
        $result = iterator_to_array($store->query(new VectorQuery(new Vector([1.0, 2.0])), ['limit' => 1]));

        $this->assertSame([], $result);
        $this->assertSame(1, $httpClient->getRequestsCount());
        $this->assertSame(1, json_decode($response->getRequestOptions()['body'], true)['match_count']);
    }

    public function testQueryThrowsExceptionForWrongVectorDimension()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([]));
        $store = $this->createStore($httpClient);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Vector dimension mismatch: expected 2');
        iterator_to_array($store->query(new VectorQuery(new Vector([1.0]))));
    }

    public function testQuerySuccess()
    {
        $uuid = Uuid::v4()->toString();
        $expectedResponse = [
            [
                'id' => $uuid,
                'embedding' => '[0.5, 0.6, 0.7]',
                'metadata' => '{"category": "test"}',
                'score' => 0.85,
            ],
        ];
        $httpClient = new MockHttpClient(new JsonMockResponse($expectedResponse));
        $store = $this->createStore($httpClient, 3);
        $result = iterator_to_array($store->query(new VectorQuery(new Vector([1.0, 2.0, 3.0])), ['limit' => 5, 'min_score' => 0.7]));

        $this->assertCount(1, $result);
        $this->assertInstanceOf(VectorDocument::class, $result[0]);
        $this->assertSame($uuid, $result[0]->getId());
        $this->assertSame([0.5, 0.6, 0.7], $result[0]->getVector()->getData());
        $this->assertSame(['category' => 'test'], $result[0]->getMetadata()->getArrayCopy());
        $this->assertSame(0.85, $result[0]->getScore());
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testQueryHandlesMultipleResultsAndMultipleOptions()
    {
        $uuid1 = Uuid::v4()->toString();
        $uuid2 = Uuid::v4()->toString();
        $expectedResponse = [
            [
                'id' => $uuid1,
                'embedding' => '[0.1, 0.2]',
                'metadata' => '{"type": "first"}',
                'score' => 0.95,
            ],
            [
                'id' => $uuid2,
                'embedding' => '[0.3, 0.4]',
                'metadata' => '{"type": "second"}',
                'score' => 0.85,
            ],
        ];
        $httpClient = new MockHttpClient(new JsonMockResponse($expectedResponse));
        $store = $this->createStore($httpClient, 2);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([1.0, 2.0])), ['limit' => 2, 'min_score' => 0.8]));

        $this->assertCount(2, $result);
        $this->assertInstanceOf(VectorDocument::class, $result[0]);
        $this->assertSame($uuid1, $result[0]->getId());
        $this->assertSame([0.1, 0.2], $result[0]->getVector()->getData());
        $this->assertSame(0.95, $result[0]->getScore());
        $this->assertSame(['type' => 'first'], $result[0]->getMetadata()->getArrayCopy());
        $this->assertInstanceOf(VectorDocument::class, $result[1]);
        $this->assertSame($uuid2, $result[1]->getId());
        $this->assertSame([0.3, 0.4], $result[1]->getVector()->getData());
        $this->assertSame(0.85, $result[1]->getScore());
        $this->assertSame(['type' => 'second'], $result[1]->getMetadata()->getArrayCopy());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testQueryParsesComplexMetadata()
    {
        $uuid = Uuid::v4()->toString();
        $expectedResponse = [
            [
                'id' => $uuid,
                'embedding' => '[0.1, 0.2, 0.3, 0.4]',
                'metadata' => '{"title": "Test Document", "tags": ["ai", "test"], "score": 0.92}',
                'score' => 0.92,
            ],
        ];
        $httpClient = new MockHttpClient(new JsonMockResponse($expectedResponse));
        $store = $this->createStore($httpClient, 3);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([1.0, 2.0, 3.0]))));

        $document = $result[0];
        $metadata = $document->getMetadata()->getArrayCopy();
        $this->assertCount(1, $result);
        $this->assertInstanceOf(VectorDocument::class, $document);
        $this->assertSame($uuid, $document->getId());
        $this->assertSame([0.1, 0.2, 0.3, 0.4], $document->getVector()->getData());
        $this->assertSame(0.92, $document->getScore());
        $this->assertSame('Test Document', $metadata['title']);
        $this->assertSame(['ai', 'test'], $metadata['tags']);
        $this->assertSame(0.92, $metadata['score']);
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testStorePassesHttpOptionsToAllRequests()
    {
        $timeouts = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$timeouts): MockResponse {
            $timeouts[] = $options['timeout'] ?? null;

            return new MockResponse('[]', ['http_code' => 200]);
        });
        $store = $this->createStore($httpClient, 3);
        $httpOptions = ['http_options' => ['timeout' => 7.0]];

        $store->add(new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2, 0.3])), $httpOptions);
        iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), $httpOptions));
        $store->remove('doc1', $httpOptions);
        $store->clear($httpOptions);

        $store->find('doc1', $httpOptions);
        iterator_to_array($store->query(new SimilarQuery('doc1'), $httpOptions));

        $this->assertSame(array_fill(0, 6, 7.0), $timeouts);
    }

    public function testStoreSupportsVectorQuery()
    {
        $store = $this->createStore(new MockHttpClient());
        $this->assertTrue($store->supports(VectorQuery::class));
        $this->assertTrue($store->supports(SimilarQuery::class));
    }

    public function testStoreDoesNotSupportTextQuery()
    {
        $store = $this->createStore(new MockHttpClient());
        $this->assertFalse($store->supports(TextQuery::class));
    }

    public function testStoreDoesNotSupportHybridQuery()
    {
        $store = $this->createStore(new MockHttpClient());
        $this->assertFalse($store->supports(HybridQuery::class));
    }

    public function testCountReturnsDocumentCount()
    {
        $httpClient = new MockHttpClient(new MockResponse('[]', [
            'http_code' => 200,
            'response_headers' => [
                'content-range' => '0-0/42',
            ],
        ]));

        $store = $this->createStore($httpClient);

        $this->assertSame(42, $store->count());
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testCountReturnsZeroWhenNoContentRangeHeader()
    {
        $httpClient = new MockHttpClient(new MockResponse('[]', [
            'http_code' => 200,
        ]));

        $store = $this->createStore($httpClient);

        $this->assertSame(0, $store->count());
    }

    public function testRemoveSingleDocument()
    {
        $httpClient = new MockHttpClient(new MockResponse('', ['http_code' => 204]));
        $store = $this->createStore($httpClient);
        $documentId = 'doc-id-123';

        $store->remove($documentId);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testRemoveRejectsOptions()
    {
        $store = $this->createStore(new MockHttpClient());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->remove('doc-id-123', ['foo' => 'bar']);
    }

    public function testClearRejectsOptions()
    {
        $store = $this->createStore(new MockHttpClient());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->clear(['foo' => 'bar']);
    }

    public function testRemoveMultipleDocuments()
    {
        $httpClient = new MockHttpClient(new MockResponse('', ['http_code' => 204]));
        $store = $this->createStore($httpClient);

        $store->remove(['doc-id-1', 'doc-id-2', 'doc-id-3']);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testRemoveEmptyArrayDoesNothing()
    {
        $httpClient = new MockHttpClient();
        $store = $this->createStore($httpClient);

        $store->remove([]);

        $this->assertSame(0, $httpClient->getRequestsCount());
    }

    public function testRemoveThrowsExceptionOnHttpError()
    {
        $httpClient = new MockHttpClient(new MockResponse('Delete failed', ['http_code' => 400]));
        $store = $this->createStore($httpClient);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Supabase delete failed: Delete failed');
        $store->remove('doc-id-123');
    }

    public function testRemoveChunksLargeNumberOfIds()
    {
        $httpClient = new MockHttpClient([
            new MockResponse('', ['http_code' => 204]),
            new MockResponse('', ['http_code' => 204]),
            new MockResponse('', ['http_code' => 204]),
        ]);
        $store = $this->createStore($httpClient);

        $ids = [];
        for ($i = 0; $i < 401; ++$i) {
            $ids[] = 'doc-id-'.$i;
        }

        $store->remove($ids);

        // Should make 3 API calls with chunks of: 200 + 200 + 1
        $this->assertSame(3, $httpClient->getRequestsCount());
    }

    public function testRemoveWithSpecialCharactersInId()
    {
        $httpClient = new MockHttpClient(new MockResponse('', ['http_code' => 204]));
        $store = $this->createStore($httpClient);

        $store->remove('id-with-"quotes"');

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testClearRemovesAllDocuments()
    {
        $requestedMethod = null;
        $requestedUrl = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$requestedMethod, &$requestedUrl): MockResponse {
            $requestedMethod = $method;
            $requestedUrl = $url;

            return new MockResponse('', ['http_code' => 204]);
        });
        $store = $this->createStore($httpClient);

        $store->clear();

        $this->assertSame('DELETE', $requestedMethod);
        $this->assertSame('https://test.supabase.co/rest/v1/documents?id=not.is.null', $requestedUrl);
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testClearThrowsExceptionOnHttpError()
    {
        $httpClient = new MockHttpClient(new MockResponse('Clear failed', ['http_code' => 400]));
        $store = $this->createStore($httpClient);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Supabase clear failed: Clear failed');
        $store->clear();
    }

    public function testFindReturnsTheDocumentWithItsVectorAndMetadata()
    {
        $uuid = Uuid::v4()->toString();
        $requestedMethod = null;
        $requestedUrl = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$requestedMethod, &$requestedUrl, $uuid): JsonMockResponse {
            $requestedMethod = $method;
            $requestedUrl = $url;

            return new JsonMockResponse([
                [
                    'id' => $uuid,
                    'embedding' => '[0.5,0.6,0.7]',
                    'metadata' => ['category' => 'test'],
                ],
            ]);
        });
        $store = $this->createStore($httpClient, 3);

        $document = $store->find($uuid);

        $this->assertSame('GET', $requestedMethod);
        $this->assertSame('https://test.supabase.co/rest/v1/documents?select=id%2Cembedding%2Cmetadata&id=eq.'.$uuid, $requestedUrl);
        $this->assertNotNull($document);
        $this->assertSame($uuid, $document->getId());
        $this->assertSame([0.5, 0.6, 0.7], $document->getVector()->getData());
        $this->assertSame(['category' => 'test'], $document->getMetadata()->getArrayCopy());
        $this->assertNull($document->getScore());
    }

    public function testFindReturnsADocumentWithoutMetadata()
    {
        $store = $this->createStore(new MockHttpClient(new JsonMockResponse([
            ['id' => 'doc-id', 'embedding' => '[0.5,0.6,0.7]', 'metadata' => null],
        ])), 3);

        $this->assertSame([], $store->find('doc-id')?->getMetadata()->getArrayCopy());
    }

    public function testFindReturnsNullForAnUnknownId()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([]));
        $store = $this->createStore($httpClient);

        $this->assertNull($store->find(Uuid::v4()->toString()));
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testFindReturnsNullForAnIdThatDoesNotCastToTheIdColumn()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'code' => '22P02',
            'details' => null,
            'hint' => null,
            'message' => 'invalid input syntax for type uuid: "not-a-uuid"',
        ], ['http_code' => 400]));
        $store = $this->createStore($httpClient);

        $this->assertNull($store->find('not-a-uuid'));
    }

    public function testFindThrowsExceptionOnHttpError()
    {
        $httpClient = new MockHttpClient(new MockResponse('Find failed', ['http_code' => 400]));
        $store = $this->createStore($httpClient);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Supabase find failed: Find failed');
        $store->find(Uuid::v4()->toString());
    }

    public function testSimilarQueryLeavesTheDocumentOut()
    {
        $uuid = Uuid::v4()->toString();
        $similarUuid = Uuid::v4()->toString();
        $queryResponse = new JsonMockResponse([
            ['id' => $uuid, 'embedding' => '[0.1,0.2]', 'metadata' => '{}', 'score' => 1.0],
            ['id' => $similarUuid, 'embedding' => '[0.1,0.3]', 'metadata' => '{}', 'score' => 0.99],
        ]);
        $httpClient = new MockHttpClient([
            new JsonMockResponse([['id' => $uuid, 'embedding' => '[0.1,0.2]', 'metadata' => []]]),
            $queryResponse,
        ]);
        $store = $this->createStore($httpClient);

        $results = iterator_to_array($store->query(new SimilarQuery($uuid), ['limit' => 1]), false);

        $this->assertCount(1, $results);
        $this->assertSame($similarUuid, $results[0]->getId());
        $this->assertSame([0.1, 0.2], json_decode($queryResponse->getRequestOptions()['body'], true)['query_embedding']);
        $this->assertSame(2, json_decode($queryResponse->getRequestOptions()['body'], true)['match_count']);
    }

    private function createStore(MockHttpClient $httpClient, ?int $dimensions = 2): SupabaseStore
    {
        return new SupabaseStore(
            ScopingHttpClient::forBaseUri($httpClient, 'https://test.supabase.co/'),
            'documents',
            'embedding',
            $dimensions,
            'match_documents'
        );
    }
}
