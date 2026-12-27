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

return (new ArrayNodeDefinition('failover'))
    ->useAttributeAsKey('name')
    ->arrayPrototype()
        ->children()
            ->arrayNode('platforms')
                ->info('Service IDs of the platforms to fail over between, in the order to try them')
                ->example(['ai.platform.openai', 'ai.platform.anthropic'])
                ->isRequired()
                ->requiresAtLeastOneElement()
                ->stringPrototype()->cannotBeEmpty()->end()
            ->end()
            ->arrayNode('models')
                ->info('The models to try in order when the requested one fails, by the name of the requested model')
                ->example(['gpt-6-astra' => ['claude-fable-5-1']])
                ->normalizeKeys(false)
                ->useAttributeAsKey('name')
                ->arrayPrototype()
                    ->beforeNormalization()->castToArray()->end()
                    ->stringPrototype()->cannotBeEmpty()->end()
                ->end()
            ->end()
            ->stringNode('rate_limiter')
                ->info('Service ID of the rate limiter for the failures of a platform, one that reached the limit is only asked when no other is left')
                ->defaultNull()
            ->end()
        ->end()
    ->end();
