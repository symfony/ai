<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\AiBundle\DependencyInjection;

use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Tells the profiler the platforms, tools and stores each agent uses, the tools of each toolbox and the tools of none.
 *
 * Runs once autowiring and decoration are resolved, so the arguments of autowired tools are known.
 *
 * @author Stiven Llupa <stiven.llupa@gmail.com>
 *
 * @internal
 *
 * @phpstan-type Found array{platforms: array<string, true>, tools: array<string, string|null>, registered: array<string, true>, tagged: array<string, list<string>>, agents: array<string, true>, stores: array<string, true>}
 */
final class ProfilerDependenciesPass implements CompilerPassInterface
{
    private const TRACEABLE_TAGS = [
        'ai.traceable_agent' => 'agent',
        'ai.traceable_platform' => 'platform',
        'ai.traceable_toolbox' => 'toolbox',
        'ai.traceable_store' => 'store',
        'ai.traceable_message_store' => 'store',
    ];

    /**
     * @var array<string, array{name: string, type: string}>
     */
    private array $components = [];

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('ai.data_collector')) {
            return;
        }

        // The traceable decorators carry the id of the component they decorate, which the profiler shows
        $this->components = [];
        foreach (self::TRACEABLE_TAGS as $tag => $type) {
            foreach ($container->findTaggedServiceIds($tag) as $tags) {
                foreach ($tags as $attributes) {
                    if (isset($attributes['name'])) {
                        $this->components[$this->resolve($container, $attributes['name'])] = ['name' => $attributes['name'], 'type' => $type];
                    }
                }
            }
        }

        $agents = [];
        $toolboxes = [];
        $assigned = [];
        foreach ($this->components as $id => $component) {
            if ('agent' === $component['type']) {
                $found = $this->describe($container, $id, false);
                $agents[$component['name']] = [
                    'platforms' => array_keys($found['platforms']),
                    'tools' => $this->tools($found),
                    'stores' => array_keys($found['stores']),
                ];
            } elseif ('toolbox' === $component['type']) {
                $found = $this->describe($container, $id, true);
                $toolboxes[$component['name']] = $this->tools($found);
                $assigned += $found['tagged'] + $found['registered'];
            }
        }

        foreach ($container->findTaggedServiceIds('ai.agent_platform') as $id => $tags) {
            $agents[$tags[0]['agent']]['selected_platform'] = new Reference($id);
        }

        // Tools no toolbox picks up, e.g. when every agent lists its tools explicitly
        $unassigned = [];
        foreach ($container->findTaggedServiceIds('ai.tool') as $id => $tags) {
            if (isset($assigned[$id])) {
                continue;
            }

            foreach ($tags as $attributes) {
                if (isset($attributes['name']) && \is_string($attributes['name'])) {
                    $unassigned[] = $attributes['name'];
                }
            }
        }

        $dependencies = ['agents' => $agents, 'toolboxes' => $toolboxes, 'unassigned_tools' => $unassigned];

        // Named arguments are already resolved at this stage
        $container->getDefinition('ai.data_collector')->setArgument(6, $dependencies);
    }

    /**
     * @return Found
     */
    private function describe(ContainerBuilder $container, string $id, bool $toolbox): array
    {
        $found = ['platforms' => [], 'tools' => [], 'registered' => [], 'tagged' => [], 'agents' => [], 'stores' => []];
        $visited = [$id => true];
        $this->collectDefinition($container, $container->getDefinition($id), true, $toolbox, $found, $visited);

        return $found;
    }

    /**
     * The name a tool is registered with wins over the one of its attribute or of the agent it wraps.
     *
     * @param Found $found
     *
     * @return array<string, string|null> the agent each tool runs, if any, keyed by tool name
     */
    private function tools(array $found): array
    {
        $tools = $found['tools'];
        foreach (array_diff_key($found['tagged'], $found['registered']) as $names) {
            foreach ($names as $name) {
                $tools[$name] ??= null;
            }
        }
        foreach (array_keys($found['agents']) as $agent) {
            if (!\in_array($agent, $tools, true)) {
                $tools[$agent] = $agent;
            }
        }

        return $tools;
    }

    /**
     * @param bool                $owned   whether the value belongs to the described component, so the services it references are part of it
     * @param bool                $toolbox whether the value belongs to a toolbox
     * @param Found               $found
     * @param array<string, true> $visited
     */
    private function collect(ContainerBuilder $container, mixed $value, bool $owned, bool $toolbox, array &$found, array &$visited): void
    {
        if (\is_array($value)) {
            foreach ($value as $item) {
                $this->collect($container, $item, $owned, $toolbox, $found, $visited);
            }

            return;
        }

        if ($value instanceof TaggedIteratorArgument) {
            foreach (array_keys($container->findTaggedServiceIds($value->getTag())) as $id) {
                $this->collect($container, new Reference($id), $owned, $toolbox, $found, $visited);
            }

            return;
        }

        if ($value instanceof ArgumentInterface) {
            $this->collect($container, $value->getValues(), $owned, $toolbox, $found, $visited);

            return;
        }

        if ($value instanceof Definition) {
            $this->collectDefinition($container, $value, $owned, $toolbox, $found, $visited);

            return;
        }

        if (!$value instanceof Reference || \in_array((string) $value, ['event_dispatcher', 'logger', 'service_container'], true)) {
            return;
        }

        $id = $this->resolve($container, (string) $value);
        if (isset($visited[$id]) || !$container->hasDefinition($id) || str_starts_with($id, 'debug.')) {
            return;
        }
        $visited[$id] = true;

        if (isset($this->components[$id])) {
            ['name' => $name, 'type' => $type] = $this->components[$id];
            if ('platform' === $type && !$toolbox) {
                $found['platforms'][$name] = true;
            } elseif ('store' === $type) {
                $found['stores'][$name] = true;
            } elseif ('agent' === $type && $toolbox) {
                $found['agents'][$name] = true;
            } elseif ('toolbox' === $type) {
                $this->collectDefinition($container, $container->getDefinition($id), true, true, $found, $visited);
            }

            return;
        }

        // Other services are only followed one level deep, e.g. into a tool, as shared ones would lead to every component
        $isAiService = str_starts_with($id, 'ai.');
        if (!$isAiService && !$owned) {
            return;
        }

        $definition = $container->getDefinition($id);
        if ($toolbox) {
            foreach ($definition->getTag('ai.tool') as $attributes) {
                if (isset($attributes['name']) && \is_string($attributes['name'])) {
                    $found['tagged'][$id][] = $attributes['name'];
                }
            }
        }

        $this->collectDefinition($container, $definition, $isAiService, $toolbox, $found, $visited);
    }

    /**
     * @param Found               $found
     * @param array<string, true> $visited
     */
    private function collectDefinition(ContainerBuilder $container, Definition $definition, bool $owned, bool $toolbox, array &$found, array &$visited): void
    {
        if ($toolbox) {
            // Tools registered with their name, e.g. an agent configured as tool of another agent
            foreach ($definition->getMethodCalls() as [$method, $arguments]) {
                if ('addTool' === $method && isset($arguments[0], $arguments[1]) && \is_string($arguments[1])) {
                    $found['tools'][$arguments[1]] = $this->findAgent($container, $arguments[0]);
                    if ($arguments[0] instanceof Reference) {
                        $found['registered'][$this->resolve($container, (string) $arguments[0])] = true;
                    }
                }
            }
        }

        $values = array_values($definition->getArguments());
        foreach ($definition->getMethodCalls() as [, $arguments]) {
            $values[] = $arguments;
        }
        $values[] = $definition->getProperties();

        $this->collect($container, $values, $owned, $toolbox, $found, $visited);
    }

    /**
     * @return string|null the agent run by the tool, if any
     */
    private function findAgent(ContainerBuilder $container, mixed $tool): ?string
    {
        if (!$tool instanceof Reference) {
            return null;
        }

        $id = $this->resolve($container, (string) $tool);
        $candidates = [$id];
        if ($container->hasDefinition($id)) {
            // A subagent tool wraps the agent it runs
            foreach ($container->getDefinition($id)->getArguments() as $argument) {
                if ($argument instanceof Reference) {
                    $candidates[] = $this->resolve($container, (string) $argument);
                }
            }
        }

        foreach ($candidates as $candidate) {
            if ('agent' === ($this->components[$candidate]['type'] ?? null)) {
                return $this->components[$candidate]['name'];
            }
        }

        return null;
    }

    private function resolve(ContainerBuilder $container, string $id): string
    {
        while ($container->hasAlias($id)) {
            $id = (string) $container->getAlias($id);
        }

        return $id;
    }
}
