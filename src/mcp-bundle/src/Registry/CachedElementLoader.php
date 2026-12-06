<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\McpBundle\Registry;

use Mcp\Schema\Prompt;
use Mcp\Schema\ResourceDefinition;
use Mcp\Schema\ResourceTemplate;
use Mcp\Schema\Tool;
use Mcp\Server\Capability\Registry;
use Mcp\Server\Capability\Registry\ElementReference;
use Mcp\Server\Capability\Registry\Loader\LoaderInterface;
use Mcp\Server\Capability\RegistryInterface;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Builds the registered elements once and stores them in the system cache for later requests.
 *
 * The builder receives the element definitions from the compiled container, but the SDK's
 * ReflectedElementLoader still reflects every handler and builds its Tool/Prompt/Resource objects
 * on each request. This decorator runs that loader once on a cache miss and replays the finished
 * objects and handler references on later loads.
 *
 * @phpstan-import-type Handler from ElementReference
 *
 * @phpstan-type ToolEntry array{definition: Tool, handler: Handler}
 * @phpstan-type ResourceEntry array{definition: ResourceDefinition, handler: Handler}
 * @phpstan-type ResourceTemplateEntry array{definition: ResourceTemplate, handler: Handler, completionProviders: array<string, class-string|object>}
 * @phpstan-type PromptEntry array{definition: Prompt, handler: Handler, completionProviders: array<string, class-string|object>}
 * @phpstan-type Snapshot array{
 *     tools: list<ToolEntry>,
 *     resources: list<ResourceEntry>,
 *     resourceTemplates: list<ResourceTemplateEntry>,
 *     prompts: list<PromptEntry>,
 * }
 *
 * @internal
 */
final class CachedElementLoader implements LoaderInterface
{
    public function __construct(
        private readonly ?CacheItemPoolInterface $cache,
        private readonly string $key,
        private readonly LoaderInterface $loader,
    ) {
    }

    public function load(RegistryInterface $registry): void
    {
        if (null === $this->cache) {
            $this->loader->load($registry);

            return;
        }

        $item = $this->cache->getItem($this->key);
        $snapshot = $item->isHit() ? $item->get() : null;

        if ($this->isSnapshot($snapshot)) {
            $this->register($registry, $snapshot);

            return;
        }

        $built = new Registry();
        $this->loader->load($built);

        $snapshot = $this->snapshot($built);
        $this->cache->save($item->set($snapshot));

        $this->register($registry, $snapshot);
    }

    /**
     * @phpstan-assert-if-true Snapshot $snapshot
     */
    private function isSnapshot(mixed $snapshot): bool
    {
        if (!\is_array($snapshot)) {
            return false;
        }

        foreach (['tools', 'resources', 'resourceTemplates', 'prompts'] as $key) {
            if (!isset($snapshot[$key]) || !\is_array($snapshot[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param Snapshot $snapshot
     */
    private function register(RegistryInterface $registry, array $snapshot): void
    {
        foreach ($snapshot['tools'] as $entry) {
            $registry->registerTool($entry['definition'], $entry['handler']);
        }

        foreach ($snapshot['resources'] as $entry) {
            $registry->registerResource($entry['definition'], $entry['handler']);
        }

        foreach ($snapshot['resourceTemplates'] as $entry) {
            $registry->registerResourceTemplate($entry['definition'], $entry['handler'], $entry['completionProviders']);
        }

        foreach ($snapshot['prompts'] as $entry) {
            $registry->registerPrompt($entry['definition'], $entry['handler'], $entry['completionProviders']);
        }
    }

    /**
     * @return Snapshot
     */
    private function snapshot(RegistryInterface $registry): array
    {
        $tools = [];
        foreach ($registry->getTools()->references as $definition) {
            $tools[] = [
                'definition' => $definition,
                'handler' => $registry->getTool($definition->name)->handler,
            ];
        }

        $resources = [];
        foreach ($registry->getResources()->references as $definition) {
            $resources[] = [
                'definition' => $definition,
                'handler' => $registry->getResource($definition->uri, false)->handler,
            ];
        }

        $resourceTemplates = [];
        foreach ($registry->getResourceTemplates()->references as $definition) {
            $reference = $registry->getResourceTemplate($definition->uriTemplate);
            $resourceTemplates[] = [
                'definition' => $definition,
                'handler' => $reference->handler,
                'completionProviders' => $reference->completionProviders,
            ];
        }

        $prompts = [];
        foreach ($registry->getPrompts()->references as $definition) {
            $reference = $registry->getPrompt($definition->name);
            $prompts[] = [
                'definition' => $definition,
                'handler' => $reference->handler,
                'completionProviders' => $reference->completionProviders,
            ];
        }

        return [
            'tools' => $tools,
            'resources' => $resources,
            'resourceTemplates' => $resourceTemplates,
            'prompts' => $prompts,
        ];
    }
}
