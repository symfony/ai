<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\McpBundle\Tests\Client;

use Mcp\Client\Client;
use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\PromptReference;
use PHPUnit\Framework\TestCase;
use Symfony\AI\McpBundle\Client\ServerConnection;
use Symfony\AI\McpBundle\Exception\ConnectionException;
use Symfony\AI\McpBundle\Exception\RemoteCallException;
use Symfony\AI\McpBundle\Tests\Double\InMemoryTransport;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ServerConnectionTest extends TestCase
{
    public function testDoesNotConnectOnConstruction()
    {
        $transport = new InMemoryTransport();
        $connection = $this->createConnection($transport);

        $this->assertSame(0, $transport->connectCount);
        $this->assertFalse($connection->isConnected());
    }

    public function testConnectsOnFirstUseAndOnlyOnce()
    {
        $transport = new InMemoryTransport(['tools/list' => [['tools' => []]]]);
        $connection = $this->createConnection($transport);

        $connection->listTools();
        $connection->listTools();
        $connection->listTools();

        $this->assertSame(1, $transport->connectCount);
        $this->assertTrue($connection->isConnected());
    }

    public function testCallToolForwardsNameAndArguments()
    {
        $transport = new InMemoryTransport(['tools/call' => [['content' => [['type' => 'text', 'text' => 'ok']]]]]);
        $connection = $this->createConnection($transport);

        $connection->callTool('publish', ['id' => 42]);

        $call = end($transport->sent);
        $this->assertSame('tools/call', $call['method']);
        $this->assertSame('publish', $call['params']['name']);
        $this->assertSame(['id' => 42], $call['params']['arguments']);
    }

    public function testGetToolsFollowsPaginationToItsEnd()
    {
        $transport = new InMemoryTransport(['tools/list' => [
            ['tools' => [$this->tool('first')], 'nextCursor' => 'page-2'],
            ['tools' => [$this->tool('second')]],
        ]]);

        $tools = $this->createConnection($transport)->getTools();

        $this->assertCount(2, $tools);
        $this->assertSame(['first', 'second'], \array_map(static fn ($tool): string => $tool->name, $tools));
    }

    public function testGetToolsFailsWhenTheServerRepeatsACursor()
    {
        $transport = new InMemoryTransport(['tools/list' => [
            ['tools' => [$this->tool('first')], 'nextCursor' => 'page-2'],
            ['tools' => [$this->tool('second')], 'nextCursor' => 'page-2'],
        ]]);

        $this->expectException(RemoteCallException::class);
        $this->expectExceptionMessage('The "tools/list" request of MCP client "research" to server "github" returned a pagination cursor it had already returned.');

        $this->createConnection($transport)->getTools();
    }

    public function testGetToolsFollowsUpTo1000Pages()
    {
        $pages = [];
        for ($i = 1; $i < 1000; ++$i) {
            $pages[] = ['tools' => [$this->tool('tool-'.$i)], 'nextCursor' => 'page-'.($i + 1)];
        }
        $pages[] = ['tools' => [$this->tool('tool-1000')]];

        $this->assertCount(1000, $this->createConnection(new InMemoryTransport(['tools/list' => $pages]))->getTools());
    }

    public function testGetToolsFailsWhenTheServerHasMoreThan1000Pages()
    {
        $pages = [];
        for ($i = 1; $i <= 1001; ++$i) {
            $pages[] = ['tools' => [], 'nextCursor' => 'page-'.($i + 1)];
        }
        $transport = new InMemoryTransport(['tools/list' => $pages]);

        try {
            $this->createConnection($transport)->getTools();
            $this->fail('Expected a RemoteCallException.');
        } catch (RemoteCallException $e) {
            $this->assertSame('The "tools/list" request of MCP client "research" to server "github" returned more than 1000 pages.', $e->getMessage());
        }

        $this->assertCount(1000, array_filter($transport->sent, static fn (array $message): bool => 'tools/list' === ($message['method'] ?? null)));
    }

    public function testServerInfoAndInstructionsComeFromTheHandshake()
    {
        $connection = $this->createConnection(new InMemoryTransport());

        $this->assertSame('test-server', $connection->getServerInfo()?->name);
        $this->assertSame('Be nice.', $connection->getInstructions());
    }

    public function testDisconnectIsIdempotent()
    {
        $transport = new InMemoryTransport(['tools/list' => [['tools' => []]]]);
        $connection = $this->createConnection($transport);

        $connection->listTools();
        $connection->disconnect();
        $connection->disconnect();

        $this->assertSame(1, $transport->closeCount);
        $this->assertFalse($connection->isConnected());
    }

    public function testDisconnectingWithoutHavingConnectedDoesNothing()
    {
        $transport = new InMemoryTransport();

        $this->createConnection($transport)->disconnect();

        $this->assertSame(0, $transport->closeCount);
    }

    public function testReconnectsAfterDisconnect()
    {
        $transport = new InMemoryTransport(['tools/list' => [['tools' => []]]]);
        $connection = $this->createConnection($transport);

        $connection->listTools();
        $connection->disconnect();
        $connection->listTools();

        $this->assertSame(2, $transport->connectCount);
        $this->assertTrue($connection->isConnected());
    }

    public function testConnectionFailureIsTranslatedAndLeavesTheConnectionRetryable()
    {
        $transport = new InMemoryTransport(failOnConnect: true);
        $connection = $this->createConnection($transport);

        try {
            $connection->listTools();
            $this->fail('Expected a ConnectionException.');
        } catch (ConnectionException $e) {
            $this->assertSame('Failed to connect MCP client "research" to server "github": Initialization failed: the double refuses to connect.', $e->getMessage());
        }

        $this->assertFalse($connection->isConnected());

        // A failed connect must not latch: the next call tries again.
        $this->expectException(ConnectionException::class);
        $connection->listTools();
    }

    public function testRequestFailureIsTranslatedAndNamesTheOperation()
    {
        $transport = new InMemoryTransport(failures: ['tools/call' => 'tool exploded']);
        $connection = $this->createConnection($transport);

        $this->expectException(RemoteCallException::class);
        $this->expectExceptionMessage('The "tools/call" request of MCP client "research" to server "github" failed: tool exploded');

        $connection->callTool('publish');
    }

    public function testResetSwallowsDisconnectFailures()
    {
        $client = $this->createMock(Client::class);
        $client->method('isConnected')->willReturn(true);
        $client->method('disconnect')->willThrowException(new \Mcp\Client\Exception\ConnectionException('already gone'));

        $transport = new InMemoryTransport();
        $connection = new ServerConnection('research', 'github', $client, $transport);

        // Opens the connection through the real handshake path before resetting.
        $connection->getServerInfo();
        $connection->reset();

        $this->assertFalse($connection->isConnected());
    }

    public function testCompleteForwardsTheReferenceAndArgument()
    {
        $transport = new InMemoryTransport(['completion/complete' => [
            ['completion' => ['values' => ['berlin'], 'total' => 1, 'hasMore' => false]],
        ]]);
        $connection = $this->createConnection($transport);

        $result = $connection->complete(new PromptReference('venue'), ['name' => 'city', 'value' => 'ber']);

        $call = end($transport->sent);
        $this->assertSame('completion/complete', $call['method']);
        $this->assertSame(['berlin'], $result->values);
    }

    public function testProtocolVersionComesFromTheHandshake()
    {
        $connection = $this->createConnection(new InMemoryTransport());

        $this->assertSame(ProtocolVersion::V2025_11_25, $connection->getProtocolVersion());
    }

    public function testServerCapabilitiesComeFromTheHandshake()
    {
        $connection = $this->createConnection(new InMemoryTransport(['initialize' => [[
            'protocolVersion' => '2025-11-25',
            'capabilities' => ['tools' => ['listChanged' => true], 'completions' => []],
            'serverInfo' => ['name' => 'test-server', 'version' => '1.0.0'],
        ]]]));

        $capabilities = $connection->getServerCapabilities();

        $this->assertNotNull($capabilities);
        $this->assertTrue($capabilities->toolsListChanged);
        $this->assertTrue($capabilities->completions);
        $this->assertFalse($capabilities->prompts);
    }

    public function testRootsListChangedIsSentAsANotification()
    {
        $transport = new InMemoryTransport();
        $client = Client::builder()->setCapabilities(new ClientCapabilities(roots: true, rootsListChanged: true))->build();
        $connection = new ServerConnection('research', 'github', $client, $transport);

        $connection->sendRootsListChanged();

        $call = end($transport->sent);
        $this->assertSame('notifications/roots/list_changed', $call['method']);
        // A notification carries no id, so nothing waits for an answer that will never come.
        $this->assertArrayNotHasKey('id', $call);
    }

    public function testRootsListChangedWithoutTheCapabilityFailsLikeAnyOtherCall()
    {
        // The bundle advertises "roots.listChanged" only when a roots provider is configured,
        // so the SDK's refusal has to arrive as a bundle exception naming the operation.
        $connection = $this->createConnection(new InMemoryTransport());

        $this->expectException(RemoteCallException::class);
        $this->expectExceptionMessage('The "notifications/roots/list_changed" request of MCP client "research" to server "github" failed:');

        $connection->sendRootsListChanged();
    }

    public function testNamesAreExposed()
    {
        $connection = $this->createConnection(new InMemoryTransport());

        $this->assertSame('github', $connection->getName());
        $this->assertSame('research', $connection->getClientName());
    }

    private function createConnection(InMemoryTransport $transport): ServerConnection
    {
        return new ServerConnection('research', 'github', Client::builder()->build(), $transport);
    }

    /**
     * @return array<string, mixed>
     */
    private function tool(string $name): array
    {
        return ['name' => $name, 'inputSchema' => ['type' => 'object']];
    }
}
