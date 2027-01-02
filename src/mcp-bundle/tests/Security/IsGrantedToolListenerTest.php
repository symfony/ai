<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\McpBundle\Tests\Security;

use Mcp\Schema\Tool;
use Mcp\Server\Capability\Registry;
use Mcp\Server\Capability\Registry\Loader\ExplicitElementLoader;
use Mcp\Server\Capability\Registry\ReferenceHandler;
use Mcp\Server\ClientGateway;
use Mcp\Server\Handler\ToolHandlerInterface;
use Mcp\Server\Transport\StreamableHttpTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\McpBundle\Exception\LogicException;
use Symfony\AI\McpBundle\Security\IsGrantedToolListener;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class IsGrantedToolListenerTest extends TestCase
{
    private const CONTROLLER = 'mcp.server.default.controller::handle';

    public function testAddsTheAttributesOfTheCalledTools()
    {
        $event = $this->dispatch(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'delete_account']]);

        $this->assertSame(['ROLE_CONTROLLER', 'ROLE_ACCOUNTS', 'ROLE_ADMIN'], $this->grantedAttributes($event));
    }

    public function testAddsTheAttributesOfEveryToolOfABatch()
    {
        $event = $this->dispatch([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'delete_account']],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'list_accounts']],
        ]);

        $this->assertSame(['ROLE_CONTROLLER', 'ROLE_ACCOUNTS', 'ROLE_ADMIN', 'ROLE_ACCOUNTS', 'ROLE_USER'], $this->grantedAttributes($event));
    }

    public function testChecksABodyAtTheLimit()
    {
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'delete_account']], \JSON_THROW_ON_ERROR);

        $event = $this->dispatch($body, 'POST', self::CONTROLLER, \strlen($body));

        $this->assertSame(['ROLE_CONTROLLER', 'ROLE_ACCOUNTS', 'ROLE_ADMIN'], $this->grantedAttributes($event));
    }

    public function testLeavesABodyOverTheLimitToTheTransport()
    {
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'delete_account']], \JSON_THROW_ON_ERROR);

        $event = $this->dispatch($body.' ', 'POST', self::CONTROLLER, \strlen($body));

        $this->assertSame(['ROLE_CONTROLLER'], $this->grantedAttributes($event));
    }

    public function testLeavesABodyOverTheDefaultLimitOfTheTransportToTheTransport()
    {
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'delete_account']], \JSON_THROW_ON_ERROR);

        $event = $this->dispatch(str_pad($body, StreamableHttpTransport::DEFAULT_MAX_BODY_BYTES + 1));

        $this->assertSame(['ROLE_CONTROLLER'], $this->grantedAttributes($event));
    }

    public function testChecksTheDeepestCallThatTheTransportAccepts()
    {
        $depth = 509;
        $body = '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"delete_account","arguments":'.str_repeat('[', $depth).str_repeat(']', $depth).'}}';

        $event = $this->dispatch($body);

        $this->assertSame(['ROLE_CONTROLLER', 'ROLE_ACCOUNTS', 'ROLE_ADMIN'], $this->grantedAttributes($event));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('provideToolsRegisteredInTheRegistry')]
    public function testAddsTheAttributesOfAToolRegisteredInTheRegistry(string $name, array $expected)
    {
        $event = $this->dispatch(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name]]);

        $this->assertSame(['ROLE_CONTROLLER', ...$expected], $this->grantedAttributes($event));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideToolsRegisteredInTheRegistry(): iterable
    {
        yield 'a method' => ['refund_order', ['ROLE_BILLING', 'ROLE_ADMIN']];
        yield 'a method of an object' => ['refund_order_of_object', ['ROLE_BILLING', 'ROLE_ADMIN']];
        yield 'a method closure' => ['refund_order_closure', ['ROLE_BILLING', 'ROLE_ADMIN']];
        yield 'an invokable class' => ['cancel_order', ['ROLE_BILLING', 'ROLE_SUPPORT']];
        yield 'a closure' => ['archive_order', ['ROLE_ARCHIVIST']];
        yield 'a function' => ['export_orders', ['ROLE_ACCOUNTANT']];
        yield 'a static method' => ['refund_all_orders', ['ROLE_BILLING', 'ROLE_ADMIN']];
        yield 'a service' => ['cancel_order_service', ['ROLE_BILLING', 'ROLE_SUPPORT']];
        yield 'a closure service' => ['archive_order_service', ['ROLE_ARCHIVIST']];
        yield 'a tool handler wrapped by the SDK' => ['ship_order', ['ROLE_BILLING', 'ROLE_ADMIN']];
    }

    public function testRefusesAToolWhoseHandlerItCannotRead()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot read the #[IsGranted] attributes of the handler of the "unreadable" MCP tool.');

        $this->dispatch(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'unreadable']]);
    }

    public function testRefusesAToolWhoseWrappedHandlerItCannotRead()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot read the #[IsGranted] attributes of the handler of the "unknown_wrapper" MCP tool.');

        $this->dispatch(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'unknown_wrapper']]);
    }

    /**
     * @param array<array-key, mixed>|string $body
     */
    #[DataProvider('provideRequestsLeftAsIs')]
    public function testLeavesOtherRequestsAsIs(array|string $body, string $method = 'POST', string $controller = self::CONTROLLER)
    {
        $event = $this->dispatch($body, $method, $controller);

        $this->assertSame(['ROLE_CONTROLLER'], $this->grantedAttributes($event));
    }

    /**
     * @return iterable<string, array{0: array<array-key, mixed>|string, 1?: string, 2?: string}>
     */
    public static function provideRequestsLeftAsIs(): iterable
    {
        $call = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'delete_account']];

        yield 'another controller' => [$call, 'POST', 'mcp.server.other.controller::handle'];
        yield 'not a POST' => [$call, 'GET'];
        yield 'another method' => [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']];
        yield 'an unknown tool' => [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'unknown']]];
        yield 'a tool without attributes' => [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'ping']]];
        yield 'invalid JSON' => ['{"jsonrpc":'];
        yield 'not an object' => ['"tools/call"'];
    }

    /**
     * @param array<array-key, mixed>|string $body
     */
    private function dispatch(array|string $body, string $method = 'POST', string $controller = self::CONTROLLER, ?int $maxBodyBytes = null): ControllerEvent
    {
        $request = Request::create('http://localhost/mcp', $method, [], [], [], [], \is_string($body) ? $body : json_encode($body, \JSON_THROW_ON_ERROR));
        $request->attributes->set('_controller', $controller);

        $event = new ControllerEvent($this->createStub(HttpKernelInterface::class), [new FakeMcpController(), 'handle'], $request, HttpKernelInterface::MAIN_REQUEST);

        $registry = new Registry();
        $registry->registerTool($this->tool('refund_order'), [OrderTools::class, 'refund']);
        $registry->registerTool($this->tool('refund_order_of_object'), [new OrderTools(), 'refund']);
        $registry->registerTool($this->tool('refund_order_closure'), (new OrderTools())->refund(...));
        $registry->registerTool($this->tool('cancel_order'), CancelOrder::class);
        $registry->registerTool($this->tool('archive_order'), #[IsGranted('ROLE_ARCHIVIST')] static fn (): null => null);
        $registry->registerTool($this->tool('export_orders'), __NAMESPACE__.'\\export_orders');
        $registry->registerTool($this->tool('refund_all_orders'), OrderTools::class.'::refundAll');
        $registry->registerTool($this->tool('cancel_order_service'), 'app.cancel_order');
        $registry->registerTool($this->tool('archive_order_service'), 'app.archive_order');
        $registry->registerTool($this->tool('unreadable'), 'app.missing_handler');
        $registry->registerTool($this->tool('ping'), static fn (): string => 'pong');
        $registry->registerTool($this->tool('unknown_wrapper'), \Closure::bind(static fn (): null => null, null, ReferenceHandler::class));
        (new ExplicitElementLoader([['definition' => $this->tool('ship_order'), 'handler' => new ShipOrder()]]))->load($registry);

        $listener = new IsGrantedToolListener([self::CONTROLLER => [
            'delete_account' => [AccountTools::class, 'deleteAccount'],
            'list_accounts' => [AccountTools::class, 'listAccounts'],
        ]], [self::CONTROLLER => $maxBodyBytes], new ServiceLocator([self::CONTROLLER => static fn (): Registry => $registry]), new ServiceLocator([self::CONTROLLER => static fn (): ServiceLocator => new ServiceLocator([
            'app.cancel_order' => static fn (): CancelOrder => new CancelOrder(),
            'app.archive_order' => static fn (): \Closure => #[IsGranted('ROLE_ARCHIVIST')] static fn (): null => null,
        ])]));
        $listener->onKernelController($event);

        return $event;
    }

    private function tool(string $name): Tool
    {
        return new Tool($name, null, ['type' => 'object'], null, null);
    }

    /**
     * @return list<mixed>
     */
    private function grantedAttributes(ControllerEvent $event): array
    {
        return \array_map(static fn (IsGranted $attribute): mixed => $attribute->attribute, $event->getAttributes(IsGranted::class));
    }
}

class FakeMcpController
{
    #[IsGranted('ROLE_CONTROLLER')]
    public function handle(): void
    {
    }
}

#[IsGranted('ROLE_ACCOUNTS')]
class AccountTools
{
    #[IsGranted('ROLE_ADMIN')]
    public function deleteAccount(): void
    {
    }

    #[IsGranted('ROLE_USER')]
    public function listAccounts(): void
    {
    }
}

#[IsGranted('ROLE_BILLING')]
class OrderTools
{
    #[IsGranted('ROLE_ADMIN')]
    public function refund(): void
    {
    }

    #[IsGranted('ROLE_ADMIN')]
    public static function refundAll(): void
    {
    }
}

#[IsGranted('ROLE_BILLING')]
class CancelOrder
{
    #[IsGranted('ROLE_SUPPORT')]
    public function __invoke(): void
    {
    }
}

#[IsGranted('ROLE_BILLING')]
class ShipOrder implements ToolHandlerInterface
{
    #[IsGranted('ROLE_ADMIN')]
    public function execute(array $arguments, ClientGateway $gateway): mixed
    {
        return null;
    }
}

#[IsGranted('ROLE_ACCOUNTANT')]
function export_orders(): void
{
}
