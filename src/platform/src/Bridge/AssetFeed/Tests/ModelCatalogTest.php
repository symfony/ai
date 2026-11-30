<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\AssetFeed\Tests;

use Symfony\AI\Platform\Bridge\AssetFeed\AssetFeed;
use Symfony\AI\Platform\Bridge\AssetFeed\ModelCatalog;
use Symfony\AI\Platform\Bridge\AssetFeed\Reranker;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\Test\ModelCatalogTestCase;

/**
 * @author Nikolai Vysotskyi <36617970+nikolai-vysotskyi@users.noreply.github.com>
 */
final class ModelCatalogTest extends ModelCatalogTestCase
{
    public static function modelsProvider(): iterable
    {
        yield 'assetfeed/assetfeed-embed-v1' => ['assetfeed/assetfeed-embed-v1', AssetFeed::class, [Capability::INPUT_TEXT, Capability::INPUT_MULTIPLE, Capability::EMBEDDINGS]];
        yield 'assetfeed/assetfeed-rerank-v1' => ['assetfeed/assetfeed-rerank-v1', Reranker::class, [Capability::INPUT_MULTIPLE, Capability::RERANKING]];
    }

    protected function createModelCatalog(): ModelCatalogInterface
    {
        return new ModelCatalog();
    }
}
