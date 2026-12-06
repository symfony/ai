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

use Mcp\Server\Capability\Attribute\McpPrompt;
use Mcp\Server\Capability\Attribute\McpResource;
use Mcp\Server\Capability\Attribute\McpResourceTemplate;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\RegistryInterface;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\AI\McpBundle\McpBundle;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\PhpFilesAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;

final class CachedElementLoaderTest extends TestCase
{
    public function testTheElementCatalogIsBuiltOnceAndReusedAcrossServerBuilds()
    {
        $cache = new ArrayAdapter(0, false);

        $first = $this->registry($this->container($cache));
        $second = $this->registry($this->container($cache));

        $this->assertNotSame($first, $second);
        $this->assertSame(
            $first->getTool('greet')->tool,
            $second->getTool('greet')->tool,
        );
    }

    public function testTheCatalogCanBeStoredInASerializingCache()
    {
        $directory = sys_get_temp_dir().'/mcp-bundle-catalog-'.bin2hex(random_bytes(4));
        $cache = new PhpFilesAdapter('', 0, $directory, true);

        try {
            $first = $this->registry($this->container($cache));
            $second = $this->registry($this->container($cache));

            $this->assertSame('Greeting', $first->getTool('greet')->tool->title);
            $this->assertSame('Greeting', $second->getTool('greet')->tool->title);
            $this->assertSame('Greeting prompt', $second->getPrompt('greeting')->prompt->title);
            $this->assertSame('README', $second->getResource('greeting://readme', false)->resource->title);
            $this->assertSame('Greeting template', $second->getResourceTemplate('greeting://{name}')->resourceTemplate->title);
        } finally {
            (new Filesystem())->remove($directory);
        }
    }

    private function container(CacheItemPoolInterface $cache): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setParameter('kernel.cache_dir', sys_get_temp_dir());
        $container->setParameter('kernel.project_dir', __DIR__);

        $bundle = new McpBundle();
        $bundle->getContainerExtension()->load([
            'mcp' => [
                'servers' => [
                    'default' => [
                        'transports' => ['http' => false],
                        'session' => ['store' => 'memory'],
                        'registry' => '*',
                    ],
                ],
            ],
        ], $container);
        $bundle->build($container);

        $container->register('logger', NullLogger::class);
        $container->register('event_dispatcher', EventDispatcher::class);
        $container->setDefinition(GreetingTool::class, (new Definition(GreetingTool::class))->setAutoconfigured(true));

        $container->setDefinition('cache.system', (new Definition())->setSynthetic(true)->setPublic(true));
        $container->getDefinition('mcp.server.default.builder')->setPublic(true);
        $container->getDefinition('mcp.server.default.registry')->setPublic(true);

        $container->compile();
        $container->set('cache.system', $cache);

        return $container;
    }

    private function registry(ContainerBuilder $container): RegistryInterface
    {
        $container->get('mcp.server.default.builder')->build();

        $registry = $container->get('mcp.server.default.registry');
        $this->assertInstanceOf(RegistryInterface::class, $registry);

        return $registry;
    }
}

class GreetingTool
{
    #[McpTool(name: 'greet', title: 'Greeting')]
    public function greet(string $name = 'world'): string
    {
        return 'Hello '.$name;
    }

    #[McpPrompt(name: 'greeting', title: 'Greeting prompt')]
    public function greeting(): string
    {
        return 'Hello';
    }

    #[McpResource(uri: 'greeting://readme', name: 'readme', title: 'README')]
    public function readme(): string
    {
        return 'Hello';
    }

    #[McpResourceTemplate(uriTemplate: 'greeting://{name}', name: 'greeting-template', title: 'Greeting template')]
    public function template(string $name): string
    {
        return 'Hello '.$name;
    }
}
