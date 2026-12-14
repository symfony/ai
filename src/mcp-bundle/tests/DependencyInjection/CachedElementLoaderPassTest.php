<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\McpBundle\Tests\DependencyInjection;

use Mcp\Server\Builder;
use Mcp\Server\Capability\Registry\Loader\ReflectedElementLoader;
use PHPUnit\Framework\TestCase;
use Symfony\AI\McpBundle\DependencyInjection\CachedElementLoaderPass;
use Symfony\AI\McpBundle\Registry\CachedElementLoader;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

final class CachedElementLoaderPassTest extends TestCase
{
    public function testElementCallsMoveIntoTheCachedLoader()
    {
        $container = $this->container();

        (new CachedElementLoaderPass())->process($container);

        $this->assertSame(
            ['setPaginationLimit', 'addLoader'],
            array_column($container->getDefinition('mcp.server.default.builder')->getMethodCalls(), 0),
        );
        $this->assertEquals(
            ['addLoader', [new Reference('mcp.server.default.element_loader')]],
            $container->getDefinition('mcp.server.default.builder')->getMethodCalls()[1],
        );

        $loader = $container->getDefinition('mcp.server.default.element_loader');
        $this->assertSame(CachedElementLoader::class, $loader->getClass());
        $this->assertEquals(new Reference('mcp.server.default.element_loader.inner'), $loader->getArgument(0));
        $this->assertEquals(new Reference('cache.system'), $loader->getArgument(1));
        $this->assertStringStartsWith('mcp_elements_', $loader->getArgument(2));

        $inner = $container->getDefinition('mcp.server.default.element_loader.inner');
        $this->assertSame(ReflectedElementLoader::class, $inner->getClass());
        $this->assertSame([[
            'handler' => ['App\Search', '__invoke'],
            'name' => 'search',
            'title' => null,
            'description' => null,
            'annotations' => null,
            'inputSchema' => ['type' => 'object'],
            'icons' => null,
            'meta' => null,
            'outputSchema' => null,
        ]], $inner->getArgument(0));
        $this->assertSame('file:///readme', $inner->getArgument(1)[0]['uri']);
        $this->assertSame('file:///docs/{name}', $inner->getArgument(2)[0]['uriTemplate']);
        $this->assertSame('greet', $inner->getArgument(3)[0]['name']);
        $this->assertEquals(new Reference('logger'), $inner->getArgument(4));
    }

    public function testCacheKeyFollowsTheRegisteredElements()
    {
        $container = $this->container();
        (new CachedElementLoaderPass())->process($container);

        $same = $this->container();
        (new CachedElementLoaderPass())->process($same);

        $changed = $this->container('Search the catalog');
        (new CachedElementLoaderPass())->process($changed);

        $key = $container->getDefinition('mcp.server.default.element_loader')->getArgument(2);

        $this->assertSame($key, $same->getDefinition('mcp.server.default.element_loader')->getArgument(2));
        $this->assertNotSame($key, $changed->getDefinition('mcp.server.default.element_loader')->getArgument(2));
    }

    public function testBuilderIsLeftAloneInDebugMode()
    {
        $container = $this->container();
        $container->setParameter('kernel.debug', true);

        (new CachedElementLoaderPass())->process($container);

        $this->assertFalse($container->hasDefinition('mcp.server.default.element_loader'));
        $this->assertCount(5, $container->getDefinition('mcp.server.default.builder')->getMethodCalls());
    }

    public function testBuilderIsLeftAloneWithoutTheSystemCache()
    {
        $container = $this->container();
        $container->removeDefinition('cache.system');

        (new CachedElementLoaderPass())->process($container);

        $this->assertFalse($container->hasDefinition('mcp.server.default.element_loader'));
        $this->assertCount(5, $container->getDefinition('mcp.server.default.builder')->getMethodCalls());
    }

    public function testBuilderWithoutElementsGetsNoLoader()
    {
        $container = $this->container();
        $container->getDefinition('mcp.server.default.builder')->setMethodCalls([['setPaginationLimit', [50]]]);

        (new CachedElementLoaderPass())->process($container);

        $this->assertFalse($container->hasDefinition('mcp.server.default.element_loader'));
    }

    private function container(?string $toolDescription = null): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->register('cache.system', ArrayAdapter::class);
        $container->register('mcp.server.default.builder', Builder::class)
            ->addMethodCall('setPaginationLimit', [50])
            ->addMethodCall('addTool', [['App\Search', '__invoke'], 'search', null, $toolDescription, null, ['type' => 'object']])
            ->addMethodCall('addResource', [['App\Docs', 'readme'], 'file:///readme'])
            ->addMethodCall('addResourceTemplate', [['App\Docs', 'docs'], 'file:///docs/{name}'])
            ->addMethodCall('addPrompt', [['App\Greet', '__invoke'], 'greet'])
            ->addTag('mcp.server.builder', ['server' => 'default']);

        return $container;
    }
}
