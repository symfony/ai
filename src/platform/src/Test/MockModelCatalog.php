<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Test;

use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\ModelCatalog\AbstractModelCatalog;

/**
 * Optional catalog for the mock provider. Register models explicitly to gate which model names
 * route to the mock provider; otherwise pass a FallbackModelCatalog so any name resolves.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class MockModelCatalog extends AbstractModelCatalog
{
    /**
     * @param array<string, array{class: class-string, capabilities: list<Capability>, label?: non-empty-string}> $models
     */
    public function __construct(
        protected array $models = [],
    ) {
    }
}
