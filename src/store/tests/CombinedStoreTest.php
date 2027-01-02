<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\CombinedStore;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\ExceptionInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\UnsupportedQueryTypeException;
use Symfony\AI\Store\InMemory\Store as InMemoryStore;
use Symfony\AI\Store\Query\HybridQuery;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\TextQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\AI\Store\StoreInterface;

final class CombinedStoreTest extends TestCase
{
    /**
     * @param list<int|string> $keys
     */
    #[DataProvider('provideResultKeys')]
    public function testRrfUsesResultOrderInsteadOfKeys(bool $vectorResults, array $keys)
    {
        $documents = [
            new VectorDocument('doc-a', new Vector([1.0, 0.0]), new Metadata(['source' => 'a']), 0.9),
            new VectorDocument('doc-b', new Vector([0.0, 1.0]), new Metadata(['source' => 'b']), 0.8),
        ];
        $results = (static function () use ($documents, $keys): \Generator {
            foreach ($documents as $position => $document) {
                yield $keys[$position] => $document;
            }
        })();

        $vectorStore = $this->createStub(StoreInterface::class);
        $vectorStore->method('query')->willReturn($vectorResults ? $results : []);

        $textStore = $this->createStub(StoreInterface::class);
        $textStore->method('query')->willReturn($vectorResults ? [] : $results);

        $store = new CombinedStore($vectorStore, $textStore);
        $results = iterator_to_array($store->query(new HybridQuery(new Vector([1.0, 0.0]), 'test query')));

        $this->assertCount(2, $results);
        foreach ($documents as $position => $document) {
            $this->assertSame($document->getId(), $results[$position]->getId());
            $this->assertEqualsWithDelta(1.0 / (61 + $position), $results[$position]->getScore(), 1e-12);
            $this->assertSame($document->getVector(), $results[$position]->getVector());
            $this->assertSame($document->getMetadata(), $results[$position]->getMetadata());
        }
    }

    /**
     * @return iterable<string, array{bool, list<int|string>}>
     */
    public static function provideResultKeys(): iterable
    {
        foreach ([true, false] as $vectorResults) {
            foreach (['list' => [0, 1], 'sparse' => [7, 42], 'negative' => [-3, 11], 'string' => ['doc-a', 'doc-b'], 'repeated' => [0, 0]] as $name => $keys) {
                yield ($vectorResults ? 'vector ' : 'text ').$name => [$vectorResults, $keys];
            }
        }
    }

    public function testRrfRanksFilteredInMemoryResults()
    {
        $docA = new VectorDocument('doc-a', new Vector([1.0, 0.0]), new Metadata([Metadata::KEY_TEXT => 'needle A']));
        $docB = new VectorDocument('doc-b', new Vector([0.0, 1.0]), new Metadata([Metadata::KEY_TEXT => 'needle B']));
        $docC = new VectorDocument('doc-c', new Vector([0.9, 0.1]));

        $vectorStore = new InMemoryStore();
        $vectorStore->add([$docA, $docC, $docB]);

        $textStore = new InMemoryStore();
        $textStore->add([
            new VectorDocument('other-0', new Vector([1.0, 0.0])),
            $docB,
            new VectorDocument('other-2', new Vector([1.0, 0.0])),
            new VectorDocument('other-3', new Vector([1.0, 0.0])),
            $docA,
        ]);

        $store = new CombinedStore($vectorStore, $textStore);
        $results = iterator_to_array($store->query(new HybridQuery(new Vector([1.0, 0.0]), 'needle')));

        $this->assertSame(['doc-a', 'doc-b', 'doc-c'], \array_map(static fn (VectorDocumentInterface $document): int|string => $document->getId(), $results));
        $this->assertEqualsWithDelta(1.0 / 61 + 1.0 / 62, $results[0]->getScore(), 1e-12);
        $this->assertEqualsWithDelta(1.0 / 63 + 1.0 / 61, $results[1]->getScore(), 1e-12);
        $this->assertEqualsWithDelta(1.0 / 62, $results[2]->getScore(), 1e-12);
    }

    public function testRrfScoringWithKnownRanks()
    {
        $docA = new VectorDocument('doc-a', new Vector([0.1, 0.2]), new Metadata([Metadata::KEY_TEXT => 'Document A']));
        $docB = new VectorDocument('doc-b', new Vector([0.3, 0.4]), new Metadata([Metadata::KEY_TEXT => 'Document B']));
        $docC = new VectorDocument('doc-c', new Vector([0.5, 0.6]), new Metadata([Metadata::KEY_TEXT => 'Document C']));

        $vectorStore = $this->createMock(StoreInterface::class);
        $vectorStore->method('supports')->willReturnMap([
            [VectorQuery::class, true],
        ]);
        $vectorStore->method('query')->willReturn([$docA, $docB]);

        $textStore = $this->createMock(StoreInterface::class);
        $textStore->method('supports')->willReturnMap([
            [TextQuery::class, true],
        ]);
        $textStore->method('query')->willReturn([$docB, $docC]);

        $store = new CombinedStore($vectorStore, $textStore, 60);

        $query = new HybridQuery(new Vector([0.1, 0.2]), 'test query');
        $results = iterator_to_array($store->query($query));

        // docB appears in both lists (rank 2 in vector, rank 1 in text) so should score highest
        $this->assertCount(3, $results);
        $this->assertSame('doc-b', $results[0]->getId());
    }

    public function testHybridQueryReturnsAtMostTheLimit()
    {
        $docA = new VectorDocument('doc-a', new Vector([0.1, 0.2]));
        $docB = new VectorDocument('doc-b', new Vector([0.3, 0.4]));
        $docC = new VectorDocument('doc-c', new Vector([0.5, 0.6]));

        $vectorStore = $this->createMock(StoreInterface::class);
        $vectorStore->method('supports')->willReturnMap([
            [VectorQuery::class, true],
        ]);
        $vectorStore->method('query')->willReturn([$docA, $docB]);

        $textStore = $this->createMock(StoreInterface::class);
        $textStore->method('supports')->willReturnMap([
            [TextQuery::class, true],
        ]);
        $textStore->method('query')->willReturn([$docC, $docB]);

        $store = new CombinedStore($vectorStore, $textStore, 60);

        $results = iterator_to_array($store->query(new HybridQuery(new Vector([0.1, 0.2]), 'test query'), ['limit' => 2]));

        $this->assertCount(2, $results);
        $this->assertSame('doc-b', $results[0]->getId());
    }

    public function testHybridQueryOverFetchesFromTheSubStores()
    {
        $vectorStore = $this->createMock(StoreInterface::class);
        $vectorStore->method('supports')->willReturnMap([
            [VectorQuery::class, true],
        ]);
        $vectorStore->expects($this->once())
            ->method('query')
            ->with($this->isInstanceOf(VectorQuery::class), ['limit' => 6])
            ->willReturn([]);

        $textStore = $this->createMock(StoreInterface::class);
        $textStore->method('supports')->willReturnMap([
            [TextQuery::class, true],
        ]);
        $textStore->expects($this->once())
            ->method('query')
            ->with($this->isInstanceOf(TextQuery::class), ['limit' => 6])
            ->willReturn([]);

        $store = new CombinedStore($vectorStore, $textStore, 60, 3);

        iterator_to_array($store->query(new HybridQuery(new Vector([0.1, 0.2]), 'test query'), ['limit' => 2]));
    }

    #[TestWith([0])]
    #[TestWith([-1])]
    public function testThrowsOnOverFetchFactorBelowOne(int $overFetchFactor)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The over-fetch factor must be at least 1, %d given.', $overFetchFactor));

        new CombinedStore($this->createStub(StoreInterface::class), $this->createStub(StoreInterface::class), 60, $overFetchFactor);
    }

    public function testRrfScoresAreUpdatedOnDocuments()
    {
        $doc = new VectorDocument('doc-1', new Vector([0.1, 0.2]));

        $vectorStore = $this->createMock(StoreInterface::class);
        $vectorStore->method('supports')->willReturnMap([
            [VectorQuery::class, true],
        ]);
        $vectorStore->method('query')->willReturn([$doc]);

        $textStore = $this->createMock(StoreInterface::class);
        $textStore->method('supports')->willReturnMap([
            [TextQuery::class, true],
        ]);
        $textStore->method('query')->willReturn([$doc]);

        $store = new CombinedStore($vectorStore, $textStore, 60);

        $query = new HybridQuery(new Vector([0.1, 0.2]), 'test query');
        $results = iterator_to_array($store->query($query));

        $this->assertCount(1, $results);
        // Score should be sum of RRF contributions from both lists: 2 * (1 / (60 + 0 + 1))
        $expectedScore = 2.0 / 61.0;
        $this->assertEqualsWithDelta($expectedScore, $results[0]->getScore(), 0.0001);
    }

    public function testRrfCountsEachIdOncePerList()
    {
        $docA = new VectorDocument('doc-a', new Vector([0.1, 0.2]));
        $docB = new VectorDocument('doc-b', new Vector([0.3, 0.4]));

        $vectorStore = $this->createStub(StoreInterface::class);
        $vectorStore->method('query')->willReturn([$docA, $docB, $docB]);

        $textStore = $this->createStub(StoreInterface::class);
        $textStore->method('query')->willReturn([$docA, $docB, $docB]);

        $store = new CombinedStore($vectorStore, $textStore);
        $results = iterator_to_array($store->query(new HybridQuery(new Vector([0.1, 0.2]), 'test query')));

        $this->assertCount(2, $results);
        $this->assertSame('doc-a', $results[0]->getId());
        $this->assertEqualsWithDelta(2.0 / 61.0, $results[0]->getScore(), 1e-12);
        $this->assertSame('doc-b', $results[1]->getId());
        $this->assertEqualsWithDelta(2.0 / 62.0, $results[1]->getScore(), 1e-12);
    }

    public function testRrfKeepsTheFirstCopyOfEachId()
    {
        $first = new VectorDocument('doc-a', new Vector([0.1, 0.2]), new Metadata([Metadata::KEY_TEXT => 'first']));
        $second = new VectorDocument('doc-a', new Vector([0.3, 0.4]), new Metadata([Metadata::KEY_TEXT => 'second']));

        $vectorStore = $this->createStub(StoreInterface::class);
        $vectorStore->method('query')->willReturn([$first, $second]);

        $textStore = $this->createStub(StoreInterface::class);
        $textStore->method('query')->willReturn([$first, $second]);

        $store = new CombinedStore($vectorStore, $textStore);
        $results = iterator_to_array($store->query(new HybridQuery(new Vector([0.1, 0.2]), 'test query')));

        $this->assertCount(1, $results);
        $this->assertSame('first', $results[0]->getMetadata()->getText());
        $this->assertSame($first->getVector(), $results[0]->getVector());
        $this->assertEqualsWithDelta(2.0 / 61.0, $results[0]->getScore(), 1e-12);
    }

    public function testHybridQueryDecomposesIntoVectorAndTextQueries()
    {
        $vectorStore = $this->createMock(StoreInterface::class);
        $vectorStore->method('supports')->willReturnMap([
            [VectorQuery::class, true],
        ]);
        $vectorStore->expects($this->once())
            ->method('query')
            ->with($this->isInstanceOf(VectorQuery::class), $this->anything())
            ->willReturn([]);

        $textStore = $this->createMock(StoreInterface::class);
        $textStore->method('supports')->willReturnMap([
            [TextQuery::class, true],
        ]);
        $textStore->expects($this->once())
            ->method('query')
            ->with($this->isInstanceOf(TextQuery::class), $this->anything())
            ->willReturn([]);

        $store = new CombinedStore($vectorStore, $textStore);

        $query = new HybridQuery(new Vector([0.1, 0.2]), 'test query');
        iterator_to_array($store->query($query));
    }

    public function testNonHybridVectorQueryForwardsToVectorStore()
    {
        $doc = new VectorDocument('doc-1', new Vector([0.1, 0.2]));

        $vectorStore = $this->createMock(StoreInterface::class);
        $vectorStore->method('supports')->willReturnMap([
            [VectorQuery::class, true],
        ]);
        $vectorStore->expects($this->once())
            ->method('query')
            ->willReturn([$doc]);

        $textStore = $this->createMock(StoreInterface::class);
        $textStore->expects($this->never())->method('query');

        $store = new CombinedStore($vectorStore, $textStore);

        $query = new VectorQuery(new Vector([0.1, 0.2]));
        $results = iterator_to_array($store->query($query));

        $this->assertCount(1, $results);
        $this->assertSame('doc-1', $results[0]->getId());
    }

    public function testNonHybridTextQueryForwardsToTextStore()
    {
        $doc = new VectorDocument('doc-1', new Vector([0.1, 0.2]));

        $vectorStore = $this->createMock(StoreInterface::class);
        $vectorStore->method('supports')->willReturnMap([
            [VectorQuery::class, true],
        ]);
        $vectorStore->expects($this->never())->method('query');

        $textStore = $this->createMock(StoreInterface::class);
        $textStore->method('supports')->willReturnMap([
            [TextQuery::class, true],
        ]);
        $textStore->expects($this->once())
            ->method('query')
            ->willReturn([$doc]);

        $store = new CombinedStore($vectorStore, $textStore);

        $query = new TextQuery('test query');
        $results = iterator_to_array($store->query($query));

        $this->assertCount(1, $results);
    }

    public function testUnsupportedQueryThrowsAnExceptionOfTheComponent()
    {
        $innerStore = $this->createStub(StoreInterface::class);
        $innerStore->method('supports')->willReturn(false);

        $this->expectException(ExceptionInterface::class);

        (new CombinedStore($innerStore, $innerStore))->query(new VectorQuery(new Vector([0.1, 0.2])));
    }

    public function testUnsupportedQueryThrowsException()
    {
        $vectorStore = $this->createMock(StoreInterface::class);
        $vectorStore->method('supports')->willReturn(false);

        $textStore = $this->createMock(StoreInterface::class);
        $textStore->method('supports')->willReturn(false);

        $store = new CombinedStore($vectorStore, $textStore);

        $this->expectException(UnsupportedQueryTypeException::class);

        $store->query(new VectorQuery(new Vector([0.1, 0.2])));
    }

    public function testSupportsHybridQueryWhenBothSubStoresSupport()
    {
        $vectorStore = $this->createMock(StoreInterface::class);
        $vectorStore->method('supports')->willReturnMap([
            [VectorQuery::class, true],
            [TextQuery::class, false],
            [HybridQuery::class, false],
        ]);

        $textStore = $this->createMock(StoreInterface::class);
        $textStore->method('supports')->willReturnMap([
            [VectorQuery::class, false],
            [TextQuery::class, true],
            [HybridQuery::class, false],
        ]);

        $store = new CombinedStore($vectorStore, $textStore);

        $this->assertTrue($store->supports(HybridQuery::class));
        $this->assertTrue($store->supports(VectorQuery::class));
        $this->assertTrue($store->supports(TextQuery::class));
    }

    public function testDoesNotSupportHybridQueryWhenVectorStoreDoesNotSupportVectorQuery()
    {
        $vectorStore = $this->createMock(StoreInterface::class);
        $vectorStore->method('supports')->willReturn(false);

        $textStore = $this->createMock(StoreInterface::class);
        $textStore->method('supports')->willReturnMap([
            [TextQuery::class, true],
        ]);

        $store = new CombinedStore($vectorStore, $textStore);

        $this->assertFalse($store->supports(HybridQuery::class));
    }

    public function testAddDelegatesToBothStoresWhenDifferentInstances()
    {
        $doc = new VectorDocument('doc-1', new Vector([0.1, 0.2]));

        $vectorStore = $this->createMock(StoreInterface::class);
        $vectorStore->expects($this->once())->method('add')->with($doc);

        $textStore = $this->createMock(StoreInterface::class);
        $textStore->expects($this->once())->method('add')->with($doc);

        $store = new CombinedStore($vectorStore, $textStore);
        $store->add($doc);
    }

    public function testAddDelegatesToStoreOnceWhenSameInstance()
    {
        $doc = new VectorDocument('doc-1', new Vector([0.1, 0.2]));

        $sharedStore = $this->createMock(StoreInterface::class);
        $sharedStore->expects($this->once())->method('add')->with($doc);

        $store = new CombinedStore($sharedStore, $sharedStore);
        $store->add($doc);
    }

    public function testRemoveDelegatesToBothStoresWhenDifferentInstances()
    {
        $vectorStore = $this->createMock(StoreInterface::class);
        $vectorStore->expects($this->once())->method('remove')->with('doc-1');

        $textStore = $this->createMock(StoreInterface::class);
        $textStore->expects($this->once())->method('remove')->with('doc-1');

        $store = new CombinedStore($vectorStore, $textStore);
        $store->remove('doc-1');
    }

    public function testRemoveDelegatesToStoreOnceWhenSameInstance()
    {
        $sharedStore = $this->createMock(StoreInterface::class);
        $sharedStore->expects($this->once())->method('remove')->with('doc-1');

        $store = new CombinedStore($sharedStore, $sharedStore);
        $store->remove('doc-1');
    }

    public function testCountReturnsSumOfBothStoresWhenDifferentInstances()
    {
        $vectorStore = $this->createMock(StoreInterface::class);
        $vectorStore->method('count')->willReturn(3);

        $textStore = $this->createMock(StoreInterface::class);
        $textStore->method('count')->willReturn(5);

        $store = new CombinedStore($vectorStore, $textStore);

        $this->assertSame(8, $store->count());
    }

    public function testCountDelegatesToStoreOnceWhenSameInstance()
    {
        $sharedStore = $this->createMock(StoreInterface::class);
        $sharedStore->expects($this->once())->method('count')->willReturn(4);

        $store = new CombinedStore($sharedStore, $sharedStore);

        $this->assertSame(4, $store->count());
    }

    public function testFindDelegatesToVectorStore()
    {
        $document = new VectorDocument('doc', new Vector([0.1, 0.2, 0.3]));

        $vectorStore = $this->createMock(StoreInterface::class);
        $vectorStore->expects($this->once())->method('find')->with($document->getId(), ['foo' => 'bar'])->willReturn($document);

        $textStore = $this->createMock(StoreInterface::class);
        $textStore->expects($this->never())->method('find');

        $store = new CombinedStore($vectorStore, $textStore);

        $this->assertSame($document, $store->find($document->getId(), ['foo' => 'bar']));
    }

    public function testSimilarQueryDelegatesToVectorStore()
    {
        $document = new VectorDocument('doc', new Vector([0.1, 0.2, 0.3]));

        $query = new SimilarQuery('source');

        $vectorStore = $this->createMock(StoreInterface::class);
        $vectorStore->method('supports')->with(SimilarQuery::class)->willReturn(true);
        $vectorStore->expects($this->once())->method('query')->with($query, ['limit' => 3])->willReturn([$document]);

        $textStore = $this->createMock(StoreInterface::class);
        $textStore->expects($this->never())->method('query');

        $store = new CombinedStore($vectorStore, $textStore);

        $this->assertTrue($store->supports(SimilarQuery::class));
        $this->assertSame([$document], $store->query($query, ['limit' => 3]));
    }

    public function testSimilarQueryIsNotSupportedWhenOnlyTheTextStoreSupportsIt()
    {
        $vectorStore = $this->createMock(StoreInterface::class);
        $vectorStore->method('supports')->willReturn(false);

        $store = new CombinedStore($vectorStore, new InMemoryStore());

        $this->assertFalse($store->supports(SimilarQuery::class));

        $this->expectException(UnsupportedQueryTypeException::class);

        $store->query(new SimilarQuery('source'));
    }

    public function testHttpOptionsCanBeGivenToStoresThatIgnoreThem()
    {
        $vectorStore = new InMemoryStore();
        $textStore = new InMemoryStore();
        $store = new CombinedStore($vectorStore, $textStore);
        $options = ['http_options' => ['timeout' => 7.0]];

        $store->add([new VectorDocument('1', new Vector([0.1])), new VectorDocument('2', new Vector([0.2]))], $options);
        $store->remove('1', $options);

        $this->assertCount(1, $vectorStore);
        $this->assertCount(1, $textStore);

        $store->clear($options);

        $this->assertCount(0, $vectorStore);
        $this->assertCount(0, $textStore);
    }
}
