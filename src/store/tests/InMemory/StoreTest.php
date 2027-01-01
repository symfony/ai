<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Tests\InMemory;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Distance\DistanceCalculator;
use Symfony\AI\Store\Distance\DistanceStrategy;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\UnsupportedQueryTypeException;
use Symfony\AI\Store\InMemory\Store;
use Symfony\AI\Store\Query\HybridQuery;
use Symfony\AI\Store\Query\QueryInterface;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\TextQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\Component\Uid\Uuid;

final class StoreTest extends TestCase
{
    public function testStoreCannotSetup()
    {
        $store = new Store();
        $store->setup();

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6]))));
        $this->assertCount(0, $result);
    }

    public function testStoreCanDrop()
    {
        $store = new Store();
        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.1, 0.5])),
            new VectorDocument(Uuid::v4(), new Vector([0.7, -0.3, 0.0])),
            new VectorDocument(Uuid::v4(), new Vector([0.3, 0.7, 0.1])),
        ]);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6]))));
        $this->assertCount(3, $result);

        $store->drop();

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6]))));
        $this->assertCount(0, $result);
    }

    public function testStoreCanSearchUsingCosineDistance()
    {
        $store = new Store();
        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.1, 0.5])),
            new VectorDocument(Uuid::v4(), new Vector([0.7, -0.3, 0.0])),
            new VectorDocument(Uuid::v4(), new Vector([0.3, 0.7, 0.1])),
        ]);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6]))));
        $this->assertCount(3, $result);
        $this->assertSame([0.1, 0.1, 0.5], $result[0]->getVector()->getData());

        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.1, 0.5])),
            new VectorDocument(Uuid::v4(), new Vector([0.7, -0.3, 0.0])),
            new VectorDocument(Uuid::v4(), new Vector([0.3, 0.7, 0.1])),
        ]);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6]))));
        $this->assertCount(6, $result);
        $this->assertSame([0.1, 0.1, 0.5], $result[0]->getVector()->getData());
    }

    public function testStoreCanSearchUsingCosineDistanceAndReturnCorrectOrder()
    {
        $store = new Store();
        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.1, 0.5])),
            new VectorDocument(Uuid::v4(), new Vector([0.7, -0.3, 0.0])),
            new VectorDocument(Uuid::v4(), new Vector([0.3, 0.7, 0.1])),
            new VectorDocument(Uuid::v4(), new Vector([0.3, 0.1, 0.6])),
            new VectorDocument(Uuid::v4(), new Vector([0.0, 0.1, 0.6])),
        ]);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6]))));
        $this->assertCount(5, $result);
        $this->assertSame([0.0, 0.1, 0.6], $result[0]->getVector()->getData());
        $this->assertSame([0.1, 0.1, 0.5], $result[1]->getVector()->getData());
        $this->assertSame([0.3, 0.1, 0.6], $result[2]->getVector()->getData());
        $this->assertSame([0.3, 0.7, 0.1], $result[3]->getVector()->getData());
        $this->assertSame([0.7, -0.3, 0.0], $result[4]->getVector()->getData());
    }

    public function testStoreCanSearchUsingCosineDistanceWithLimit()
    {
        $store = new Store();
        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.1, 0.5])),
            new VectorDocument(Uuid::v4(), new Vector([0.7, -0.3, 0.0])),
            new VectorDocument(Uuid::v4(), new Vector([0.3, 0.7, 0.1])),
        ]);

        $this->assertCount(1, iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6])), [
            'limit' => 1,
        ])));
    }

    public function testStoreCanSearchUsingAngularDistance()
    {
        $store = new Store(new DistanceCalculator(DistanceStrategy::ANGULAR_DISTANCE));
        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([1.0, 2.0, 3.0])),
            new VectorDocument(Uuid::v4(), new Vector([1.0, 5.0, 7.0])),
        ]);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([1.2, 2.3, 3.4]))));

        $this->assertCount(2, $result);
        $this->assertSame([1.0, 2.0, 3.0], $result[0]->getVector()->getData());
    }

    public function testStoreCanSearchUsingEuclideanDistance()
    {
        $store = new Store(new DistanceCalculator(DistanceStrategy::EUCLIDEAN_DISTANCE));
        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([1.0, 5.0, 7.0])),
            new VectorDocument(Uuid::v4(), new Vector([1.0, 2.0, 3.0])),
        ]);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([1.2, 2.3, 3.4]))));

        $this->assertCount(2, $result);
        $this->assertSame([1.0, 2.0, 3.0], $result[0]->getVector()->getData());
    }

    public function testStoreCanSearchUsingManhattanDistance()
    {
        $store = new Store(new DistanceCalculator(DistanceStrategy::MANHATTAN_DISTANCE));
        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([1.0, 2.0, 3.0])),
            new VectorDocument(Uuid::v4(), new Vector([1.0, 5.0, 7.0])),
        ]);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([1.2, 2.3, 3.4]))));

        $this->assertCount(2, $result);
        $this->assertSame([1.0, 2.0, 3.0], $result[0]->getVector()->getData());
    }

    public function testStoreCanSearchUsingChebyshevDistance()
    {
        $store = new Store(new DistanceCalculator(DistanceStrategy::CHEBYSHEV_DISTANCE));
        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([1.0, 2.0, 3.0])),
            new VectorDocument(Uuid::v4(), new Vector([1.0, 5.0, 7.0])),
        ]);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([1.2, 2.3, 3.4]))));

        $this->assertCount(2, $result);
        $this->assertSame([1.0, 2.0, 3.0], $result[0]->getVector()->getData());
    }

    public function testStoreCanSearchWithFilter()
    {
        $store = new Store();
        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.1, 0.5]), new Metadata(['category' => 'products', 'enabled' => true])),
            new VectorDocument(Uuid::v4(), new Vector([0.7, -0.3, 0.0]), new Metadata(['category' => 'articles', 'enabled' => true])),
            new VectorDocument(Uuid::v4(), new Vector([0.3, 0.7, 0.1]), new Metadata(['category' => 'products', 'enabled' => false])),
        ]);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6])), [
            'filter' => static fn (VectorDocumentInterface $doc) => 'products' === $doc->getMetadata()['category'],
        ]));

        $this->assertCount(2, $result);
        $this->assertSame('products', $result[0]->getMetadata()['category']);
        $this->assertSame('products', $result[1]->getMetadata()['category']);
    }

    public function testStoreCanSearchWithFilterAndLimit()
    {
        $store = new Store();
        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.1, 0.5]), new Metadata(['category' => 'products'])),
            new VectorDocument(Uuid::v4(), new Vector([0.7, -0.3, 0.0]), new Metadata(['category' => 'articles'])),
            new VectorDocument(Uuid::v4(), new Vector([0.3, 0.7, 0.1]), new Metadata(['category' => 'products'])),
            new VectorDocument(Uuid::v4(), new Vector([0.0, 0.1, 0.6]), new Metadata(['category' => 'products'])),
        ]);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6])), [
            'filter' => static fn (VectorDocumentInterface $doc) => 'products' === $doc->getMetadata()['category'],
            'limit' => 2,
        ]));

        $this->assertCount(2, $result);
        $this->assertSame('products', $result[0]->getMetadata()['category']);
        $this->assertSame('products', $result[1]->getMetadata()['category']);
    }

    public function testStoreCanSearchWithComplexFilter()
    {
        $store = new Store();
        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.1, 0.5]), new Metadata(['price' => 100, 'stock' => 5])),
            new VectorDocument(Uuid::v4(), new Vector([0.7, -0.3, 0.0]), new Metadata(['price' => 200, 'stock' => 0])),
            new VectorDocument(Uuid::v4(), new Vector([0.3, 0.7, 0.1]), new Metadata(['price' => 50, 'stock' => 10])),
        ]);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6])), [
            'filter' => static fn (VectorDocumentInterface $doc) => $doc->getMetadata()['price'] <= 150 && $doc->getMetadata()['stock'] > 0,
        ]));

        $this->assertCount(2, $result);
    }

    public function testStoreCanSearchWithNestedMetadataFilter()
    {
        $store = new Store();
        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.1, 0.5]), new Metadata(['options' => ['size' => 'S', 'color' => 'blue']])),
            new VectorDocument(Uuid::v4(), new Vector([0.7, -0.3, 0.0]), new Metadata(['options' => ['size' => 'M', 'color' => 'blue']])),
            new VectorDocument(Uuid::v4(), new Vector([0.3, 0.7, 0.1]), new Metadata(['options' => ['size' => 'S', 'color' => 'red']])),
        ]);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6])), [
            'filter' => static fn (VectorDocumentInterface $doc) => 'S' === $doc->getMetadata()['options']['size'],
        ]));

        $this->assertCount(2, $result);
        $this->assertSame('S', $result[0]->getMetadata()['options']['size']);
        $this->assertSame('S', $result[1]->getMetadata()['options']['size']);
    }

    public function testStoreCanSearchWithInArrayFilter()
    {
        $store = new Store();
        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.1, 0.5]), new Metadata(['brand' => 'Nike'])),
            new VectorDocument(Uuid::v4(), new Vector([0.7, -0.3, 0.0]), new Metadata(['brand' => 'Adidas'])),
            new VectorDocument(Uuid::v4(), new Vector([0.3, 0.7, 0.1]), new Metadata(['brand' => 'Generic'])),
        ]);

        $allowedBrands = ['Nike', 'Adidas', 'Puma'];
        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6])), [
            'filter' => static fn (VectorDocumentInterface $doc) => \in_array($doc->getMetadata()['brand'] ?? '', $allowedBrands, true),
        ]));

        $this->assertCount(2, $result);
    }

    public function testStoreCanRemoveSingleDocument()
    {
        $store = new Store();
        $id1 = Uuid::v4();
        $id2 = Uuid::v4();
        $id3 = Uuid::v4();

        $store->add([
            new VectorDocument($id1, new Vector([0.1, 0.1, 0.5])),
            new VectorDocument($id2, new Vector([0.7, -0.3, 0.0])),
            new VectorDocument($id3, new Vector([0.3, 0.7, 0.1])),
        ]);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6]))));
        $this->assertCount(3, $result);

        $store->remove((string) $id2);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6]))));
        $this->assertCount(2, $result);

        $ids = array_map(static fn (VectorDocumentInterface $doc) => (string) $doc->getId(), $result);
        $this->assertContains((string) $id1, $ids);
        $this->assertContains((string) $id3, $ids);
        $this->assertNotContains((string) $id2, $ids);
    }

    public function testStoreCanRemoveMultipleDocuments()
    {
        $store = new Store();
        $id1 = Uuid::v4();
        $id2 = Uuid::v4();
        $id3 = Uuid::v4();
        $id4 = Uuid::v4();

        $store->add([
            new VectorDocument($id1, new Vector([0.1, 0.1, 0.5])),
            new VectorDocument($id2, new Vector([0.7, -0.3, 0.0])),
            new VectorDocument($id3, new Vector([0.3, 0.7, 0.1])),
            new VectorDocument($id4, new Vector([0.0, 0.1, 0.6])),
        ]);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6]))));
        $this->assertCount(4, $result);

        $store->remove([(string) $id1, (string) $id3]);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6]))));
        $this->assertCount(2, $result);

        $ids = array_map(static fn (VectorDocumentInterface $doc) => (string) $doc->getId(), $result);
        $this->assertContains((string) $id2, $ids);
        $this->assertContains((string) $id4, $ids);
        $this->assertNotContains((string) $id1, $ids);
        $this->assertNotContains((string) $id3, $ids);
    }

    public function testStoreRemoveWithNonExistentIdDoesNothing()
    {
        $store = new Store();
        $id1 = Uuid::v4();
        $id2 = Uuid::v4();

        $store->add([
            new VectorDocument($id1, new Vector([0.1, 0.1, 0.5])),
            new VectorDocument($id2, new Vector([0.7, -0.3, 0.0])),
        ]);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6]))));
        $this->assertCount(2, $result);

        $store->remove('non-existent-id');

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6]))));
        $this->assertCount(2, $result);
    }

    public function testStoreRemoveReindexesArray()
    {
        $store = new Store();
        $id1 = Uuid::v4();
        $id2 = Uuid::v4();
        $id3 = Uuid::v4();

        $store->add([
            new VectorDocument($id1, new Vector([0.1, 0.1, 0.5])),
            new VectorDocument($id2, new Vector([0.7, -0.3, 0.0])),
            new VectorDocument($id3, new Vector([0.3, 0.7, 0.1])),
        ]);

        $store->remove((string) $id2);

        $result = iterator_to_array($store->query(new VectorQuery(new Vector([0.0, 0.1, 0.6]))));
        $this->assertCount(2, $result);

        // Verify array is properly indexed (0, 1) not (0, 2)
        $this->assertArrayHasKey(0, $result);
        $this->assertArrayHasKey(1, $result);
    }

    public function testStoreIgnoresHttpOptions()
    {
        $store = new Store();
        $options = ['http_options' => ['timeout' => 7.0]];

        $store->add(new VectorDocument('1', new Vector([0.1, 0.2])), $options);
        $store->remove('1', $options);
        $store->clear($options);

        $this->assertCount(0, $store);
    }

    public function testStoreAddThrowsExceptionOnUnknownOption()
    {
        $store = new Store();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->add(new VectorDocument('1', new Vector([0.1, 0.2])), ['foo' => 'bar']);
    }

    public function testStoreRemoveThrowsExceptionWhenOptionsProvided()
    {
        $store = new Store();
        $id = Uuid::v4();

        $store->add([
            new VectorDocument($id, new Vector([0.1, 0.1, 0.5])),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->remove((string) $id, ['unsupported' => 'option']);
    }

    public function testStoreSupportsAllQueryTypes()
    {
        $store = new Store();

        $this->assertTrue($store->supports(VectorQuery::class));
        $this->assertTrue($store->supports(SimilarQuery::class));
        $this->assertTrue($store->supports(TextQuery::class));
        $this->assertTrue($store->supports(HybridQuery::class));
    }

    public function testStoreCanSearchUsingTextQuery()
    {
        $store = new Store();
        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.1, 0.5]), new Metadata(['_text' => 'The quick brown fox'])),
            new VectorDocument(Uuid::v4(), new Vector([0.7, -0.3, 0.0]), new Metadata(['_text' => 'jumps over the lazy dog'])),
            new VectorDocument(Uuid::v4(), new Vector([0.3, 0.7, 0.1]), new Metadata(['_text' => 'Lorem ipsum dolor sit amet'])),
        ]);

        $result = iterator_to_array($store->query(new TextQuery('quick brown')));

        $this->assertCount(1, $result);
        $this->assertStringContainsString('quick brown', $result[0]->getMetadata()->getText());
    }

    public function testTextQueryIgnoresCaseForNonAsciiLetters()
    {
        $store = new Store();
        $store->add(new VectorDocument('city', new Vector([1.0, 0.0]), new Metadata(['_text' => 'Łódź'])));

        $result = iterator_to_array($store->query(new TextQuery(['Paris', 'łÓDŹ'])), false);

        $this->assertCount(1, $result);
    }

    public function testStoreCanSearchUsingTextQueryWithLimit()
    {
        $store = new Store();
        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.1, 0.5]), new Metadata(['_text' => 'The word test appears here'])),
            new VectorDocument(Uuid::v4(), new Vector([0.7, -0.3, 0.0]), new Metadata(['_text' => 'Another test document'])),
            new VectorDocument(Uuid::v4(), new Vector([0.3, 0.7, 0.1]), new Metadata(['_text' => 'Yet another test entry'])),
        ]);

        $result = iterator_to_array($store->query(new TextQuery('test'), ['limit' => 2]));

        $this->assertCount(2, $result);
    }

    public function testStoreCanSearchUsingHybridQuery()
    {
        $store = new Store();
        $id1 = Uuid::v4();
        $id2 = Uuid::v4();
        $id3 = Uuid::v4();

        $store->add([
            new VectorDocument($id1, new Vector([0.1, 0.1, 0.5]), new Metadata(['_text' => 'space exploration'])),
            new VectorDocument($id2, new Vector([0.0, 0.1, 0.6]), new Metadata(['_text' => 'deep space mission'])),
            new VectorDocument($id3, new Vector([0.9, 0.9, 0.9]), new Metadata(['_text' => 'cooking recipes'])),
        ]);

        $queryVector = new Vector([0.0, 0.1, 0.6]);
        $result = iterator_to_array($store->query(new HybridQuery($queryVector, 'space', 0.7)));

        // Should find documents matching either vector similarity or text content
        $this->assertGreaterThanOrEqual(2, \count($result));

        // Check that space-related documents are in results
        $texts = array_map(static fn (VectorDocumentInterface $doc) => $doc->getMetadata()->getText(), $result);
        $this->assertContains('deep space mission', $texts);
    }

    public function testStoreCanSearchUsingHybridQueryWithDifferentSemanticRatios()
    {
        $store = new Store();
        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.1, 0.5]), new Metadata(['_text' => 'vector match'])),
            new VectorDocument(Uuid::v4(), new Vector([0.0, 0.1, 0.6]), new Metadata(['_text' => 'exact text match'])),
        ]);

        $queryVector = new Vector([0.0, 0.1, 0.6]);

        // High semantic ratio (favor vector similarity)
        $resultHighSemantic = iterator_to_array($store->query(new HybridQuery($queryVector, 'exact text match', 0.9)));
        $this->assertNotEmpty($resultHighSemantic);

        // Low semantic ratio (favor text matching)
        $resultLowSemantic = iterator_to_array($store->query(new HybridQuery($queryVector, 'exact text match', 0.1)));
        $this->assertNotEmpty($resultLowSemantic);
    }

    public function testHybridQueryCombinesVectorDistanceAndTextMatch()
    {
        $store = new Store();
        $store->add([
            new VectorDocument('same', new Vector([1.0, 0.0]), new Metadata(['_text' => 'cafe'])),
            new VectorDocument('orthogonal', new Vector([0.0, 1.0]), new Metadata(['_text' => 'dentist'])),
        ]);

        $result = iterator_to_array($store->query(new HybridQuery(new Vector([1.0, 0.0]), 'dentist', 0.1)), false);

        $this->assertSame('orthogonal', $result[0]->getId());
        $this->assertEqualsWithDelta(0.1, $result[0]->getScore(), 0.0001);
        $this->assertSame('same', $result[1]->getId());
        $this->assertEqualsWithDelta(0.9, $result[1]->getScore(), 0.0001);
    }

    public function testHybridQueryWithLimit()
    {
        $store = new Store();
        $store->add([
            new VectorDocument('same', new Vector([1.0, 0.0]), new Metadata(['_text' => 'cafe'])),
            new VectorDocument('orthogonal', new Vector([0.0, 1.0]), new Metadata(['_text' => 'dentist'])),
        ]);

        $result = iterator_to_array($store->query(new HybridQuery(new Vector([1.0, 0.0]), 'dentist', 0.1), ['limit' => 1]), false);

        $this->assertCount(1, $result);
        $this->assertSame('orthogonal', $result[0]->getId());
    }

    public function testHybridQueryWithFilter()
    {
        $store = new Store();
        $store->add([
            new VectorDocument('same', new Vector([1.0, 0.0]), new Metadata(['_text' => 'cafe', 'category' => 'food'])),
            new VectorDocument('orthogonal', new Vector([0.0, 1.0]), new Metadata(['_text' => 'dentist', 'category' => 'health'])),
        ]);

        $result = iterator_to_array($store->query(new HybridQuery(new Vector([1.0, 0.0]), 'dentist', 0.1), [
            'filter' => static fn (VectorDocumentInterface $doc) => 'food' === $doc->getMetadata()['category'],
        ]), false);

        $this->assertCount(1, $result);
        $this->assertSame('same', $result[0]->getId());
    }

    public function testHybridQueryKeepsVectorRankingWhenDistancesAreClose()
    {
        $store = new Store();
        $store->add([
            new VectorDocument('near', new Vector([1.0, 0.0]), new Metadata(['_text' => 'cafe'])),
            new VectorDocument('far', new Vector([1.0, 0.9]), new Metadata(['_text' => 'dentist'])),
            new VectorDocument('farther', new Vector([1.0, 1.0]), new Metadata(['_text' => 'cafe'])),
        ]);

        $result = iterator_to_array($store->query(new HybridQuery(new Vector([1.0, 0.0]), 'dentist', 0.9)), false);

        $this->assertSame(['near', 'far', 'farther'], array_map(static fn (VectorDocumentInterface $doc) => $doc->getId(), $result));
    }

    public function testHybridQueryDoesNotLetOneKeywordHitOutweighACloserVector()
    {
        $store = new Store();
        $store->add([
            new VectorDocument('near', new Vector([1.0, 0.1]), new Metadata(['_text' => 'cafe'])),
            new VectorDocument('far', new Vector([1.0, 0.3]), new Metadata(['_text' => 'dentist'])),
        ]);

        $result = iterator_to_array($store->query(new HybridQuery(new Vector([1.0, 0.0]), 'dentist', 0.75)), false);

        $this->assertSame(['near', 'far'], array_map(static fn (VectorDocumentInterface $doc) => $doc->getId(), $result));
    }

    public function testHybridQueryWithoutSemanticRatioOnlyReturnsTextMatches()
    {
        $store = new Store();
        $store->add([
            new VectorDocument('same', new Vector([1.0, 0.0]), new Metadata(['_text' => 'cafe'])),
            new VectorDocument('orthogonal', new Vector([0.0, 1.0]), new Metadata(['_text' => 'dentist'])),
        ]);

        $result = iterator_to_array($store->query(new HybridQuery(new Vector([1.0, 0.0]), 'dentist', 0.0)), false);

        $this->assertCount(1, $result);
        $this->assertSame('orthogonal', $result[0]->getId());
    }

    public function testHybridQueryRanksNonAsciiKeywordMatchesIgnoringCase()
    {
        $store = new Store();
        $vector = new Vector([1.0, 0.0]);
        $store->add([
            new VectorDocument('other', $vector, new Metadata(['_text' => 'School'])),
            new VectorDocument('match', $vector, new Metadata(['_text' => 'École'])),
        ]);

        $result = iterator_to_array($store->query(new HybridQuery($vector, 'école', 0.5), ['limit' => 1]), false);

        $this->assertSame('match', $result[0]->getId());
    }

    public function testHybridQueryThrowsExceptionForInvalidSemanticRatio()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Semantic ratio must be between 0.0 and 1.0');
        $this->expectExceptionCode(0);

        new HybridQuery(new Vector([0.1, 0.2, 0.3]), 'test', 1.5);
    }

    public function testStoreThrowsExceptionForUnsupportedQueryType()
    {
        $store = new Store();

        // Create a mock query type that InMemory store doesn't support
        $unsupportedQuery = new class implements QueryInterface {
        };

        $this->expectException(UnsupportedQueryTypeException::class);
        $this->expectExceptionMessageMatches('/not supported/');
        $this->expectExceptionCode(0);

        $store->query($unsupportedQuery);
    }

    public function testStoreSupportsVectorQuery()
    {
        $store = new Store();
        $this->assertTrue($store->supports(VectorQuery::class));
    }

    public function testStoreSupportsTextQuery()
    {
        $store = new Store();
        $this->assertTrue($store->supports(TextQuery::class));
    }

    public function testStoreSupportsHybridQuery()
    {
        $store = new Store();
        $this->assertTrue($store->supports(HybridQuery::class));
    }

    public function testResetClearsDocuments()
    {
        $store = new Store();
        $store->add(new VectorDocument('1', new Vector([1.0, 2.0])));
        $store->add(new VectorDocument('2', new Vector([3.0, 4.0])));

        $this->assertCount(2, iterator_to_array($store->query(new VectorQuery(new Vector([1.0, 2.0])))));

        $store->reset();

        $this->assertCount(0, iterator_to_array($store->query(new VectorQuery(new Vector([1.0, 2.0])))));
    }

    public function testFindReturnsTheDocument()
    {
        $store = new Store();
        $store->add([
            new VectorDocument('1', new Vector([1.0, 0.0]), new Metadata(['name' => 'first'])),
            new VectorDocument('2', new Vector([0.0, 1.0]), new Metadata(['name' => 'second'])),
        ]);

        $document = $store->find('2');

        $this->assertNotNull($document);
        $this->assertSame('2', $document->getId());
        $this->assertSame([0.0, 1.0], $document->getVector()->getData());
        $this->assertSame('second', $document->getMetadata()['name']);
    }

    public function testFindReturnsNullForAnUnknownId()
    {
        $store = new Store();
        $store->add(new VectorDocument('1', new Vector([1.0, 0.0])));

        $this->assertNull($store->find('2'));
    }

    public function testFindReturnsTheDocumentAddedLastUnderAnId()
    {
        $store = new Store();
        $store->add(new VectorDocument('1', new Vector([1.0, 0.0]), new Metadata(['name' => 'old'])));
        $store->add(new VectorDocument('1', new Vector([0.0, 1.0]), new Metadata(['name' => 'new'])));

        $this->assertSame('new', $store->find('1')?->getMetadata()['name']);
    }

    public function testSimilarQueryLeavesTheDocumentOut()
    {
        $store = new Store();
        $store->add([
            new VectorDocument('source', new Vector([1.0, 0.0])),
            new VectorDocument('far', new Vector([0.0, 1.0])),
            new VectorDocument('near', new Vector([0.9, 0.1])),
            new VectorDocument('nearer', new Vector([0.99, 0.01])),
        ]);

        $ids = array_map(static fn (VectorDocumentInterface $document) => $document->getId(), iterator_to_array($store->query(new SimilarQuery('source'), ['limit' => 2]), false));

        $this->assertSame(['nearer', 'near'], $ids);
    }

    public function testSimilarQueryGetsPastADocumentAddedSeveralTimes()
    {
        $store = new Store();
        for ($i = 0; $i < 5; ++$i) {
            $store->add(new VectorDocument('source', new Vector([1.0, 0.0])));
        }
        $store->add([
            new VectorDocument('far', new Vector([0.0, 1.0])),
            new VectorDocument('near', new Vector([0.9, 0.1])),
        ]);

        foreach ([1 => ['near'], 2 => ['near', 'far'], 3 => ['near', 'far']] as $limit => $expectedIds) {
            $ids = array_map(static fn (VectorDocumentInterface $document) => $document->getId(), iterator_to_array($store->query(new SimilarQuery('source'), ['limit' => $limit]), false));

            $this->assertSame($expectedIds, $ids);
        }
    }

    public function testSimilarQueryWithoutLimitReturnsAllOtherDocuments()
    {
        $store = new Store();
        $store->add([
            new VectorDocument('source', new Vector([1.0, 0.0])),
            new VectorDocument('far', new Vector([0.0, 1.0])),
            new VectorDocument('near', new Vector([0.9, 0.1])),
        ]);

        $ids = array_map(static fn (VectorDocumentInterface $document) => $document->getId(), iterator_to_array($store->query(new SimilarQuery('source')), false));

        $this->assertSame(['near', 'far'], $ids);
    }

    public function testSimilarQueryKeepsTheLimitWhenTheFilterLeavesTheDocumentOut()
    {
        $store = new Store();
        $store->add([
            new VectorDocument('source', new Vector([1.0, 0.0]), new Metadata(['category' => 'books'])),
            new VectorDocument('far', new Vector([0.0, 1.0]), new Metadata(['category' => 'games'])),
            new VectorDocument('near', new Vector([0.9, 0.1]), new Metadata(['category' => 'games'])),
        ]);

        $ids = array_map(static fn (VectorDocumentInterface $document) => $document->getId(), iterator_to_array($store->query(new SimilarQuery('source'), [
            'limit' => 1,
            'filter' => static fn (VectorDocumentInterface $document): bool => 'games' === $document->getMetadata()['category'],
        ]), false));

        $this->assertSame(['near'], $ids);
    }

    public function testSimilarQueryToAnUnknownDocumentReturnsNothing()
    {
        $store = new Store();
        $store->add(new VectorDocument('1', new Vector([1.0, 0.0])));

        $this->assertSame([], iterator_to_array($store->query(new SimilarQuery('2')), false));
    }
}
