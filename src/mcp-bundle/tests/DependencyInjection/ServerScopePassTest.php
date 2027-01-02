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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\McpBundle\DependencyInjection\ServerScopePass;
use Symfony\AI\McpBundle\Exception\LogicException;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

final class ServerScopePassTest extends TestCase
{
    #[DataProvider('provideTags')]
    public function testServicesOnlyReachTheServersTheirTagsName(string $tag, string $method)
    {
        $container = $this->containerWithBuilders($tag, $method);
        $this->register($container, 'app.shared', $tag, [[]]);
        $this->register($container, 'app.editorial', $tag, [['server' => 'editors']]);
        $this->register($container, 'app.autoconfigured', $tag, [['server' => 'editors'], []]);
        $this->register($container, 'app.both', $tag, [['server' => 'public'], ['server' => 'editors']]);

        (new ServerScopePass())->process($container);

        $this->assertSame(['app.shared', 'app.both'], $this->iteratedServiceIds($container, 'public', $method));
        $this->assertSame(['app.shared', 'app.editorial', 'app.autoconfigured', 'app.both'], $this->iteratedServiceIds($container, 'editors', $method));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideTags(): iterable
    {
        yield 'loaders' => ['mcp.loader', 'addLoaders'];
        yield 'request handlers' => ['mcp.request_handler', 'addRequestHandlers'];
        yield 'notification handlers' => ['mcp.notification_handler', 'addNotificationHandlers'];
    }

    public function testPriorityOrderIsKept()
    {
        $container = $this->containerWithBuilders('mcp.request_handler', 'addRequestHandlers');
        $this->register($container, 'app.low', 'mcp.request_handler', [['priority' => -10]]);
        $this->register($container, 'app.high', 'mcp.request_handler', [['server' => 'editors', 'priority' => 10]]);

        (new ServerScopePass())->process($container);

        $this->assertSame(['app.low'], $this->iteratedServiceIds($container, 'public', 'addRequestHandlers'));
        $this->assertSame(['app.high', 'app.low'], $this->iteratedServiceIds($container, 'editors', 'addRequestHandlers'));
    }

    public function testIteratorIsLeftAloneWhenNoServiceNamesAServer()
    {
        $container = $this->containerWithBuilders('mcp.loader', 'addLoaders');
        $this->register($container, 'app.shared', 'mcp.loader', [[]]);

        (new ServerScopePass())->process($container);

        foreach (['public', 'editors'] as $server) {
            $this->assertInstanceOf(TaggedIteratorArgument::class, $container->getDefinition('mcp.server.'.$server.'.builder')->getMethodCalls()[0][1][0]);
        }
    }

    #[DataProvider('provideUnknownServers')]
    public function testUnknownServerIsRejected(mixed $server, string $expectedMessage)
    {
        $container = $this->containerWithBuilders('mcp.loader', 'addLoaders');
        $this->register($container, 'app.admin', 'mcp.loader', [['server' => $server]]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($expectedMessage);

        (new ServerScopePass())->process($container);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function provideUnknownServers(): iterable
    {
        yield 'unknown name' => ['admins', 'The service "app.admin" is tagged "mcp.loader" for the MCP server "admins", which is not configured. Configured servers: "public", "editors".'];
        yield 'not a name' => [['public'], 'The service "app.admin" is tagged "mcp.loader" for the MCP server "array", which is not configured.'];
    }

    public function testDoesNothingWithoutServers()
    {
        $container = new ContainerBuilder();
        $this->register($container, 'app.admin', 'mcp.loader', [['server' => 'admins']]);

        (new ServerScopePass())->process($container);

        $this->assertTrue($container->hasDefinition('app.admin'));
    }

    private function containerWithBuilders(string $tag, string $method): ContainerBuilder
    {
        $container = new ContainerBuilder();

        foreach (['public', 'editors'] as $server) {
            $container->setDefinition('mcp.server.'.$server.'.builder', (new Definition())
                ->addMethodCall($method, [new TaggedIteratorArgument($tag)])
                ->addTag('mcp.server.builder', ['server' => $server]));
        }

        return $container;
    }

    /**
     * @param list<array<string, mixed>> $tags
     */
    private function register(ContainerBuilder $container, string $id, string $tag, array $tags): void
    {
        $definition = $container->register($id, \stdClass::class);
        foreach ($tags as $attributes) {
            $definition->addTag($tag, $attributes);
        }
    }

    /**
     * @return list<string>
     */
    private function iteratedServiceIds(ContainerBuilder $container, string $server, string $method): array
    {
        foreach ($container->getDefinition('mcp.server.'.$server.'.builder')->getMethodCalls() as [$name, $arguments]) {
            if ($method === $name) {
                $this->assertInstanceOf(IteratorArgument::class, $arguments[0]);
                $this->assertNotInstanceOf(TaggedIteratorArgument::class, $arguments[0]);

                return \array_map('strval', $arguments[0]->getValues());
            }
        }

        $this->fail(\sprintf('The "%s" builder has no "%s()" call.', $server, $method));
    }
}
