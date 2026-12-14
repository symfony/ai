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
use Mcp\Server\Capability\Completion\ProviderInterface;
use Mcp\Server\Capability\Registry;
use Mcp\Server\Capability\Registry\Loader\LoaderInterface;
use Mcp\Server\Capability\RegistryInterface;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Builds the elements of the decorated loader once and registers them from the cache afterwards.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 *
 * @internal
 *
 * @phpstan-type Handler \Closure|array{0: object|string, 1: string}|string
 * @phpstan-type CompletionProviders array<string, class-string<ProviderInterface>|ProviderInterface>
 * @phpstan-type Elements array{
 *     tools: list<array{Tool, Handler}>,
 *     resources: list<array{ResourceDefinition, Handler}>,
 *     resourceTemplates: list<array{ResourceTemplate, Handler, CompletionProviders}>,
 *     prompts: list<array{Prompt, Handler, CompletionProviders}>,
 * }
 */
final class CachedElementLoader implements LoaderInterface
{
    public function __construct(
        private readonly LoaderInterface $loader,
        private readonly CacheItemPoolInterface $cache,
        private readonly string $cacheKey,
    ) {
    }

    public function load(RegistryInterface $registry): void
    {
        $item = $this->cache->getItem($this->cacheKey);
        $elements = $item->get();

        if (!$item->isHit() || !$this->isComplete($elements)) {
            $elements = $this->build();

            if ($this->isCacheable($elements)) {
                $this->cache->save($item->set($elements));
            }
        }

        foreach ($elements['tools'] as [$tool, $handler]) {
            $registry->registerTool($tool, $handler);
        }

        foreach ($elements['resources'] as [$resource, $handler]) {
            $registry->registerResource($resource, $handler);
        }

        foreach ($elements['resourceTemplates'] as [$template, $handler, $completionProviders]) {
            $registry->registerResourceTemplate($template, $handler, $completionProviders);
        }

        foreach ($elements['prompts'] as [$prompt, $handler, $completionProviders]) {
            $registry->registerPrompt($prompt, $handler, $completionProviders);
        }
    }

    /**
     * @return Elements
     */
    private function build(): array
    {
        $registry = new Registry();
        $this->loader->load($registry);

        $elements = ['tools' => [], 'resources' => [], 'resourceTemplates' => [], 'prompts' => []];

        foreach ($registry->getTools() as $tool) {
            $elements['tools'][] = [$tool, $registry->getTool($tool->name)->handler];
        }

        foreach ($registry->getResources() as $resource) {
            $elements['resources'][] = [$resource, $registry->getResource($resource->uri, false)->handler];
        }

        foreach ($registry->getResourceTemplates() as $template) {
            $reference = $registry->getResourceTemplate($template->uriTemplate);
            $elements['resourceTemplates'][] = [$template, $reference->handler, $reference->completionProviders];
        }

        foreach ($registry->getPrompts() as $prompt) {
            $reference = $registry->getPrompt($prompt->name);
            $elements['prompts'][] = [$prompt, $reference->handler, $reference->completionProviders];
        }

        return $elements;
    }

    /**
     * @phpstan-assert-if-true Elements $elements
     */
    private function isComplete(mixed $elements): bool
    {
        return \is_array($elements) && isset($elements['tools'], $elements['resources'], $elements['resourceTemplates'], $elements['prompts']);
    }

    /**
     * @param Elements $elements
     */
    private function isCacheable(array $elements): bool
    {
        foreach ($elements as $kind) {
            foreach ($kind as $element) {
                if ($element[1] instanceof \Closure) {
                    return false;
                }
            }
        }

        return true;
    }
}
