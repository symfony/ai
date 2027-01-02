<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Vektor\Tests;

use Centamiv\Vektor\Services\Indexer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Bridge\Vektor\Store;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\RuntimeException;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;

final class StoreTest extends TestCase
{
    public function testStoreCannotSetupWithOptions()
    {
        $store = new Store(sys_get_temp_dir());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');
        $this->expectExceptionCode(0);
        $store->setup([
            'foo' => 'bar',
        ]);
    }

    public function testRemoveRejectsOptions()
    {
        $store = new Store(sys_get_temp_dir());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');

        $store->remove('id', ['foo' => 'bar']);
    }

    public function testStoreCannotDropUndefinedDirectory()
    {
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->expects($this->once())->method('exists')->willReturn(false);
        $filesystem->expects($this->never())->method('remove');

        $store = new Store(sys_get_temp_dir(), 1536, $filesystem);

        $store->drop();
    }

    public function testStoreCanDropExistingDirectory()
    {
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->expects($this->once())->method('exists')->willReturn(true);
        $filesystem->expects($this->once())->method('remove');

        $store = new Store(sys_get_temp_dir(), 1536, $filesystem);

        $store->drop();
    }

    public function testStoreCanOptimize()
    {
        $store = new Store(sys_get_temp_dir(), 3);
        $store->setup();

        $store->drop([
            'optimize' => true,
        ]);

        $results = $store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])));

        $this->assertCount(0, iterator_to_array($results));

        $store->drop();
    }

    public function testStoreCannotClearWithOptions()
    {
        $store = new Store(sys_get_temp_dir());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No supported options.');
        $this->expectExceptionCode(0);
        $store->clear([
            'foo' => 'bar',
        ]);
    }

    public function testStoreCanClearAndStaysUsable()
    {
        $store = new Store(sys_get_temp_dir(), 3);
        $store->setup();

        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2, 0.3])),
        ]);

        $store->clear();

        $this->assertCount(0, iterator_to_array($store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])))));

        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.4, 0.5, 0.6])),
        ]);

        $this->assertCount(1, iterator_to_array($store->query(new VectorQuery(new Vector([0.4, 0.5, 0.6])))));

        $store->drop();
    }

    public function testStoreCanAddThenSearch()
    {
        $store = new Store(sys_get_temp_dir(), 3);
        $store->setup();

        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2, 0.3])),
        ]);

        $results = $store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])));

        $this->assertCount(1, iterator_to_array($results));

        $store->drop();
    }

    public function testStoreReturnsAsManyResultsAsTheLimit()
    {
        $store = new Store(sys_get_temp_dir(), 3);
        $store->setup();

        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2, 0.3])),
            new VectorDocument(Uuid::v4(), new Vector([0.4, 0.5, 0.6])),
            new VectorDocument(Uuid::v4(), new Vector([0.7, 0.8, 0.9])),
        ]);

        $results = $store->query(new VectorQuery(new Vector([0.1, 0.2, 0.3])), ['limit' => 2]);

        $this->assertCount(2, iterator_to_array($results));

        $store->drop();
    }

    public function testStoresKeepTheirOwnDirectoryAndDimensions()
    {
        $directory = sys_get_temp_dir().'/vektor-'.Uuid::v4()->toRfc4122();
        $first = new Store($directory.'/first', 3);
        $second = new Store($directory.'/second', 4);
        $firstId = Uuid::v4()->toRfc4122();
        $secondId = Uuid::v4()->toRfc4122();
        $removedId = Uuid::v4()->toRfc4122();

        try {
            $first->setup();
            $second->setup();

            $first->add(new VectorDocument($firstId, new Vector([0.1, 0.2, 0.3])));
            $second->add([
                new VectorDocument($secondId, new Vector([0.1, 0.2, 0.3, 0.4])),
                new VectorDocument($removedId, new Vector([0.4, 0.3, 0.2, 0.1])),
            ]);
            $second->remove($removedId);

            $this->assertCount(1, $first);
            $this->assertCount(1, $second);
            $firstResults = iterator_to_array($first->query(new VectorQuery(new Vector([0.1, 0.2, 0.3]))));
            $secondResults = iterator_to_array($second->query(new VectorQuery(new Vector([0.1, 0.2, 0.3, 0.4]))));
            $this->assertCount(1, $firstResults);
            $this->assertCount(1, $secondResults);
            $this->assertSame($firstId, $firstResults[0]->getId());
            $this->assertSame($secondId, $secondResults[0]->getId());
            $this->assertSame([0.1, 0.2, 0.3], \array_map(static fn (float $value): float => round($value, 1), $first->find($firstId)?->getVector()->getData() ?? []));
            $this->assertNull($first->find($secondId));
            $this->assertSame($secondId, $second->find($secondId)?->getId());

            $first->remove($firstId);
            $this->assertCount(0, $first);
            $this->assertCount(1, $second);
            $secondContents = file_get_contents($directory.'/second/vektor/vector.bin');

            $first->drop(['optimize' => true]);

            $this->assertSame($secondContents, file_get_contents($directory.'/second/vektor/vector.bin'));
            $this->assertCount(1, $second);
        } finally {
            (new Filesystem())->remove($directory);
        }
    }

    public function testFindReturnsTheDocumentWithItsVectorAndMetadata()
    {
        $store = new Store(sys_get_temp_dir(), 3);
        $store->setup();

        $id = Uuid::v4()->toRfc4122();

        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.7, 0.8, 0.9])),
            new VectorDocument($id, new Vector([0.1, 0.2, 0.3]), new Metadata(['title' => 'Found'])),
        ]);

        $document = $store->find($id);

        $this->assertNotNull($document);
        $this->assertSame($id, $document->getId());
        $this->assertEqualsWithDelta([0.1, 0.2, 0.3], $document->getVector()->getData(), 0.0001);
        $this->assertSame(['title' => 'Found'], $document->getMetadata()->getArrayCopy());
        $this->assertNull($document->getScore());

        $store->drop();
    }

    public function testFindReturnsNullForAnUnknownId()
    {
        $store = new Store(sys_get_temp_dir(), 3);
        $store->setup();

        $store->add(new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2, 0.3])));

        $this->assertNull($store->find(Uuid::v4()->toRfc4122()));

        $store->drop();
    }

    public function testFindReturnsNullForARemovedDocument()
    {
        $store = new Store(sys_get_temp_dir(), 3);
        $store->setup();

        $id = Uuid::v4()->toRfc4122();

        $store->add(new VectorDocument($id, new Vector([0.1, 0.2, 0.3])));
        $store->remove($id);

        $this->assertNull($store->find($id));

        $store->drop();
    }

    public function testSimilarQueryLeavesTheDocumentOut()
    {
        $store = new Store(sys_get_temp_dir(), 3);
        $store->setup();

        $id = Uuid::v4()->toRfc4122();
        $nearestId = Uuid::v4()->toRfc4122();

        $store->add([
            new VectorDocument($id, new Vector([0.1, 0.2, 0.3])),
            new VectorDocument(Uuid::v4(), new Vector([0.9, -0.5, 0.0])),
            new VectorDocument($nearestId, new Vector([0.1, 0.2, 0.35])),
        ]);

        $this->assertTrue($store->supports(SimilarQuery::class));

        $results = iterator_to_array($store->query(new SimilarQuery($id), ['limit' => 1]), false);

        $this->assertCount(1, $results);
        $this->assertSame($nearestId, $results[0]->getId());

        $store->drop();
    }

    public function testCountReturnsDocumentCount()
    {
        $store = new Store(sys_get_temp_dir(), 3);
        $store->setup();

        $this->assertCount(0, $store);

        $store->add([
            new VectorDocument(Uuid::v4(), new Vector([0.1, 0.2, 0.3])),
            new VectorDocument(Uuid::v4(), new Vector([0.4, 0.5, 0.6])),
        ]);

        $this->assertCount(2, $store);

        $store->drop();
    }

    #[DataProvider('provideUnsupportedIds')]
    public function testAddRejectsUnsupportedIdsBeforeWritingAnyDocument(string $id, string $message)
    {
        $store = new Store(sys_get_temp_dir(), 3);
        $store->setup();

        try {
            $store->add([
                new VectorDocument('doc-1', new Vector([1.0, 0.0, 0.0])),
                new VectorDocument($id, new Vector([0.0, 1.0, 0.0])),
            ]);
            $this->fail('An unsupported id must be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage());
        }

        $this->assertCount(0, $store);

        $store->drop();
    }

    #[DataProvider('provideUnsupportedIds')]
    public function testRemoveRejectsUnsupportedIdsBeforeRemovingAnyDocument(string $id, string $message)
    {
        $store = new Store(sys_get_temp_dir(), 3);
        $store->setup();
        $store->add(new VectorDocument('doc-1', new Vector([1.0, 0.0, 0.0])));

        try {
            $store->remove(['doc-1', $id]);
            $this->fail('An unsupported id must be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage());
        }

        $this->assertCount(1, $store);

        $store->drop();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideUnsupportedIds(): iterable
    {
        yield 'trailing NUL byte' => ["doc-1\0", 'The Vektor store does not support NUL bytes in ids, "doc-1\0" given.'];
        yield 'NUL byte in the middle' => ["doc\0-1", 'The Vektor store does not support NUL bytes in ids, "doc\0-1" given.'];
        yield 'more than 36 bytes' => [str_repeat('a', 37), \sprintf('The Vektor store supports ids of at most 36 bytes, "%s" has 37.', str_repeat('a', 37))];
        yield 'more than 36 bytes in fewer characters' => [str_repeat('é', 19), \sprintf('The Vektor store supports ids of at most 36 bytes, "%s" has 38.', str_repeat('é', 19))];
    }

    public function testAddRejectsMetadataThatCannotBeEncodedBeforeWritingAnyDocument()
    {
        $store = new Store(sys_get_temp_dir(), 3);
        $store->setup();

        try {
            $store->add([
                new VectorDocument('doc-1', new Vector([1.0, 0.0, 0.0])),
                new VectorDocument('doc-2', new Vector([0.0, 0.0, 1.0]), new Metadata(['title' => "\xB1\x31"])),
            ]);
            $this->fail('Metadata that cannot be encoded to JSON must be rejected.');
        } catch (RuntimeException $e) {
            $this->assertSame('Cannot encode the metadata of document "doc-2" to JSON: "Malformed UTF-8 characters, possibly incorrectly encoded".', $e->getMessage());
            $this->assertInstanceOf(\JsonException::class, $e->getPrevious());
        }

        $this->assertCount(0, $store);

        $store->drop();
    }

    public function testQueryReturnsEmptyMetadataForAVectorWithoutMetadata()
    {
        $store = new Store(sys_get_temp_dir(), 3);
        $store->setup();
        (new Indexer())->insert('doc-1', [1.0, 0.0, 0.0]);

        $documents = iterator_to_array($store->query(new VectorQuery(new Vector([1.0, 0.0, 0.0]))), false);

        $this->assertCount(1, $documents);
        $this->assertSame('doc-1', $documents[0]->getId());
        $this->assertSame([], $documents[0]->getMetadata()->getArrayCopy());

        $store->drop();
    }
}
