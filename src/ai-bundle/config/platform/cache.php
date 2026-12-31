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

return (new ArrayNodeDefinition('cache'))
    ->useAttributeAsKey('name')
    ->arrayPrototype()
        ->children()
            ->stringNode('platform')->isRequired()->end()
            ->stringNode('service')
                ->info('The id of a tag-aware cache pool, e.g. one with the "tags" option enabled under the "framework.cache.pools" configuration key')
                ->defaultValue('cache.app.taggable')
            ->end()
            ->stringNode('cache_key')
                ->info('Key used to store the results of every call, by default the name of the platform; the "prompt_cache_key" option of a call overrides it, an empty one disables the cache for that call')
            ->end()
            ->integerNode('ttl')
                ->info('Lifetime of the results in seconds, by default the one of the cache pool')
            ->end()
        ->end()
    ->end();
