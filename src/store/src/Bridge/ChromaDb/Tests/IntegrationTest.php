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

use Codewithkyrian\ChromaDB\ChromaDB;
use PHPUnit\Framework\Attributes\Group;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Bridge\ChromaDb\StoreFactory;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\AI\Store\StoreInterface;
use Symfony\AI\Store\Test\AbstractStoreIntegrationTestCase;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[Group('integration')]
final class IntegrationTest extends AbstractStoreIntegrationTestCase
{
    public function testAddingADocumentAgainReplacesItsMetadata()
    {
        // its own collection, the shared one is created by testSetupStore()
        $store = StoreFactory::create(
            ChromaDB::factory()->withHost('http://127.0.0.1')->withPort(8000)->connect(),
            'test_collection_replaced_metadata',
        );
        $vector = new Vector([0.1, 0.2, 0.3]);

        $store->add(new VectorDocument('replaced', $vector, new Metadata(['title' => 'old', 'tenant' => 'x'])));
        $store->add(new VectorDocument('replaced', $vector, new Metadata(['title' => 'new'])));

        $this->assertSame(['title' => 'new', '_text' => ''], $store->find('replaced')?->getMetadata()->getArrayCopy());
        $this->assertSame([], iterator_to_array($store->query(new VectorQuery($vector), ['where' => ['tenant' => 'x']])));

        $store->drop();
    }

    /**
     * @return array<string, mixed>
     */
    protected static function getClearOptions(): array
    {
        // forces clear() to paginate through the volume test's documents in several rounds
        return ['batch_size' => 100];
    }

    protected static function createStore(): StoreInterface
    {
        $client = ChromaDB::factory()
            ->withHost('http://127.0.0.1')
            ->withPort(8000)
            ->connect();

        return StoreFactory::create($client, 'test_collection');
    }
}
