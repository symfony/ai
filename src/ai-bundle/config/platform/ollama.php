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

return (new ArrayNodeDefinition('ollama'))
    ->useAttributeAsKey('name')
    ->arrayPrototype()
        ->children()
            ->stringNode('endpoint')
                ->info('Endpoint for Ollama (e.g. "http://127.0.0.1:11434" for local, or a cloud endpoint). If null, the http_client is used as-is and must already be configured with a base URI.')
            ->end()
            ->stringNode('api_key')
                ->info('API key for Ollama Cloud authentication (optional for local usage)')
            ->end()
            ->stringNode('http_client')
                ->defaultValue('http_client')
                ->info('Service ID of the HTTP client to use. When "endpoint" is null, this client must be pre-configured (e.g. with a base_uri).')
            ->end()
            ->integerNode('num_ctx')
                ->min(1)
                ->info('Context window, in tokens, chat models are loaded with when a call sets no "num_ctx" option. If null, Ollama decides, which can be the full context window of the model.')
            ->end()
            ->append($modelCatalog('api'))
        ->end()
    ->end();
