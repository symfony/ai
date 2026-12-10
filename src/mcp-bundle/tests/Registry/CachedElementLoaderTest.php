<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\McpBundle\Tests\Registry;

use Mcp\Server\Capability\Attribute\CompletionProvider;
use Mcp\Server\Capability\Completion\ListCompletionProvider;
use Mcp\Server\Capability\Registry;
use Mcp\Server\Capability\Registry\Loader\LoaderInterface;
use Mcp\Server\Capability\Registry\Loader\ReflectedElementLoader;
use Mcp\Server\Capability\RegistryInterface;
use PHPUnit\Framework\TestCase;
use Symfony\AI\McpBundle\Exception\LogicException;
use Symfony\AI\McpBundle\Registry\CachedElementLoader;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class CachedElementLoaderTest extends TestCase
{
    public function testElementsAreBuiltOnceAndRegisteredFromTheCacheAfterwards()
    {
        $cache = new ArrayAdapter();

        $built = new Registry();
        (new CachedElementLoader($this->reflectedLoader(), $cache, 'elements'))->load($built);

        $this->assertTrue($cache->hasItem('elements'));

        $cached = new Registry();
        (new CachedElementLoader($this->failingLoader(), $cache, 'elements'))->load($cached);

        $this->assertEquals($built->getTools(), $cached->getTools());
        $this->assertEquals($built->getResources(), $cached->getResources());
        $this->assertEquals($built->getResourceTemplates(), $cached->getResourceTemplates());
        $this->assertEquals($built->getPrompts(), $cached->getPrompts());

        $tool = $cached->getTool('search');
        $this->assertSame([CachedElements::class, 'search'], $tool->handler);
        $this->assertSame('Searches the catalog.', $tool->tool->description);
        $this->assertSame(['query'], $tool->tool->inputSchema['required']);

        $this->assertSame([CachedElements::class, 'readme'], $cached->getResource('file:///readme', false)->handler);

        $template = $cached->getResourceTemplate('file:///docs/{name}');
        $this->assertSame([CachedElements::class, 'docs'], $template->handler);
        $this->assertEquals(['name' => new ListCompletionProvider(['intro', 'setup'])], $template->completionProviders);
        $this->assertTrue($template->matches('file:///docs/intro'));

        $prompt = $cached->getPrompt('greet');
        $this->assertSame([CachedElements::class, 'greet'], $prompt->handler);
        $this->assertSame('name', $prompt->prompt->arguments[0]->name);
    }

    public function testAnotherCacheKeyBuildsTheElementsAgain()
    {
        $cache = new ArrayAdapter();
        (new CachedElementLoader($this->reflectedLoader(), $cache, 'elements'))->load(new Registry());

        $this->expectException(LogicException::class);

        (new CachedElementLoader($this->failingLoader(), $cache, 'other_elements'))->load(new Registry());
    }

    public function testElementsWithAClosureHandlerAreNotCached()
    {
        $cache = new ArrayAdapter();
        $loader = new ReflectedElementLoader(tools: [[
            'handler' => static fn (string $query): string => $query,
            'name' => 'echo',
            'title' => null,
            'description' => null,
            'annotations' => null,
            'icons' => null,
            'meta' => null,
            'outputSchema' => null,
        ]]);

        $registry = new Registry();
        (new CachedElementLoader($loader, $cache, 'elements'))->load($registry);

        $this->assertTrue($registry->hasTool('echo'));
        $this->assertFalse($cache->hasItem('elements'));
    }

    private function reflectedLoader(): ReflectedElementLoader
    {
        return new ReflectedElementLoader(
            [[
                'handler' => [CachedElements::class, 'search'],
                'name' => 'search',
                'title' => 'Search',
                'description' => null,
                'annotations' => null,
                'icons' => null,
                'meta' => ['free_form' => new \stdClass()],
                'outputSchema' => null,
            ]],
            [[
                'handler' => [CachedElements::class, 'readme'],
                'uri' => 'file:///readme',
                'name' => 'readme',
                'title' => null,
                'description' => null,
                'mimeType' => 'text/plain',
                'size' => null,
                'annotations' => null,
                'icons' => null,
                'meta' => null,
            ]],
            [[
                'handler' => [CachedElements::class, 'docs'],
                'uriTemplate' => 'file:///docs/{name}',
                'name' => 'docs',
                'title' => null,
                'description' => null,
                'mimeType' => null,
                'annotations' => null,
                'meta' => null,
            ]],
            [[
                'handler' => [CachedElements::class, 'greet'],
                'name' => 'greet',
                'title' => null,
                'description' => null,
                'icons' => null,
                'meta' => null,
            ]],
        );
    }

    private function failingLoader(): LoaderInterface
    {
        return new class implements LoaderInterface {
            public function load(RegistryInterface $registry): void
            {
                throw new LogicException('The elements must be registered from the cache.');
            }
        };
    }
}

class CachedElements
{
    /**
     * Searches the catalog.
     */
    public function search(string $query, int $limit = 10): string
    {
        return $query.$limit;
    }

    public function readme(): string
    {
        return 'readme';
    }

    public function docs(#[CompletionProvider(values: ['intro', 'setup'])] string $name): string
    {
        return $name;
    }

    public function greet(string $name): string
    {
        return 'Hello '.$name;
    }
}
