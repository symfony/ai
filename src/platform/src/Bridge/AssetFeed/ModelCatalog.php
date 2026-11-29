<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\AssetFeed;

use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\ModelCatalog\AbstractModelCatalog;

/**
 * @author Nikolai Vysotskyi <36617970+nikolai-vysotskyi@users.noreply.github.com>
 */
final class ModelCatalog extends AbstractModelCatalog
{
    /**
     * @param array<string, array{class: class-string, capabilities: list<string>}> $additionalModels
     */
    public function __construct(array $additionalModels = [])
    {
        $defaultModels = [
            'assetfeed/assetfeed-embed-v1' => [
                'class' => AssetFeed::class,
                'capabilities' => [Capability::INPUT_TEXT, Capability::INPUT_MULTIPLE, Capability::EMBEDDINGS],
            ],
            'assetfeed/assetfeed-rerank-v1' => [
                'class' => Reranker::class,
                'capabilities' => [Capability::INPUT_MULTIPLE, Capability::RERANKING],
            ],
        ];

        $this->models = array_merge($defaultModels, $additionalModels);
    }
}
