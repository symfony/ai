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

use Mcp\Server\Capability\Registry\Loader\ReflectedElementLoader;
use Symfony\AI\McpBundle\Exception\LogicException;
use Symfony\AI\McpBundle\Registry\CachedElementLoader;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Moves the element definitions from the server builders into a cache-aware loader.
 *
 * {@see McpPass} and {@see McpAppPass} register elements with addTool()/addPrompt()/addResource()/
 * addResourceTemplate() calls, which the SDK resolves through reflection on each request. The
 * loader keeps that work out of the request path by building the catalog once and caching it under
 * a hash of the definitions, so a changed element never reads a stale entry.
 *
 * @internal
 */
final class McpCachePass implements CompilerPassInterface
{
    private const CALLS = [
        'addTool' => 'tools',
        'addResource' => 'resources',
        'addResourceTemplate' => 'resourceTemplates',
        'addPrompt' => 'prompts',
    ];

    public function process(ContainerBuilder $container): void
    {
        /** @var array<string, array<string, list<string>>> $servers */
        $servers = $container->hasParameter('mcp.servers.elements') ? $container->getParameter('mcp.servers.elements') : [];

        foreach (array_keys($servers) as $server) {
            $builderId = 'mcp.server.'.$server.'.builder';
            if (!$container->hasDefinition($builderId)) {
                continue;
            }

            $builder = $container->getDefinition($builderId);
            $elements = [
                'tools' => [],
                'resources' => [],
                'resourceTemplates' => [],
                'prompts' => [],
            ];
            $methodCalls = [];

            foreach ($builder->getMethodCalls() as $methodCall) {
                [$method, $arguments] = $methodCall;

                if (!isset(self::CALLS[$method])) {
                    $methodCalls[] = $methodCall;
                    continue;
                }

                $elements[self::CALLS[$method]][] = $this->element($method, $arguments);
            }

            if ([] === $elements['tools'] && [] === $elements['resources'] && [] === $elements['resourceTemplates'] && [] === $elements['prompts']) {
                continue;
            }

            $builder->setMethodCalls($methodCalls);

            $loaderId = 'mcp.server.'.$server.'.element_loader';
            $key = 'mcp.catalog.'.$server.'.'.hash('xxh128', serialize($elements));

            $container->setDefinition($loaderId, new Definition(CachedElementLoader::class, [
                new Reference('cache.system', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                $key,
                new Definition(ReflectedElementLoader::class, [
                    $elements['tools'],
                    $elements['resources'],
                    $elements['resourceTemplates'],
                    $elements['prompts'],
                    new Reference('logger'),
                ]),
            ]));

            $builder->addMethodCall('addLoader', [new Reference($loaderId)]);
        }
    }

    /**
     * @param list<mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function element(string $method, array $arguments): array
    {
        return match ($method) {
            'addTool' => [
                'handler' => $arguments[0],
                'name' => $arguments[1],
                'title' => $arguments[2],
                'description' => $arguments[3],
                'annotations' => $arguments[4],
                'inputSchema' => $arguments[5],
                'icons' => $arguments[6],
                'meta' => $arguments[7],
                'outputSchema' => $arguments[8],
            ],
            'addResource' => [
                'handler' => $arguments[0],
                'uri' => $arguments[1],
                'name' => $arguments[2],
                'title' => $arguments[3],
                'description' => $arguments[4],
                'mimeType' => $arguments[5],
                'size' => $arguments[6],
                'annotations' => $arguments[7],
                'icons' => $arguments[8],
                'meta' => $arguments[9],
            ],
            'addResourceTemplate' => [
                'handler' => $arguments[0],
                'uriTemplate' => $arguments[1],
                'name' => $arguments[2],
                'title' => $arguments[3],
                'description' => $arguments[4],
                'mimeType' => $arguments[5],
                'annotations' => $arguments[6],
                'meta' => $arguments[7],
            ],
            'addPrompt' => [
                'handler' => $arguments[0],
                'name' => $arguments[1],
                'title' => $arguments[2],
                'description' => $arguments[3],
                'icons' => $arguments[4],
                'meta' => $arguments[5],
            ],
            default => throw new LogicException(\sprintf('Unsupported MCP element registration method "%s".', $method)),
        };
    }
}
