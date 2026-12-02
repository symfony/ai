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

return (new ArrayNodeDefinition('gradium'))
    ->children()
        ->stringNode('api_key')->end()
        ->stringNode('endpoint')
            ->defaultValue('https://api.gradium.ai/api/')
            ->info('Gradium REST API endpoint, e.g. "https://eu.api.gradium.ai/api/" to pin the processing to the EU')
        ->end()
        ->stringNode('http_client')
            ->defaultValue('http_client')
            ->info('Service ID of the HTTP client to use')
        ->end()
        ->append($modelCatalog('static'))
    ->end();
