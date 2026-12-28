<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Definition\Configurator;

use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;

$modelCatalog = require __DIR__.'/model_catalog.php';

return (new ArrayNodeDefinition('mock'))
    ->useAttributeAsKey('name')
    ->arrayPrototype()
        ->children()
            ->stringNode('responses')
                ->info('Service ID of the closure returning the scripted responses')
                ->isRequired()
                ->cannotBeEmpty()
            ->end()
            ->append($modelCatalog('static'))
        ->end()
    ->end();
