<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\Qdrant\Tests;

use PHPUnit\Framework\Attributes\Group;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Bridge\Qdrant\StoreFactory;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\StoreInterface;
use Symfony\AI\Store\Test\AbstractStoreIntegrationTestCase;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[Group('integration')]
final class IntegrationTest extends AbstractStoreIntegrationTestCase
{
    public function testAddDocumentWithoutMetadata()
    {
        // own collection, so the document stays out of the store shared by the inherited tests
        $store = StoreFactory::create('test_collection_without_metadata', 'http://127.0.0.1:6333', 'changeMe', null, 3);
        $store->setup();

        try {
            $store->add(new VectorDocument('f15f7662-5a00-42d9-852f-8f2070183967', new Vector([0.1, 0.2, 0.3])));

            $document = $store->find('f15f7662-5a00-42d9-852f-8f2070183967');

            $this->assertNotNull($document);
            $this->assertSame([], $document->getMetadata()->getArrayCopy());
        } finally {
            $store->drop();
        }
    }

    protected static function createStore(): StoreInterface
    {
        return StoreFactory::create(
            'test_collection',
            'http://127.0.0.1:6333',
            'changeMe',
            null,
            3,
        );
    }
}
