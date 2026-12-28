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

use Mcp\Schema\Content\ImageContent;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Tool as McpTool;
use Mcp\Schema\ToolAnnotations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Bridge\Mcp\Exception\ConnectionException;
use Symfony\AI\Agent\Bridge\Mcp\Exception\ToolCallException;
use Symfony\AI\Agent\Bridge\Mcp\Exception\ToolErrorException;
use Symfony\AI\Agent\Bridge\Mcp\McpToolbox;
use Symfony\AI\Agent\Bridge\Mcp\Tests\Double\StaticToolset;
use Symfony\AI\Agent\Toolbox\ChainToolbox;
use Symfony\AI\Agent\Toolbox\Event\ToolExecutionStarting;
use Symfony\AI\Agent\Toolbox\Event\ToolExecutionSucceeded;
use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Agent\Toolbox\FaultTolerantToolbox;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class McpToolboxTest extends TestCase
{
    public function testAdvertisesTheRemoteToolsWithPrefixedNames()
    {
        $toolbox = new McpToolbox(new StaticToolset(tools: [
            $this->remoteTool('echo', ['msg' => ['type' => 'string']], 'Echoes a message back.'),
            $this->remoteTool('sum', ['a' => ['type' => 'integer']]),
        ]));

        $tools = $toolbox->getTools();

        $this->assertCount(2, $tools);
        $this->assertInstanceOf(Tool::class, $tools[0]);
        $this->assertSame('demo_echo', $tools[0]->getName());
        $this->assertSame('echo', $tools[0]->getReference()->getMethod());
        $this->assertSame(McpToolbox::class, $tools[0]->getReference()->getClass());
        $this->assertSame('Echoes a message back.', $tools[0]->getDescription());
        $this->assertSame(['type' => 'object', 'properties' => ['msg' => ['type' => 'string']], 'required' => ['msg']], $tools[0]->getParameters());

        $this->assertSame('demo_sum', $tools[1]->getName());
        $this->assertSame('', $tools[1]->getDescription());
    }

    public function testExplicitPrefixWinsOverTheToolsetName()
    {
        $toolbox = new McpToolbox(new StaticToolset(tools: [$this->remoteTool('echo')]), 'fs.');

        $this->assertSame('fs.echo', $toolbox->getTools()[0]->getName());
    }

    public function testEmptyPrefixLeavesTheRemoteNamesUnchanged()
    {
        $toolbox = new McpToolbox(new StaticToolset(tools: [$this->remoteTool('echo')]), '');

        $this->assertSame('echo', $toolbox->getTools()[0]->getName());
    }

    public function testToolWithoutArgumentsHasNoParameters()
    {
        $toolset = new StaticToolset(tools: [
            new McpTool(name: 'ping', title: null, inputSchema: ['type' => 'object', 'properties' => new \stdClass(), 'required' => []], description: null, annotations: null),
        ]);

        // An empty "properties" object would reach the platform as "[]", which is not a JSON object.
        $this->assertNull((new McpToolbox($toolset))->getTools()[0]->getParameters());
    }

    public function testAnnotationsBecomeToolMetadata()
    {
        $toolset = new StaticToolset(tools: [
            new McpTool(
                name: 'delete',
                title: null,
                inputSchema: ['type' => 'object', 'properties' => new \stdClass(), 'required' => []],
                description: null,
                annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false),
            ),
        ]);

        $tool = (new McpToolbox($toolset))->getTools()[0];
        $metadata = $tool->getMetadata();

        $this->assertSame([
            'readOnlyHint' => false,
            'destructiveHint' => true,
            'idempotentHint' => false,
            'openWorldHint' => false,
        ], $metadata);
    }

    public function testOnlyTheHintsTheServerSentBecomeMetadata()
    {
        $toolset = new StaticToolset(tools: [
            new McpTool(
                name: 'search',
                title: null,
                inputSchema: ['type' => 'object', 'properties' => new \stdClass(), 'required' => []],
                description: null,
                annotations: new ToolAnnotations(readOnlyHint: true),
            ),
        ]);

        $tool = (new McpToolbox($toolset))->getTools()[0];

        $this->assertSame([Effect::ReadOnly, Effect::OpenWorld], $tool->getEffects());
        $this->assertSame(['readOnlyHint' => true], $tool->getMetadata());
    }

    /**
     * @param list<Effect> $effects
     */
    #[DataProvider('provideAnnotations')]
    public function testAnnotationsBecomeTheEffectsOfTheTool(?ToolAnnotations $annotations, array $effects)
    {
        $toolset = new StaticToolset(tools: [
            new McpTool(
                name: 'search',
                title: null,
                inputSchema: ['type' => 'object', 'properties' => new \stdClass(), 'required' => []],
                description: null,
                annotations: $annotations,
            ),
        ]);

        $this->assertSame($effects, (new McpToolbox($toolset))->getTools()[0]->getEffects());
    }

    /**
     * @return iterable<string, array{?ToolAnnotations, list<Effect>}>
     */
    public static function provideAnnotations(): iterable
    {
        yield 'no annotations' => [null, [Effect::Destructive, Effect::OpenWorld]];
        yield 'no hints' => [new ToolAnnotations(), [Effect::Destructive, Effect::OpenWorld]];
        yield 'read-only' => [new ToolAnnotations(readOnlyHint: true), [Effect::ReadOnly, Effect::OpenWorld]];
        yield 'read-only wins over destructive' => [new ToolAnnotations(readOnlyHint: true, destructiveHint: true), [Effect::ReadOnly, Effect::OpenWorld]];
        yield 'not read-only' => [new ToolAnnotations(readOnlyHint: false), [Effect::Destructive, Effect::OpenWorld]];
        yield 'destructive' => [new ToolAnnotations(destructiveHint: true), [Effect::Destructive, Effect::OpenWorld]];
        yield 'not destructive' => [new ToolAnnotations(readOnlyHint: false, destructiveHint: false), [Effect::OpenWorld]];
        yield 'idempotent' => [new ToolAnnotations(idempotentHint: true), [Effect::Destructive, Effect::Idempotent, Effect::OpenWorld]];
        yield 'not open world' => [new ToolAnnotations(readOnlyHint: true, openWorldHint: false), [Effect::ReadOnly]];
        yield 'not destructive, not open world' => [new ToolAnnotations(destructiveHint: false, openWorldHint: false), []];
    }

    public function testNoAnnotationsMeansNoMetadata()
    {
        $toolbox = new McpToolbox(new StaticToolset(tools: [$this->remoteTool('echo')]));

        $tool = $toolbox->getTools()[0];

        $this->assertSame([], $tool->getMetadata());
    }

    public function testAnnotationsTitleIsNotMetadataSinceItIsDeprecatedInFavorOfToolTitle()
    {
        $toolset = new StaticToolset(tools: [
            new McpTool(
                name: 'search',
                title: null,
                inputSchema: ['type' => 'object', 'properties' => new \stdClass(), 'required' => []],
                description: null,
                annotations: new ToolAnnotations(title: 'Search', readOnlyHint: true),
            ),
        ]);

        $this->assertSame(['readOnlyHint' => true], (new McpToolbox($toolset))->getTools()[0]->getMetadata());
    }

    public function testRemoteToolsAreListedOnlyOnce()
    {
        $toolset = new StaticToolset(tools: [$this->remoteTool('echo')]);
        $toolbox = new McpToolbox($toolset);

        $toolbox->getTools();
        $toolbox->getTools();

        $this->assertSame(1, $toolset->listCalls);
    }

    public function testResetListsTheRemoteToolsAgain()
    {
        $toolset = new StaticToolset(tools: [$this->remoteTool('echo')]);
        $toolbox = new McpToolbox($toolset);

        $toolbox->getTools();
        $toolbox->reset();
        $toolbox->getTools();

        $this->assertSame(2, $toolset->listCalls);
    }

    public function testResetBeforeAnyListingIsHarmless()
    {
        $toolset = new StaticToolset(tools: [$this->remoteTool('echo')]);
        $toolbox = new McpToolbox($toolset);

        $toolbox->reset();

        $this->assertCount(1, $toolbox->getTools());
        $this->assertSame(1, $toolset->listCalls);
    }

    public function testResetKeepsTheRetryDelayOfAnUnreachableServer()
    {
        $clock = new MockClock();
        $toolset = new StaticToolset(tools: [$this->remoteTool('echo')], listFailure: $this->unreachable());
        $toolbox = new McpToolbox($toolset, null, new NullLogger(), null, 60, $clock);

        $this->assertSame([], $toolbox->getTools());

        $toolset->listFailure = null;
        $toolbox->reset();
        $clock->sleep(30);

        $this->assertSame([], $toolbox->getTools());
        $this->assertSame(1, $toolset->listCalls);
    }

    public function testExecuteForwardsTheRemoteToolNameAndArguments()
    {
        $toolset = $this->toolset('echo', new CallToolResult([new TextContent('echoed: hello')]));

        $result = (new McpToolbox($toolset))->execute(new ToolCall('call_1', 'demo_echo', ['msg' => 'hello']));

        $this->assertInstanceOf(ToolResult::class, $result);
        $this->assertSame('echoed: hello', $result->getResult());
        $this->assertSame([['name' => 'echo', 'arguments' => ['msg' => 'hello']]], $toolset->calls);
    }

    public function testExecuteJoinsMultipleTextChunks()
    {
        $toolset = $this->toolset('read', new CallToolResult([new TextContent('first'), new TextContent('second')]));

        $this->assertSame("first\nsecond", (new McpToolbox($toolset))->execute(new ToolCall('call_2', 'demo_read'))->getResult());
    }

    public function testExecuteKeepsNonTextContentAlongsideTheRenderedText()
    {
        $image = new ImageContent('YmluYXJ5', 'image/png');
        $toolset = $this->toolset('screenshot', new CallToolResult([new TextContent('taken'), $image]));

        $result = (new McpToolbox($toolset))->execute(new ToolCall('call_3', 'demo_screenshot'))->getResult();

        $this->assertSame('taken', $result['text']);
        $this->assertSame($image, $result['content'][1]);
    }

    public function testExecuteReturnsStructuredContentWhenProvided()
    {
        $toolset = $this->toolset('calc', new CallToolResult([new TextContent('{"answer":42}')], false, ['answer' => 42]));

        $this->assertSame(['answer' => 42], (new McpToolbox($toolset))->execute(new ToolCall('call_4', 'demo_calc'))->getResult());
    }

    public function testExecuteRecognisesAMirrorSerializedInAnotherKeyOrder()
    {
        $structured = ['user' => ['name' => 'Ada', 'id' => 7], 'tags' => ['b', 'a']];
        $toolset = $this->toolset('whoami', new CallToolResult([new TextContent('{"tags":["b","a"],"user":{"id":7,"name":"Ada"}}')], false, $structured));

        $this->assertSame($structured, (new McpToolbox($toolset))->execute(new ToolCall('call_12', 'demo_whoami'))->getResult());
    }

    public function testExecuteKeepsAHumanReadableMessageAlongsideStructuredContent()
    {
        $message = new TextContent('The answer is 42.');
        $toolset = $this->toolset('calc', new CallToolResult([new TextContent('{"answer":42}'), $message], false, ['answer' => 42]));

        $result = (new McpToolbox($toolset))->execute(new ToolCall('call_13', 'demo_calc'))->getResult();

        $this->assertSame(['answer' => 42], $result['structuredContent']);
        $this->assertSame([$message], $result['content']);
    }

    public function testExecuteKeepsATextBlockWhoseTypesDifferFromTheStructuredContent()
    {
        $text = new TextContent('{"answer":"42"}');
        $toolset = $this->toolset('calc', new CallToolResult([$text], false, ['answer' => 42]));

        $result = (new McpToolbox($toolset))->execute(new ToolCall('call_14', 'demo_calc'))->getResult();

        $this->assertSame(['answer' => 42], $result['structuredContent']);
        $this->assertSame([$text], $result['content']);
    }

    public function testExecuteKeepsNonTextContentAlongsideStructuredContent()
    {
        $image = new ImageContent('YmluYXJ5', 'image/png');
        $toolset = $this->toolset('chart', new CallToolResult([new TextContent('{"total":3}'), $image], false, ['total' => 3]));

        $result = (new McpToolbox($toolset))->execute(new ToolCall('call_10', 'demo_chart'))->getResult();

        $this->assertSame(['total' => 3], $result['structuredContent']);
        $this->assertSame([$image], $result['content']);
    }

    public function testExecuteFallsBackToTheTextWhenStructuredContentIsEmpty()
    {
        // A client decodes the `{}` such a server sends into an empty array.
        $toolset = $this->toolset('search', new CallToolResult([new TextContent('no matches')], false, []));

        $this->assertSame('no matches', (new McpToolbox($toolset))->execute(new ToolCall('call_11', 'demo_search'))->getResult());
    }

    public function testExecuteReportsServerSideErrorAsToolErrorException()
    {
        $toolset = $this->toolset('oops', new CallToolResult([new TextContent('boom')], true));

        try {
            (new McpToolbox($toolset))->execute(new ToolCall('call_5', 'demo_oops'));
            $this->fail('Expected a ToolErrorException.');
        } catch (ToolErrorException $e) {
            $this->assertSame('Tool "oops" on MCP server "demo" returned an error: boom', $e->getMessage());
            $this->assertSame('boom', $e->getToolCallResult());
        }
    }

    public function testExecuteReportsStructuredErrorPayloadAsJson()
    {
        $toolset = $this->toolset('oops', new CallToolResult([], true, ['code' => 'E_NOPE']));

        try {
            (new McpToolbox($toolset))->execute(new ToolCall('call_6', 'demo_oops'));
            $this->fail('Expected a ToolErrorException.');
        } catch (ToolErrorException $e) {
            $this->assertSame('Tool "oops" on MCP server "demo" returned an error: {"code":"E_NOPE"}', $e->getMessage());
            $this->assertSame('{"code":"E_NOPE"}', $e->getToolCallResult());
        }
    }

    public function testTheServerErrorMessageReachesTheModelThroughAFaultTolerantToolbox()
    {
        $toolset = $this->toolset('movie_details', new CallToolResult([new TextContent('No movie with slug "nope".')], true));

        $result = (new FaultTolerantToolbox(new McpToolbox($toolset)))->execute(new ToolCall('call_12', 'demo_movie_details'));

        $this->assertSame('No movie with slug "nope".', $result->getResult());
    }

    public function testATransportFailureIsNotShownToTheModel()
    {
        $toolset = new StaticToolset(tools: [$this->remoteTool('oops')], results: ['oops' => ToolCallException::callFailed('demo', 'oops', new \RuntimeException('Connection to secret-host:9000 refused.'))]);

        $result = (new FaultTolerantToolbox(new McpToolbox($toolset)))->execute(new ToolCall('call_13', 'demo_oops'));

        $this->assertSame('An error occurred while executing tool "demo_oops".', $result->getResult());
    }

    public function testExecuteThrowsForAToolTheServerDoesNotAdvertise()
    {
        $this->expectException(ToolNotFoundException::class);

        (new McpToolbox(new StaticToolset()))->execute(new ToolCall('call_7', 'demo_unknown'));
    }

    public function testExecuteDispatchesTheToolCallEvents()
    {
        $dispatcher = new EventDispatcher();
        $succeeded = null;
        $dispatcher->addListener(ToolExecutionSucceeded::class, static function (ToolExecutionSucceeded $event) use (&$succeeded): void {
            $succeeded = $event;
        });

        $toolset = $this->toolset('echo', new CallToolResult([new TextContent('hi')]));
        $toolbox = new McpToolbox($toolset, null, new NullLogger(), $dispatcher);

        $toolbox->execute(new ToolCall('call_8', 'demo_echo', ['msg' => 'hi']));

        $this->assertInstanceOf(ToolExecutionSucceeded::class, $succeeded);
        $this->assertSame($toolbox, $succeeded->getTool());
        $this->assertSame('demo_echo', $succeeded->getDefinition()->getName());
        $this->assertSame(['msg' => 'hi'], $succeeded->getArguments());
    }

    public function testADeniedToolCallIsNotForwardedToTheServer()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ToolExecutionStarting::class, static function (ToolExecutionStarting $event): void {
            $event->deny('not allowed');
        });

        $toolset = $this->toolset('echo', new CallToolResult([new TextContent('hi')]));

        $result = (new McpToolbox($toolset, null, new NullLogger(), $dispatcher))->execute(new ToolCall('call_9', 'demo_echo'));

        $this->assertSame('not allowed', $result->getResult());
        $this->assertSame([], $toolset->calls);
    }

    public function testAnUnreachableServerAdvertisesNoToolsInsteadOfFailing()
    {
        $toolbox = new McpToolbox(new StaticToolset(listFailure: $this->unreachable()));

        $this->assertSame([], $toolbox->getTools());
    }

    public function testAnUnreachableServerIsLoggedAsAnError()
    {
        $failure = $this->unreachable();

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                'Failed to list the tools of MCP server "demo", it contributes none for the next 60 seconds.',
                ['exception' => $failure],
            );

        (new McpToolbox(new StaticToolset(listFailure: $failure), null, $logger))->getTools();
    }

    public function testAFailedListingIsNotRetriedBeforeTheDelayElapsed()
    {
        $clock = new MockClock();
        $toolset = new StaticToolset(tools: [$this->remoteTool('echo')], listFailure: $this->unreachable());
        $toolbox = new McpToolbox($toolset, null, new NullLogger(), null, 60, $clock);

        $this->assertSame([], $toolbox->getTools());

        $toolset->listFailure = null;
        $clock->sleep(59);

        $this->assertSame([], $toolbox->getTools());
        $this->assertSame(1, $toolset->listCalls);
    }

    public function testAFailedListingIsRetriedOnceTheDelayElapsed()
    {
        $clock = new MockClock();
        $toolset = new StaticToolset(tools: [$this->remoteTool('echo')], listFailure: $this->unreachable());
        $toolbox = new McpToolbox($toolset, null, new NullLogger(), null, 60, $clock);

        $this->assertSame([], $toolbox->getTools());

        $toolset->listFailure = null;
        $clock->sleep(60);
        $tools = $toolbox->getTools();

        $this->assertCount(1, $tools);
        $this->assertSame('demo_echo', $tools[0]->getName());
        $this->assertSame(2, $toolset->listCalls);
    }

    public function testAnUnreachableServerInAChainIsNotAskedAgainOnEveryToolCall()
    {
        $unreachable = new StaticToolset('broken', listFailure: $this->unreachable());
        $chain = new ChainToolbox([
            new McpToolbox($unreachable, null, new NullLogger(), null, 60, new MockClock()),
            new McpToolbox($this->toolset('echo', new CallToolResult([new TextContent('pong')]))),
        ]);

        $chain->getTools();
        $chain->execute(new ToolCall('call_1', 'demo_echo'));
        $chain->execute(new ToolCall('call_2', 'demo_echo'));

        $this->assertSame(1, $unreachable->listCalls);
    }

    public function testAFailedListingIsRetriedRightAwayWithoutADelay()
    {
        $toolset = new StaticToolset(tools: [$this->remoteTool('echo')], listFailure: $this->unreachable());
        $toolbox = new McpToolbox($toolset, null, new NullLogger(), null, 0, new MockClock());

        $this->assertSame([], $toolbox->getTools());

        $toolset->listFailure = null;

        $this->assertCount(1, $toolbox->getTools());
        $this->assertSame(2, $toolset->listCalls);
    }

    public function testCallingAToolOfAnUnreachableServerReportsItAsNotFound()
    {
        $toolbox = new McpToolbox(new StaticToolset(listFailure: $this->unreachable()));

        $this->expectException(ToolNotFoundException::class);

        $toolbox->execute(new ToolCall('call_1', 'demo_echo'));
    }

    private function unreachable(): ConnectionException
    {
        return ConnectionException::failed('demo', new \RuntimeException('Connection refused'));
    }

    private function toolset(string $name, CallToolResult $result): StaticToolset
    {
        return new StaticToolset(tools: [$this->remoteTool($name)], results: [$name => $result]);
    }

    /**
     * @param array<string, array<string, mixed>> $properties
     */
    private function remoteTool(string $name, array $properties = [], ?string $description = null): McpTool
    {
        return new McpTool(
            name: $name,
            title: null,
            inputSchema: ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties)],
            description: $description,
            annotations: null,
        );
    }
}
