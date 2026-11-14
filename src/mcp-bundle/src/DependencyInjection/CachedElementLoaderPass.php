<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\McpBundle\DependencyInjection;

use Mcp\Server\Builder;
use Mcp\Server\Capability\Registry\Loader\ReflectedElementLoader;
use Symfony\AI\McpBundle\Exception\LogicException;
use Symfony\AI\McpBundle\Registry\CachedElementLoader;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Moves the elements registered on each server builder into a loader that caches the built elements.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 *
 * @internal
 */
final class CachedElementLoaderPass implements CompilerPassInterface
{
    private const CACHE_POOL = 'cache.system';

    private const ELEMENT_CALLS = [
        'addTool' => 0,
        'addResource' => 1,
        'addResourceTemplate' => 2,
        'addPrompt' => 3,
    ];

    public function process(ContainerBuilder $container): void
    {
        // The cache is only as fresh as the container, which debug mode does not rebuild for every handler change.
        if (!$container->hasParameter('kernel.debug') || $container->getParameter('kernel.debug')) {
            return;
        }

        if (!$container->has(self::CACHE_POOL)) {
            return;
        }

        foreach ($container->findTaggedServiceIds('mcp.server.builder') as $builderId => $tags) {
            $server = $tags[0]['server'];
            $builder = $container->getDefinition($builderId);

            $elements = [[], [], [], []];
            $calls = [];
            foreach ($builder->getMethodCalls() as $call) {
                if (!isset(self::ELEMENT_CALLS[$call[0]])) {
                    $calls[] = $call;

                    continue;
                }

                $elements[self::ELEMENT_CALLS[$call[0]]][] = $this->namedArguments($call[0], $call[1]);
            }

            if ([[], [], [], []] === $elements) {
                continue;
            }

            $builder->setMethodCalls($calls);

            $loaderId = \sprintf('mcp.server.%s.element_loader', $server);
            $container->register($loaderId.'.inner', ReflectedElementLoader::class)
                ->setArguments([...$elements, new Reference('logger')])
                ->addTag('monolog.logger', ['channel' => 'mcp']);

            $container->register($loaderId, CachedElementLoader::class)
                ->setArguments([
                    new Reference($loaderId.'.inner'),
                    new Reference(self::CACHE_POOL),
                    'mcp_elements_'.hash('xxh128', serialize([$server, $elements])),
                ]);

            $builder->addMethodCall('addLoader', [new Reference($loaderId)]);
        }
    }

    /**
     * @param array<array-key, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function namedArguments(string $method, array $arguments): array
    {
        $named = [];
        foreach ((new \ReflectionMethod(Builder::class, $method))->getParameters() as $parameter) {
            $name = $parameter->getName();

            if (\array_key_exists('$'.$name, $arguments)) {
                $named[$name] = $arguments['$'.$name]; // @phpstan-ignore symfonyAi.forbidNamedServiceArguments (reads the arguments the application configured)
            } elseif (\array_key_exists($parameter->getPosition(), $arguments)) {
                $named[$name] = $arguments[$parameter->getPosition()];
            } elseif ($parameter->isDefaultValueAvailable()) {
                $named[$name] = $parameter->getDefaultValue();
            } else {
                throw new LogicException(\sprintf('The "%s()" call on an MCP server builder misses the "%s" argument.', $method, $name));
            }
        }

        return $named;
    }
}
