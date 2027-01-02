<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\Mcp\Tests;

use Mcp\Client\Client;
use Mcp\Client\Configuration;
use Mcp\Client\Exception\ConnectionException as McpConnectionException;
use Mcp\Client\Exception\RequestException;
use Mcp\Client\Protocol;
use Mcp\Client\Transport\TransportInterface;
use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Implementation;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Result\ListToolsResult;
use Mcp\Schema\Tool as McpTool;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Bridge\Mcp\ClientToolset;
use Symfony\AI\Agent\Bridge\Mcp\Exception\ConnectionException;
use Symfony\AI\Agent\Bridge\Mcp\Exception\ToolCallException;

final class ClientToolsetTest extends TestCase
{
    public function testConnectIsCalledOnceAcrossMultipleOperations()
    {
        $client = $this->createClient();
        $client->expects($this->once())->method('connect');
        $client->method('listTools')->willReturn(new ListToolsResult([]));

        $toolset = new ClientToolset('demo', $client, $this->createMock(TransportInterface::class));

        $toolset->getTools();
        $toolset->getTools();
    }

    public function testGetToolsPaginatesAcrossCursors()
    {
        $page1 = new ListToolsResult([$this->makeTool('a')], 'cursor-1');
        $page2 = new ListToolsResult([$this->makeTool('b'), $this->makeTool('c')], null);

        $client = $this->createClient();
        $client->method('connect');
        $client->expects($this->exactly(2))
            ->method('listTools')
            ->willReturnOnConsecutiveCalls($page1, $page2);

        $toolset = new ClientToolset('demo', $client, $this->createMock(TransportInterface::class));
        $tools = $toolset->getTools();

        $this->assertCount(3, $tools);
        $this->assertSame(['a', 'b', 'c'], \array_map(static fn (McpTool $t) => $t->name, $tools));
    }

    public function testGetToolsFailsWhenTheServerRepeatsACursor()
    {
        $client = $this->createClient();
        $client->method('connect');
        $client->expects($this->exactly(3))
            ->method('listTools')
            ->willReturnOnConsecutiveCalls(
                new ListToolsResult([$this->makeTool('a')], 'cursor-1'),
                new ListToolsResult([$this->makeTool('b')], 'cursor-2'),
                new ListToolsResult([$this->makeTool('c')], 'cursor-1'),
            );

        $toolset = new ClientToolset('demo', $client, $this->createMock(TransportInterface::class));

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Failed to list tools on MCP server "demo": the server returned a pagination cursor it had already returned.');

        $toolset->getTools();
    }

    public function testGetToolsFollowsUpTo1000Pages()
    {
        $calls = 0;

        $client = $this->createClient();
        $client->method('connect');
        $client->expects($this->exactly(1000))
            ->method('listTools')
            ->willReturnCallback(function () use (&$calls): ListToolsResult {
                ++$calls;

                return new ListToolsResult([$this->makeTool('tool-'.$calls)], 1000 === $calls ? null : 'cursor-'.$calls);
            });

        $toolset = new ClientToolset('demo', $client, $this->createMock(TransportInterface::class));

        $this->assertCount(1000, $toolset->getTools());
    }

    public function testGetToolsFailsWhenTheServerHasMoreThan1000Pages()
    {
        $calls = 0;

        $client = $this->createClient();
        $client->method('connect');
        $client->expects($this->exactly(1000))
            ->method('listTools')
            ->willReturnCallback(static function () use (&$calls): ListToolsResult {
                return new ListToolsResult([], 'cursor-'.++$calls);
            });

        $toolset = new ClientToolset('demo', $client, $this->createMock(TransportInterface::class));

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Failed to list tools on MCP server "demo": the server returned more than 1000 pages.');

        $toolset->getTools();
    }

    public function testCallToolForwardsToTheClient()
    {
        $client = $this->createClient();
        $client->method('connect');
        $client->expects($this->once())
            ->method('callTool')
            ->with('echo', ['msg' => 'hello'])
            ->willReturn($expected = new CallToolResult([new TextContent('echoed: hello')]));

        $toolset = new ClientToolset('demo', $client, $this->createMock(TransportInterface::class));

        $this->assertSame($expected, $toolset->callTool('echo', ['msg' => 'hello']));
    }

    public function testConnectFailureWrappedAsBridgeException()
    {
        $client = $this->createClient();
        $client->method('connect')->willThrowException(new McpConnectionException('handshake failed'));

        $toolset = new ClientToolset('demo', $client, $this->createMock(TransportInterface::class));

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Failed to connect to MCP server "demo": handshake failed');

        $toolset->getTools();
    }

    public function testListFailureWrappedAsBridgeException()
    {
        $client = $this->createClient();
        $client->method('connect');
        $client->method('listTools')->willThrowException(new RequestException('rpc fail'));

        $toolset = new ClientToolset('demo', $client, $this->createMock(TransportInterface::class));

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Failed to list tools on MCP server "demo": rpc fail');

        $toolset->getTools();
    }

    public function testCallFailureWrappedAsBridgeException()
    {
        $client = $this->createClient();
        $client->method('connect');
        $client->method('callTool')->willThrowException(new RequestException('rpc fail'));

        $toolset = new ClientToolset('demo', $client, $this->createMock(TransportInterface::class));

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Tool "die" on MCP server "demo" failed: rpc fail');

        $toolset->callTool('die');
    }

    public function testDisconnectIsIdempotentAndOnlyClosesAnOpenConnection()
    {
        $client = $this->createClient();
        $client->method('connect');
        $client->method('listTools')->willReturn(new ListToolsResult([]));
        $client->expects($this->once())->method('disconnect');

        $toolset = new ClientToolset('demo', $client, $this->createMock(TransportInterface::class));

        $toolset->disconnect();
        $toolset->getTools();
        $toolset->disconnect();
        $toolset->disconnect();
    }

    public function testNameIsTheRemoteServerName()
    {
        $toolset = new ClientToolset('filesystem', $this->createClient(), $this->createMock(TransportInterface::class));

        $this->assertSame('filesystem', $toolset->getName());
    }

    public function testALostConnectionIsReopenedOnTheNextCall()
    {
        $expected = new CallToolResult([new TextContent('back again')]);
        $calls = 0;

        $client = $this->createClient();
        // connect() running twice is the proof: the dead transport was dropped, not reused.
        $client->expects($this->exactly(2))->method('connect');
        $client->expects($this->exactly(2))
            ->method('callTool')
            ->willReturnCallback(static function () use (&$calls, $expected): CallToolResult {
                if (1 === ++$calls) {
                    throw new McpConnectionException('broken pipe');
                }

                return $expected;
            });

        $toolset = new ClientToolset('demo', $client, $this->createMock(TransportInterface::class));

        try {
            $toolset->callTool('echo');
        } catch (ToolCallException) {
            // The dead transport is reported to the caller, and dropped so the next call reconnects.
        }

        $this->assertSame($expected, $toolset->callTool('echo'));
    }

    public function testAnErrorReturnedByTheServerKeepsTheConnection()
    {
        $client = $this->createClient();
        // One connect() across both failures: the connection was never dropped in between.
        $client->expects($this->once())->method('connect');
        $client->method('callTool')->willThrowException(new RequestException('no such tool'));

        $toolset = new ClientToolset('demo', $client, $this->createMock(TransportInterface::class));

        // A server that answers is alive: only the transport dying drops the connection.
        foreach (['nope', 'nope-again'] as $name) {
            try {
                $toolset->callTool($name);
                $this->fail('Expected a ToolCallException.');
            } catch (ToolCallException) {
            }
        }
    }

    private function makeTool(string $name): McpTool
    {
        return new McpTool(
            name: $name,
            title: null,
            inputSchema: ['type' => 'object', 'properties' => [], 'required' => []],
            description: null,
            annotations: null,
        );
    }

    /**
     * @return Client&MockObject
     */
    private function createClient(): Client
    {
        return $this->getMockBuilder(Client::class)
            ->setConstructorArgs([
                new Protocol(),
                new Configuration(new Implementation('test', '1.0'), new ClientCapabilities()),
            ])
            ->onlyMethods(['connect', 'listTools', 'callTool', 'disconnect'])
            ->getMock();
    }
}
