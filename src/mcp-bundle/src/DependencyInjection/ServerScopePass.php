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

use Symfony\AI\McpBundle\Exception\LogicException;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PriorityTaggedServiceTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Gives each server builder only the loaders and handlers whose tags name that server, or name no server.
 *
 * @author Grégoire Pineau <lyrixx@lyrixx.info>
 *
 * @internal
 */
final class ServerScopePass implements CompilerPassInterface
{
    use PriorityTaggedServiceTrait;

    private const TAGS = ['mcp.loader', 'mcp.request_handler', 'mcp.notification_handler'];

    public function process(ContainerBuilder $container): void
    {
        $builders = [];
        foreach ($container->findTaggedServiceIds('mcp.server.builder') as $builderId => $tags) {
            $builders[$tags[0]['server']] = $container->getDefinition($builderId);
        }

        if ([] === $builders) {
            return;
        }

        $scopes = [];
        foreach (self::TAGS as $tag) {
            $scopes[$tag] = $this->serversByService($container, $tag, $builders);
        }

        foreach ($builders as $server => $builder) {
            $calls = $builder->getMethodCalls();
            foreach ($calls as $i => [, $arguments]) {
                $iterator = $arguments[0] ?? null;
                if (!$iterator instanceof TaggedIteratorArgument || [] === ($scopes[$iterator->getTag()] ?? [])) {
                    continue;
                }

                $scope = $scopes[$iterator->getTag()];
                $references = array_filter(
                    $this->findAndSortTaggedServices($iterator, $container),
                    static fn (Reference $reference): bool => !isset($scope[(string) $reference]) || \in_array($server, $scope[(string) $reference], true),
                );

                $calls[$i][1][0] = new IteratorArgument(array_values($references));
            }

            $builder->setMethodCalls($calls);
        }
    }

    /**
     * The servers named by the tags of each service, for the services that name at least one.
     *
     * @param array<string, Definition> $builders
     *
     * @return array<string, list<string>>
     */
    private function serversByService(ContainerBuilder $container, string $tag, array $builders): array
    {
        $servers = [];
        foreach ($container->findTaggedServiceIds($tag) as $serviceId => $tags) {
            foreach ($tags as $attributes) {
                // Autoconfiguring the interface adds a tag without "server" next to the one naming it.
                if (!isset($attributes['server'])) {
                    continue;
                }

                $server = $attributes['server'];
                if (!\is_string($server) || !isset($builders[$server])) {
                    throw new LogicException(\sprintf('The service "%s" is tagged "%s" for the MCP server "%s", which is not configured. Configured servers: "%s".', $serviceId, $tag, \is_string($server) ? $server : get_debug_type($server), implode('", "', array_keys($builders))));
                }

                $servers[$serviceId][] = $server;
            }
        }

        return $servers;
    }
}
