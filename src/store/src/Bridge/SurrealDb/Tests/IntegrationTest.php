<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Bridge\SurrealDb\Tests;

use PHPUnit\Framework\Attributes\Group;
use Symfony\AI\Store\Bridge\SurrealDb\StoreFactory;
use Symfony\AI\Store\StoreInterface;
use Symfony\AI\Store\Test\AbstractStoreIntegrationTestCase;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[Group('integration')]
final class IntegrationTest extends AbstractStoreIntegrationTestCase
{
    protected static function createStore(): StoreInterface
    {
        return StoreFactory::create('test', 'test', 'symfony', 'symfony', 'http://127.0.0.1:8000', null, 'test_vectors', '_vectors', 'cosine', 3);
    }

    protected static function getSetupOptions(): array
    {
        return ['forceDatabaseCreation' => true];
    }

    protected function waitForIndexing(): void
    {
        // HNSW writes are compacted in the background, a DELETE racing that compaction conflicts
        sleep(2);
    }
}
