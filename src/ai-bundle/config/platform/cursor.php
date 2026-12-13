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

return (new ArrayNodeDefinition('cursor'))
    ->children()
        ->stringNode('api_key')
            ->defaultNull()
            ->info('Uses the Cloud Agents API, unless "binary" or "workspace" is set. Without a key, the local CLI is used.')
        ->end()
        ->stringNode('binary')
            ->defaultNull()
            ->info('Path of the cursor-agent executable')
        ->end()
        ->stringNode('workspace')
            ->defaultNull()
            ->info('Directory the CLI may work in. Without it, every tool of the CLI is denied.')
        ->end()
        ->floatNode('timeout')->defaultValue(300)->end()
        ->arrayNode('environment')
            ->info('Environment variables of the CLI')
            ->useAttributeAsKey('name')
            ->normalizeKeys(false)
            ->scalarPrototype()->end()
        ->end()
        ->stringNode('http_client')
            ->defaultValue('http_client')
            ->info('Service ID of the HTTP client to use')
        ->end()
        ->append($modelCatalog('static'))
    ->end();
