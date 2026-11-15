<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\AiBundle\Platform;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\DeferredResult;

/**
 * Adds the configured options of a model to the invocations of that model.
 *
 * @internal
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class ModelOptionsPlatform implements PlatformInterface
{
    /**
     * @param non-empty-string     $model
     * @param array<string, mixed> $options
     */
    public function __construct(
        private readonly PlatformInterface $platform,
        private readonly string $model,
        private readonly array $options,
    ) {
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        if ($this->model === $model) {
            $options = PlatformOptions::merge(PlatformOptions::nest($this->options), $options);
        }

        return $this->platform->invoke($model, $input, $options);
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->platform->getModelCatalog();
    }
}
