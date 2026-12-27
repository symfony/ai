<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Anthropic\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Anthropic\ResultConverter;
use Symfony\AI\Platform\Exception\BadRequestException;
use Symfony\AI\Platform\Exception\ContentFilterException;
use Symfony\AI\Platform\Exception\ExceedContextSizeException;
use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\AI\Platform\Exception\MalformedToolCallException;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\FinishReason\FinishReason;
use Symfony\AI\Platform\FinishReason\FinishReasonCase;
use Symfony\AI\Platform\Result\CodeExecutionResult;
use Symfony\AI\Platform\Result\ExecutableCodeResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface;
use Symfony\AI\Platform\Result\Stream\Delta\MetadataDelta;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingSignature;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingStart;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\Result\Stream\Delta\ToolInputDelta;
use Symfony\AI\Platform\Result\Stream\Delta\WebSearchComplete;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\WebSearchResult;
use Symfony\AI\Platform\TokenUsage\StreamListener as TokenUsageStreamListener;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class ResultConverterTest extends TestCase
{
    public function testConvertThrowsExceptionWhenContentIsToolUseAndLacksText()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'content' => [
                [
                    'type' => 'tool_use',
                    'id' => 'toolu_01UM4PcTjC1UDiorSXVHSVFM',
                    'name' => 'xxx_tool',
                    'input' => ['action' => 'get_data'],
                ],
            ],
        ]));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');
        $handler = new ResultConverter();

        $result = $handler->convert(new RawHttpResult($httpResponse));
        $this->assertInstanceOf(ToolCallResult::class, $result);
        $this->assertCount(1, $result->getContent());
        $this->assertSame('toolu_01UM4PcTjC1UDiorSXVHSVFM', $result->getContent()[0]->getId());
        $this->assertSame('xxx_tool', $result->getContent()[0]->getName());
        $this->assertSame(['action' => 'get_data'], $result->getContent()[0]->getArguments());
    }

    public function testConvertWithCodeExecutionReturnsMultiPartResult()
    {
        $json = file_get_contents(__DIR__.'/Fixtures/code_execution.json');
        $httpClient = new MockHttpClient(new JsonMockResponse(json_decode($json, true)));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');
        $handler = new ResultConverter();

        $result = $handler->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();
        $this->assertCount(6, $parts);

        $this->assertInstanceOf(TextResult::class, $parts[0]);
        $this->assertStringStartsWith("I'll calculate the total cost", $parts[0]->getContent());

        $this->assertInstanceOf(ExecutableCodeResult::class, $parts[1]);
        $this->assertSame('srvtoolu_0195ncSpA6Lt4HPtDGcuqh9y', $parts[1]->getId());
        $this->assertNull($parts[1]->getLanguage());
        $this->assertStringContainsString('Mortgage Calculator', $parts[1]->getContent());

        $this->assertInstanceOf(CodeExecutionResult::class, $parts[2]);
        $this->assertSame('srvtoolu_0195ncSpA6Lt4HPtDGcuqh9y', $parts[2]->getId());
        $this->assertTrue($parts[2]->isSucceeded());

        $this->assertInstanceOf(ExecutableCodeResult::class, $parts[3]);
        $this->assertSame('srvtoolu_01RpzxD68AoPFshMf1RNKjSg', $parts[3]->getId());
        $this->assertSame('bash', $parts[3]->getLanguage());
        $this->assertSame('python /tmp/mortgage_calculator.py', $parts[3]->getContent());

        $this->assertInstanceOf(CodeExecutionResult::class, $parts[4]);
        $this->assertSame('srvtoolu_01RpzxD68AoPFshMf1RNKjSg', $parts[4]->getId());
        $this->assertTrue($parts[4]->isSucceeded());
        $this->assertStringContainsString('MORTGAGE CALCULATION RESULTS', $parts[4]->getContent());

        $this->assertInstanceOf(TextResult::class, $parts[5]);
        $this->assertStringStartsWith('## Summary', $parts[5]->getContent());
    }

    public function testModelNotFoundError()
    {
        $httpClient = new MockHttpClient([
            new MockResponse('{"type":"error","error":{"type":"not_found_error","message":"model: claude-3-5-sonnet-20241022"}}'),
        ]);

        $response = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');
        $converter = new ResultConverter();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('API Error [not_found_error]: "model: claude-3-5-sonnet-20241022"');

        $converter->convert(new RawHttpResult($response));
    }

    public function testUnknownError()
    {
        $httpClient = new MockHttpClient([
            new MockResponse('{"type":"error"}'),
        ]);

        $response = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');
        $converter = new ResultConverter();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('API Error [Unknown]: "An unknown error occurred."');

        $converter->convert(new RawHttpResult($response));
    }

    public function testThrowsExceedContextSizeExceptionWhenPromptIsTooLong()
    {
        $httpClient = new MockHttpClient([
            new MockResponse('{"type":"error","error":{"type":"invalid_request_error","message":"prompt is too long: 213021 tokens > 204698 maximum"}}', ['http_code' => 400]),
        ]);

        $response = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');
        $converter = new ResultConverter();

        $this->expectException(ExceedContextSizeException::class);
        $this->expectExceptionMessage('prompt is too long: 213021 tokens > 204698 maximum');

        $converter->convert(new RawHttpResult($response));
    }

    public function testThrowsBadRequestExceptionOnOtherBadRequestErrors()
    {
        $httpClient = new MockHttpClient([
            new MockResponse('{"type":"error","error":{"type":"invalid_request_error","message":"max_tokens is required"}}', ['http_code' => 400]),
        ]);

        $response = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');
        $converter = new ResultConverter();

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('max_tokens is required');

        $converter->convert(new RawHttpResult($response));
    }

    public function testStreamingToolCallsYieldsToolCallResult()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $events = [
            ['type' => 'message_start', 'message' => ['id' => 'msg_123', 'type' => 'message', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01ABC123', 'name' => 'get_weather']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"loc']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => 'ation": "']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => 'Berlin"}']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use']],
            ['type' => 'message_stop'],
        ];

        $raw = new class($httpResponse, $events) implements RawResultInterface {
            /**
             * @param array<array<string, mixed>> $events
             */
            public function __construct(
                private readonly ResponseInterface $response,
                private readonly array $events,
            ) {
            }

            public function getData(): array
            {
                return [];
            }

            public function getDataStream(): iterable
            {
                foreach ($this->events as $event) {
                    yield $event;
                }
            }

            public function getObject(): object
            {
                return $this->response;
            }
        };

        $streamResult = $converter->convert($raw, ['stream' => true]);

        $this->assertInstanceOf(StreamResult::class, $streamResult);

        $chunks = [];
        foreach ($streamResult->getContent() as $part) {
            $chunks[] = $part;
        }

        // Expect: ToolCallStart, 3x ToolInputDelta, ToolCallComplete
        $this->assertInstanceOf(ToolCallStart::class, $chunks[0]);
        $this->assertSame('toolu_01ABC123', $chunks[0]->getId());
        $this->assertSame('get_weather', $chunks[0]->getName());
        $this->assertInstanceOf(ToolInputDelta::class, $chunks[1]);
        $this->assertInstanceOf(ToolInputDelta::class, $chunks[2]);
        $this->assertInstanceOf(ToolInputDelta::class, $chunks[3]);

        $toolCallComplete = array_values(array_filter($chunks, static fn (DeltaInterface $delta) => $delta instanceof ToolCallComplete))[0] ?? null;
        $this->assertInstanceOf(ToolCallComplete::class, $toolCallComplete);
        $toolCalls = $toolCallComplete->getToolCalls();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('toolu_01ABC123', $toolCalls[0]->getId());
        $this->assertSame('get_weather', $toolCalls[0]->getName());
        $this->assertSame(['location' => 'Berlin'], $toolCalls[0]->getArguments());
    }

    public function testStreamingUsageIsNotDoubleCounted()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        // Anthropic repeats the cumulative prompt and cache token counts in
        // both message_start and message_delta. The stream aggregation sums
        // every yielded usage, so they must be counted only once.
        $raw = new InMemoryRawResult([], [
            ['type' => 'message_start', 'message' => ['id' => 'msg_123', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-4-5-20250929', 'content' => [], 'usage' => [
                'input_tokens' => 100,
                'cache_creation_input_tokens' => 200,
                'cache_read_input_tokens' => 300,
                'output_tokens' => 1,
            ]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Hello']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => [
                'input_tokens' => 100,
                'cache_creation_input_tokens' => 200,
                'cache_read_input_tokens' => 300,
                'output_tokens' => 50,
            ]],
            ['type' => 'message_stop'],
        ], $httpResponse);

        $streamResult = $converter->convert($raw, ['stream' => true]);

        $this->assertInstanceOf(StreamResult::class, $streamResult);

        $streamResult->addListener(new TokenUsageStreamListener());

        foreach ($streamResult->getContent() as $part) {
            // Drain the stream so the listener aggregates the usage events.
        }

        $tokenUsage = $streamResult->getMetadata()->get('token_usage');

        $this->assertInstanceOf(TokenUsageInterface::class, $tokenUsage);
        $this->assertSame(100, $tokenUsage->getPromptTokens());
        $this->assertSame(200, $tokenUsage->getCacheCreationTokens());
        $this->assertSame(300, $tokenUsage->getCacheReadTokens());
        $this->assertSame(50, $tokenUsage->getCompletionTokens());
        // message_delta carries no model of its own, so the aggregation only agrees on one
        // if the message_start model was carried over to it.
        $this->assertSame('claude-sonnet-4-5-20250929', $tokenUsage->getModel());
    }

    public function testStreamingThrowsWhenMessageStopIsMissing()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $raw = new InMemoryRawResult([], [
            ['type' => 'message_start', 'message' => ['id' => 'msg_123', 'type' => 'message', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01ABC123', 'name' => 'get_weather']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"location":"Berlin"}']],
            ['type' => 'content_block_stop', 'index' => 0],
        ], $httpResponse);

        $streamResult = $converter->convert($raw, ['stream' => true]);

        $this->expectException(IncompleteStreamException::class);
        $this->expectExceptionMessage('Anthropic stream ended before message_stop.');

        iterator_to_array($streamResult->getContent());
    }

    public function testStreamingThrowsWhenTruncatedAtMaxTokens()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $raw = new InMemoryRawResult([], [
            ['type' => 'message_start', 'message' => ['id' => 'msg_123', 'type' => 'message', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01ABC123', 'name' => 'write_file']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"path":"foo.md","content":"partial']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'max_tokens'], 'usage' => ['output_tokens' => 16000]],
            ['type' => 'message_stop'],
        ], $httpResponse);

        $streamResult = $converter->convert($raw, ['stream' => true]);

        $this->expectException(MaxOutputTokensException::class);
        $this->expectExceptionMessage('reaching the output token limit (16000 output tokens used)');

        iterator_to_array($streamResult->getContent());
    }

    /**
     * @param list<array<string, mixed>> $content
     */
    #[DataProvider('provideRefusalsBeforeAnyText')]
    public function testConvertThrowsWhenRefusedBeforeAnyText(array $content)
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(['stop_reason' => 'refusal', 'content' => $content]));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');

        $this->expectException(ContentFilterException::class);
        $this->expectExceptionMessage('Anthropic declined to generate a response (stop reason "refusal").');

        (new ResultConverter())->convert(new RawHttpResult($httpResponse));
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>}>
     */
    public static function provideRefusalsBeforeAnyText(): iterable
    {
        yield 'no content' => [[]];
        yield 'thinking only' => [[['type' => 'thinking', 'thinking' => 'The request asks for', 'signature' => 'sig_abc123']]];
        yield 'tool call only' => [[['type' => 'tool_use', 'id' => 'toolu_01ABC123', 'name' => 'get_weather', 'input' => ['city' => 'Berlin']]]];
    }

    public function testConvertKeepsPartialTextWhenRefusedAfterIt()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'stop_reason' => 'refusal',
            'content' => [['type' => 'text', 'text' => 'Here is']],
        ]));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');

        $result = (new ResultConverter())->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertSame('Here is', $result->getContent());
        $this->assertTrue($result->getMetadata()->get('finish_reason')->is(FinishReasonCase::CONTENT_FILTER));
    }

    public function testStreamingThrowsWhenRefusedBeforeAnyText()
    {
        $streamResult = (new ResultConverter())->convert($this->createRawResult([
            ['type' => 'message_start', 'message' => ['id' => 'msg_123', 'type' => 'message', 'role' => 'assistant', 'content' => []]],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'refusal'], 'usage' => ['output_tokens' => 0]],
            ['type' => 'message_stop'],
        ]), ['stream' => true]);

        $this->expectException(ContentFilterException::class);
        $this->expectExceptionMessage('Anthropic declined to generate a response (stop reason "refusal").');

        iterator_to_array($streamResult->getContent(), false);
    }

    public function testStreamingThrowsWhenRefusedAfterAToolCallWithoutText()
    {
        $streamResult = (new ResultConverter())->convert($this->createRawResult([
            ['type' => 'message_start', 'message' => ['id' => 'msg_123', 'type' => 'message', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01ABC123', 'name' => 'get_weather']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"city":"Berlin"}']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'refusal'], 'usage' => ['output_tokens' => 5]],
            ['type' => 'message_stop'],
        ]), ['stream' => true]);

        $this->expectException(ContentFilterException::class);

        iterator_to_array($streamResult->getContent(), false);
    }

    public function testStreamingKeepsPartialTextWhenRefusedAfterIt()
    {
        $streamResult = (new ResultConverter())->convert($this->createRawResult([
            ['type' => 'message_start', 'message' => ['id' => 'msg_123', 'type' => 'message', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Here is']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'refusal'], 'usage' => ['output_tokens' => 3]],
            ['type' => 'message_stop'],
        ]), ['stream' => true]);

        $deltas = iterator_to_array($streamResult->getContent(), false);
        $finishReason = array_values(array_filter($deltas, static fn ($delta) => $delta instanceof MetadataDelta && 'finish_reason' === $delta->getKey()));

        $this->assertEquals(new TextDelta('Here is'), array_values(array_filter($deltas, static fn ($delta) => $delta instanceof TextDelta))[0]);
        $this->assertCount(1, $finishReason);
        $this->assertTrue($finishReason[0]->getValue()->is(FinishReasonCase::CONTENT_FILTER));
    }

    public function testStreamingThrowsClearExceptionForMalformedToolCallArguments()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $raw = new InMemoryRawResult([], [
            ['type' => 'message_start', 'message' => ['id' => 'msg_123', 'type' => 'message', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01ABC123', 'name' => 'get_weather']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"city":Berlin}']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 20]],
            ['type' => 'message_stop'],
        ], $httpResponse);

        $streamResult = $converter->convert($raw, ['stream' => true]);

        $this->expectException(MalformedToolCallException::class);
        $this->expectExceptionMessage('Anthropic returned malformed JSON arguments for the "get_weather" tool: "Syntax error');

        iterator_to_array($streamResult->getContent(), false);
    }

    public function testStreamingReportsAnIncompleteStreamBeforeMalformedToolCallArguments()
    {
        $streamResult = (new ResultConverter())->convert($this->createRawResult([
            ['type' => 'message_start', 'message' => ['id' => 'msg_123', 'type' => 'message', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01ABC123', 'name' => 'get_weather']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"city":"Ber']],
            ['type' => 'content_block_stop', 'index' => 0],
        ]), ['stream' => true]);

        $this->expectException(IncompleteStreamException::class);
        $this->expectExceptionMessage('Anthropic stream ended before message_stop.');

        iterator_to_array($streamResult->getContent(), false);
    }

    public function testStreamingThrowsBeforeYieldingToolCallWhenTruncatedAtMaxTokens()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $raw = new InMemoryRawResult([], [
            ['type' => 'message_start', 'message' => ['id' => 'msg_123', 'type' => 'message', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01ABC123', 'name' => 'write_file']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"path":"foo.md"}']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'max_tokens'], 'usage' => ['output_tokens' => 16000]],
            ['type' => 'message_stop'],
        ], $httpResponse);

        $streamResult = $converter->convert($raw, ['stream' => true]);

        $chunks = [];
        $thrown = false;

        try {
            foreach ($streamResult->getContent() as $chunk) {
                $chunks[] = $chunk;
            }
        } catch (MaxOutputTokensException $e) {
            $thrown = true;
            $this->assertStringContainsString('reaching the output token limit (16000 output tokens used)', $e->getMessage());
        }

        $this->assertTrue($thrown, 'Expected a max output tokens exception.');
        $this->assertSame([], array_values(array_filter($chunks, static fn ($chunk): bool => $chunk instanceof ToolCallComplete)));
    }

    public function testStreamingDoesNotThrowOnCleanStopReason()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $raw = new InMemoryRawResult([], [
            ['type' => 'message_start', 'message' => ['id' => 'msg_123', 'type' => 'message', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Done.']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 5]],
            ['type' => 'message_stop'],
        ], $httpResponse);

        $streamResult = $converter->convert($raw, ['stream' => true]);

        $deltas = iterator_to_array($streamResult->getContent());

        $textDeltas = array_filter($deltas, static fn ($d): bool => $d instanceof TextDelta);
        $this->assertSame('Done.', array_values($textDeltas)[0]->getText());
    }

    public function testStreamingTextAndToolCallsYieldsBoth()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $events = [
            ['type' => 'message_start', 'message' => ['id' => 'msg_123', 'type' => 'message', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Let me check ']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'the weather.']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01XYZ789', 'name' => 'get_weather']],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"city": "Munich"}']],
            ['type' => 'content_block_stop', 'index' => 1],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use']],
            ['type' => 'message_stop'],
        ];

        $raw = new class($httpResponse, $events) implements RawResultInterface {
            /**
             * @param array<array<string, mixed>> $events
             */
            public function __construct(
                private readonly ResponseInterface $response,
                private readonly array $events,
            ) {
            }

            public function getData(): array
            {
                return [];
            }

            public function getDataStream(): iterable
            {
                foreach ($this->events as $event) {
                    yield $event;
                }
            }

            public function getObject(): object
            {
                return $this->response;
            }
        };

        $streamResult = $converter->convert($raw, ['stream' => true]);

        $this->assertInstanceOf(StreamResult::class, $streamResult);

        $chunks = [];
        foreach ($streamResult->getContent() as $part) {
            $chunks[] = $part;
        }

        // Filter to get just text deltas and the final ToolCallComplete
        $textDeltas = array_values(array_filter($chunks, static fn ($c) => $c instanceof TextDelta));
        $this->assertSame('Let me check ', $textDeltas[0]->getText());
        $this->assertSame('the weather.', $textDeltas[1]->getText());

        $toolCallComplete = array_values(array_filter($chunks, static fn (DeltaInterface $delta) => $delta instanceof ToolCallComplete))[0] ?? null;
        $this->assertInstanceOf(ToolCallComplete::class, $toolCallComplete);

        $toolCalls = $toolCallComplete->getToolCalls();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('toolu_01XYZ789', $toolCalls[0]->getId());
        $this->assertSame('get_weather', $toolCalls[0]->getName());
        $this->assertSame(['city' => 'Munich'], $toolCalls[0]->getArguments());
    }

    public function testStreamingThinkingBlockYieldsThinkingComplete()
    {
        $converter = new ResultConverter();

        $events = [
            ['type' => 'message_start', 'message' => ['id' => 'msg_123', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'Let me ']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'reason about this.']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'sig_abc']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => '123']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'The answer is 42.']],
            ['type' => 'content_block_stop', 'index' => 1],
            ['type' => 'message_stop'],
        ];

        $raw = $this->createRawResult($events);
        $streamResult = $converter->convert($raw, ['stream' => true]);

        $this->assertInstanceOf(StreamResult::class, $streamResult);

        $chunks = [];
        foreach ($streamResult->getContent() as $part) {
            $chunks[] = $part;
        }

        // Expect: ThinkingStart, ThinkingDelta("Let me "), ThinkingDelta("reason about this."),
        //         ThinkingSignature("sig_abc"), ThinkingSignature("123"),
        //         ThinkingComplete (accumulated), TextDelta("The answer is 42.")
        $thinkingStarts = array_values(array_filter($chunks, static fn ($c) => $c instanceof ThinkingStart));
        $this->assertCount(1, $thinkingStarts);

        $thinkingDeltas = array_values(array_filter($chunks, static fn ($c) => $c instanceof ThinkingDelta));
        $this->assertCount(2, $thinkingDeltas);
        $this->assertSame('Let me ', $thinkingDeltas[0]->getThinking());
        $this->assertSame('reason about this.', $thinkingDeltas[1]->getThinking());

        $signatures = array_values(array_filter($chunks, static fn ($c) => $c instanceof ThinkingSignature));
        $this->assertCount(2, $signatures);

        $thinkingCompletes = array_values(array_filter($chunks, static fn ($c) => $c instanceof ThinkingComplete));
        $this->assertCount(1, $thinkingCompletes);
        $this->assertSame('Let me reason about this.', $thinkingCompletes[0]->getThinking());
        $this->assertSame('sig_abc123', $thinkingCompletes[0]->getSignature());

        $textDeltas = array_values(array_filter($chunks, static fn ($c) => $c instanceof TextDelta));
        $this->assertCount(1, $textDeltas);
        $this->assertSame('The answer is 42.', $textDeltas[0]->getText());
    }

    public function testStreamingThinkingWithToolCallsYieldsBoth()
    {
        $converter = new ResultConverter();

        $events = [
            ['type' => 'message_start', 'message' => ['id' => 'msg_456', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'I need to look this up.']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'sig_xyz']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'Let me search.']],
            ['type' => 'content_block_stop', 'index' => 1],
            ['type' => 'content_block_start', 'index' => 2, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'search']],
            ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"q":"test"}']],
            ['type' => 'content_block_stop', 'index' => 2],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use']],
            ['type' => 'message_stop'],
        ];

        $raw = $this->createRawResult($events);
        $streamResult = $converter->convert($raw, ['stream' => true]);

        $chunks = [];
        foreach ($streamResult->getContent() as $part) {
            $chunks[] = $part;
        }

        $thinkingStarts = array_values(array_filter($chunks, static fn ($c) => $c instanceof ThinkingStart));
        $this->assertCount(1, $thinkingStarts);

        $thinkingCompletes = array_values(array_filter($chunks, static fn ($c) => $c instanceof ThinkingComplete));
        $this->assertCount(1, $thinkingCompletes);
        $this->assertSame('I need to look this up.', $thinkingCompletes[0]->getThinking());
        $this->assertSame('sig_xyz', $thinkingCompletes[0]->getSignature());

        $textDeltas = array_values(array_filter($chunks, static fn ($c) => $c instanceof TextDelta));
        $this->assertCount(1, $textDeltas);
        $this->assertSame('Let me search.', $textDeltas[0]->getText());

        $toolCallComplete = array_values(array_filter($chunks, static fn (DeltaInterface $delta) => $delta instanceof ToolCallComplete))[0] ?? null;
        $this->assertInstanceOf(ToolCallComplete::class, $toolCallComplete);
        $this->assertSame('toolu_01', $toolCallComplete->getToolCalls()[0]->getId());
        $this->assertSame('search', $toolCallComplete->getToolCalls()[0]->getName());
    }

    public function testStreamingThinkingWithoutSignature()
    {
        $converter = new ResultConverter();

        $events = [
            ['type' => 'message_start', 'message' => ['id' => 'msg_789', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'Quick thought.']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'Done.']],
            ['type' => 'content_block_stop', 'index' => 1],
            ['type' => 'message_stop'],
        ];

        $raw = $this->createRawResult($events);
        $streamResult = $converter->convert($raw, ['stream' => true]);

        $chunks = [];
        foreach ($streamResult->getContent() as $part) {
            $chunks[] = $part;
        }

        $thinkingStarts = array_values(array_filter($chunks, static fn ($c) => $c instanceof ThinkingStart));
        $this->assertCount(1, $thinkingStarts);

        $thinkingCompletes = array_values(array_filter($chunks, static fn ($c) => $c instanceof ThinkingComplete));
        $this->assertCount(1, $thinkingCompletes);
        $this->assertSame('Quick thought.', $thinkingCompletes[0]->getThinking());
        $this->assertNull($thinkingCompletes[0]->getSignature());
    }

    public function testConvertWithTextPreambleBeforeToolCallYieldsMultiPartResult()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Let me look that up for you.',
                ],
                [
                    'type' => 'tool_use',
                    'id' => 'toolu_01ABC123',
                    'name' => 'get_weather',
                    'input' => ['location' => 'Berlin'],
                ],
            ],
        ]));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');
        $converter = new ResultConverter();

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();
        $this->assertCount(2, $parts);

        $this->assertInstanceOf(TextResult::class, $parts[0]);
        $this->assertSame('Let me look that up for you.', $parts[0]->getContent());

        $this->assertInstanceOf(ToolCallResult::class, $parts[1]);
        $toolCalls = $parts[1]->getContent();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('toolu_01ABC123', $toolCalls[0]->getId());
        $this->assertSame('get_weather', $toolCalls[0]->getName());
        $this->assertSame(['location' => 'Berlin'], $toolCalls[0]->getArguments());
    }

    public function testNonStreamingResponseWithThinkingAndTextContent()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'content' => [
                [
                    'type' => 'thinking',
                    'thinking' => 'Let me reason about this...',
                    'signature' => 'sig_abc123',
                ],
                [
                    'type' => 'text',
                    'text' => 'The answer is 42.',
                ],
            ],
        ]));

        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');
        $converter = new ResultConverter();

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();
        $this->assertCount(2, $parts);
        $this->assertInstanceOf(ThinkingResult::class, $parts[0]);
        $this->assertSame('Let me reason about this...', $parts[0]->getContent());
        $this->assertSame('sig_abc123', $parts[0]->getSignature());
        $this->assertInstanceOf(TextResult::class, $parts[1]);
        $this->assertSame('The answer is 42.', $parts[1]->getContent());
    }

    public function testNonStreamingResponseWithOnlyThinkingContent()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'content' => [
                [
                    'type' => 'thinking',
                    'thinking' => 'Reasoning only...',
                    'signature' => 'sig_xyz',
                ],
            ],
        ]));

        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');
        $converter = new ResultConverter();

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(ThinkingResult::class, $result);
        $this->assertSame('Reasoning only...', $result->getContent());
        $this->assertSame('sig_xyz', $result->getSignature());
    }

    public function testThrowsServerExceptionOnServerErrorStatusBeforeStreaming()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(['error' => ['message' => 'Service Unavailable']], ['http_code' => 503]));
        $httpResponse = $httpClient->request('POST', 'https://example.com');
        $converter = new ResultConverter();

        try {
            $converter->convert(new RawHttpResult($httpResponse), ['stream' => true]);
            $this->fail('Expected a ServerException to be thrown.');
        } catch (ServerException $e) {
            $this->assertSame(503, $e->getStatusCode());
            $this->assertStringContainsString('Service Unavailable', $e->getMessage());
        }
    }

    public function testThrowsOnUnhandledHttpErrorStatusBeforeStreaming()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(['error' => 'Teapot'], ['http_code' => 418]));
        $httpResponse = $httpClient->request('POST', 'https://example.com');
        $converter = new ResultConverter();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unexpected response code 418');

        $converter->convert(new RawHttpResult($httpResponse), ['stream' => true]);
    }

    public function testThrowsServerExceptionOnOverloadedErrorEventMidStream()
    {
        $converter = new ResultConverter();
        $raw = $this->createRawResult([
            ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']],
        ]);

        $streamResult = $converter->convert($raw, ['stream' => true]);

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage('Overloaded');

        iterator_to_array($streamResult->getContent());
    }

    public function testDoesNotThrowServerExceptionOnClientErrorEventMidStream()
    {
        $converter = new ResultConverter();
        $raw = $this->createRawResult([
            ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'Bad input']],
        ]);

        $streamResult = $converter->convert($raw, ['stream' => true]);

        try {
            iterator_to_array($streamResult->getContent());
            $this->fail('Expected a RuntimeException to be thrown.');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(ServerException::class, $e);
            $this->assertStringContainsString('Bad input', $e->getMessage());
        }
    }

    public function testConvertExposesStopReasonAsFinishReasonMetadata()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'content' => [['type' => 'text', 'text' => 'Truncated']],
            'stop_reason' => 'max_tokens',
        ]));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');

        $result = (new ResultConverter())->convert(new RawHttpResult($httpResponse));

        $finishReason = $result->getMetadata()->get('finish_reason');
        $this->assertInstanceOf(FinishReason::class, $finishReason);
        $this->assertTrue($finishReason->is(FinishReasonCase::LENGTH));
        $this->assertSame('max_tokens', $finishReason->getRaw());
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('provideResponsesTruncatedInsideAToolCall')]
    public function testConvertThrowsWhenTruncatedAtMaxTokensInsideAToolCall(array $body, string $expectedMessage)
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(['stop_reason' => 'max_tokens'] + $body));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');

        $this->expectException(MaxOutputTokensException::class);
        $this->expectExceptionMessage($expectedMessage);

        (new ResultConverter())->convert(new RawHttpResult($httpResponse));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideResponsesTruncatedInsideAToolCall(): iterable
    {
        yield 'tool call' => [
            ['content' => [
                ['type' => 'text', 'text' => 'Saving the note.'],
                ['type' => 'tool_use', 'id' => 'toolu_01ABC123', 'name' => 'save_note', 'input' => ['title' => 'Test']],
            ]],
            'Anthropic truncated the response after reaching the output token limit.',
        ];

        yield 'tool call with output token count' => [
            [
                'content' => [
                    ['type' => 'tool_use', 'id' => 'toolu_01ABC123', 'name' => 'save_note', 'input' => ['title' => 'Test']],
                ],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 4096],
            ],
            'Anthropic truncated the response after reaching the output token limit (4096 output tokens used).',
        ];

        yield 'server tool call' => [
            ['content' => [
                ['type' => 'text', 'text' => 'Creating the file.'],
                ['type' => 'server_tool_use', 'id' => 'srvtoolu_01ABC123', 'name' => 'text_editor_code_execution', 'input' => ['command' => 'create', 'path' => '/tmp/notes.md']],
            ]],
            'Anthropic truncated the response after reaching the output token limit.',
        ];
    }

    public function testConvertThrowsWhenTruncatedAtMaxTokensWhileThinking()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'content' => [['type' => 'thinking', 'thinking' => 'The user asks for', 'signature' => 'sig_abc123']],
            'stop_reason' => 'max_tokens',
            'usage' => ['input_tokens' => 25, 'output_tokens' => 16],
        ]));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');

        $this->expectException(MaxOutputTokensException::class);
        $this->expectExceptionMessage('Anthropic truncated the response after reaching the output token limit (16 output tokens used).');

        (new ResultConverter())->convert(new RawHttpResult($httpResponse));
    }

    public function testConvertKeepsCompleteToolCallWhenTextAfterItIsTruncatedAtMaxTokens()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'content' => [
                ['type' => 'tool_use', 'id' => 'toolu_01ABC123', 'name' => 'save_note', 'input' => ['title' => 'Test']],
                ['type' => 'text', 'text' => 'The note is saved and'],
            ],
            'stop_reason' => 'max_tokens',
        ]));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');

        $result = (new ResultConverter())->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $this->assertInstanceOf(ToolCallResult::class, $result->getContent()[0]);
        $this->assertSame(['title' => 'Test'], $result->getContent()[0]->getContent()[0]->getArguments());
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('provideResponsesTruncatedOutsideOfText')]
    public function testConvertThrowsWhenTruncatedAtMaxTokensOutsideOfText(array $body, string $expectedMessage)
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(['stop_reason' => 'max_tokens'] + $body));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');

        $this->expectException(MaxOutputTokensException::class);
        $this->expectExceptionMessage($expectedMessage);

        (new ResultConverter())->convert(new RawHttpResult($httpResponse));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideResponsesTruncatedOutsideOfText(): iterable
    {
        yield 'no content' => [
            ['content' => [], 'usage' => ['input_tokens' => 10, 'output_tokens' => 1]],
            'Anthropic truncated the response after reaching the output token limit (1 output tokens used).',
        ];

        yield 'missing content' => [
            [],
            'Anthropic truncated the response after reaching the output token limit.',
        ];

        yield 'redacted thinking' => [
            ['content' => [
                ['type' => 'redacted_thinking', 'data' => 'EmwKAhgBEgy3va3pzix'],
            ]],
            'Anthropic truncated the response after reaching the output token limit.',
        ];

        yield 'web search' => [
            ['content' => [
                ['type' => 'server_tool_use', 'id' => 'srvtoolu_01ABC123', 'name' => 'web_search', 'input' => ['query' => 'symfony ai']],
                ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_01ABC123', 'content' => []],
            ]],
            'Anthropic truncated the response after reaching the output token limit.',
        ];

        yield 'thinking and web search' => [
            ['content' => [
                ['type' => 'thinking', 'thinking' => 'I need to look this up.', 'signature' => 'sig_abc123'],
                ['type' => 'server_tool_use', 'id' => 'srvtoolu_01ABC123', 'name' => 'web_search', 'input' => ['query' => 'symfony ai']],
                ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_01ABC123', 'content' => []],
            ]],
            'Anthropic truncated the response after reaching the output token limit.',
        ];

        yield 'bash code execution' => [
            ['content' => [
                ['type' => 'server_tool_use', 'id' => 'srvtoolu_01ABC123', 'name' => 'bash_code_execution', 'input' => ['command' => 'ls']],
                ['type' => 'bash_code_execution_tool_result', 'tool_use_id' => 'srvtoolu_01ABC123', 'content' => ['return_code' => 0, 'stdout' => 'notes.md']],
            ]],
            'Anthropic truncated the response after reaching the output token limit.',
        ];

        yield 'text editor code execution' => [
            ['content' => [
                ['type' => 'server_tool_use', 'id' => 'srvtoolu_01ABC123', 'name' => 'text_editor_code_execution', 'input' => ['command' => 'create', 'path' => '/tmp/notes.md', 'file_text' => '# Notes']],
                ['type' => 'text_editor_code_execution_tool_result', 'tool_use_id' => 'srvtoolu_01ABC123', 'content' => ['type' => 'text_editor_code_execution_create_result', 'is_file_update' => false]],
            ]],
            'Anthropic truncated the response after reaching the output token limit.',
        ];

        yield 'text and web search' => [
            ['content' => [
                ['type' => 'text', 'text' => 'Let me search.'],
                ['type' => 'server_tool_use', 'id' => 'srvtoolu_01ABC123', 'name' => 'web_search', 'input' => ['query' => 'symfony ai']],
                ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_01ABC123', 'content' => []],
            ]],
            'Anthropic truncated the response after reaching the output token limit.',
        ];

        yield 'text, web search and thinking' => [
            ['content' => [
                ['type' => 'text', 'text' => 'Let me search.'],
                ['type' => 'server_tool_use', 'id' => 'srvtoolu_01ABC123', 'name' => 'web_search', 'input' => ['query' => 'symfony ai']],
                ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_01ABC123', 'content' => []],
                ['type' => 'thinking', 'thinking' => 'The results mention', 'signature' => 'sig_abc123'],
            ]],
            'Anthropic truncated the response after reaching the output token limit.',
        ];
    }

    public function testConvertKeepsPartialTextWhenTruncatedAtMaxTokensAfterThinking()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'content' => [
                ['type' => 'thinking', 'thinking' => 'The user asks for the time.', 'signature' => 'sig_abc123'],
                ['type' => 'text', 'text' => 'It is'],
            ],
            'stop_reason' => 'max_tokens',
        ]));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');

        $result = (new ResultConverter())->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $this->assertInstanceOf(TextResult::class, $result->getContent()[1]);
        $this->assertSame('It is', $result->getContent()[1]->getContent());
        $this->assertTrue($result->getMetadata()->get('finish_reason')->is(FinishReasonCase::LENGTH));
    }

    public function testConvertWithoutStopReasonOmitsFinishReasonMetadata()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'content' => [['type' => 'text', 'text' => 'Hello']],
        ]));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');

        $result = (new ResultConverter())->convert(new RawHttpResult($httpResponse));

        $this->assertFalse($result->getMetadata()->has('finish_reason'));
    }

    public function testStreamingExposesStopReasonAsFinishReasonMetadata()
    {
        $events = [
            ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 3]]],
            ['type' => 'content_block_delta', 'delta' => ['text' => 'Hello']],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ];

        $streamResult = (new ResultConverter())->convert($this->createRawResult($events), ['stream' => true]);

        $chunks = iterator_to_array($streamResult->getContent());
        $metadataDelta = $chunks[\count($chunks) - 1];

        $this->assertInstanceOf(MetadataDelta::class, $metadataDelta);
        $this->assertSame('finish_reason', $metadataDelta->getKey());
        $this->assertTrue($metadataDelta->getValue()->is(FinishReasonCase::STOP));
        $this->assertSame('end_turn', $metadataDelta->getValue()->getRaw());
    }

    public function testConvertServerToolUseWebSearchAloneIntoWebSearchResult()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'content' => [
                [
                    'type' => 'server_tool_use',
                    'id' => 'srvtoolu_01WYG3ziw53XMcoyKL4XcZmE',
                    'name' => 'web_search',
                    'input' => ['query' => 'claude shannon birth date'],
                ],
            ],
        ]));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');

        $result = (new ResultConverter())->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(WebSearchResult::class, $result);
        $this->assertSame('claude shannon birth date', $result->getQuery());
        $this->assertSame('srvtoolu_01WYG3ziw53XMcoyKL4XcZmE', $result->getId());
        $this->assertNull($result->getStatus());
    }

    public function testConvertWebSearchCallAndSuccessResultMergeIntoOneWebSearchResult()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'content' => [
                [
                    'type' => 'server_tool_use',
                    'id' => 'srvtoolu_01WYG3ziw53XMcoyKL4XcZmE',
                    'name' => 'web_search',
                    'input' => ['query' => 'claude shannon birth date'],
                ],
                [
                    'type' => 'web_search_tool_result',
                    'tool_use_id' => 'srvtoolu_01WYG3ziw53XMcoyKL4XcZmE',
                    'content' => [
                        [
                            'type' => 'web_search_result',
                            'url' => 'https://en.wikipedia.org/wiki/Claude_Shannon',
                            'title' => 'Claude Shannon - Wikipedia',
                            'encrypted_content' => 'EqgfCioIARgBIiQ3YTAwMjY1Mi1mZjM5LTQ1NGUtODgxNC1kNjNjNTk1ZWI3Y...',
                            'page_age' => 'April 30, 2025',
                        ],
                    ],
                ],
            ],
        ]));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');

        $result = (new ResultConverter())->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(WebSearchResult::class, $result);
        $this->assertSame('claude shannon birth date', $result->getQuery());
        $this->assertSame('srvtoolu_01WYG3ziw53XMcoyKL4XcZmE', $result->getId());
        $this->assertSame('completed', $result->getStatus());
    }

    public function testConvertWebSearchCallAndErrorResultMergeIntoOneWebSearchResult()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'content' => [
                [
                    'type' => 'server_tool_use',
                    'id' => 'srvtoolu_a93jad',
                    'name' => 'web_search',
                    'input' => ['query' => 'claude shannon birth date'],
                ],
                [
                    'type' => 'web_search_tool_result',
                    'tool_use_id' => 'srvtoolu_a93jad',
                    'content' => [
                        'type' => 'web_search_tool_result_error',
                        'error_code' => 'max_uses_exceeded',
                    ],
                ],
            ],
        ]));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');

        $result = (new ResultConverter())->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(WebSearchResult::class, $result);
        $this->assertSame('claude shannon birth date', $result->getQuery());
        $this->assertSame('srvtoolu_a93jad', $result->getId());
        $this->assertSame('max_uses_exceeded', $result->getStatus());
    }

    public function testConvertOrphanWebSearchToolResultIntoWebSearchResultWithoutQuery()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'content' => [
                [
                    'type' => 'web_search_tool_result',
                    'tool_use_id' => 'srvtoolu_a93jad',
                    'content' => [
                        'type' => 'web_search_tool_result_error',
                        'error_code' => 'max_uses_exceeded',
                    ],
                ],
            ],
        ]));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');

        $result = (new ResultConverter())->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(WebSearchResult::class, $result);
        $this->assertNull($result->getQuery());
        $this->assertSame('srvtoolu_a93jad', $result->getId());
        $this->assertSame('max_uses_exceeded', $result->getStatus());
    }

    public function testConvertResponseWithOnlyWebSearchBlocksDoesNotThrow()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'content' => [
                [
                    'type' => 'server_tool_use',
                    'id' => 'srvtoolu_01WYG3ziw53XMcoyKL4XcZmE',
                    'name' => 'web_search',
                    'input' => ['query' => 'claude shannon birth date'],
                ],
                [
                    'type' => 'web_search_tool_result',
                    'tool_use_id' => 'srvtoolu_01WYG3ziw53XMcoyKL4XcZmE',
                    'content' => [
                        [
                            'type' => 'web_search_result',
                            'url' => 'https://en.wikipedia.org/wiki/Claude_Shannon',
                            'title' => 'Claude Shannon - Wikipedia',
                            'encrypted_content' => 'EqgfCioIARgBIiQ3YTAwMjY1Mi1mZjM5LTQ1NGUtODgxNC1kNjNjNTk1ZWI3Y...',
                            'page_age' => 'April 30, 2025',
                        ],
                    ],
                ],
            ],
        ]));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');

        $result = (new ResultConverter())->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(WebSearchResult::class, $result);
        $this->assertSame('completed', $result->getStatus());
    }

    public function testConvertTwoDistinctWebSearchesYieldTwoWebSearchResults()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'content' => [
                [
                    'type' => 'server_tool_use',
                    'id' => 'srvtoolu_first',
                    'name' => 'web_search',
                    'input' => ['query' => 'claude shannon birth date'],
                ],
                [
                    'type' => 'web_search_tool_result',
                    'tool_use_id' => 'srvtoolu_first',
                    'content' => [
                        [
                            'type' => 'web_search_result',
                            'url' => 'https://en.wikipedia.org/wiki/Claude_Shannon',
                            'title' => 'Claude Shannon - Wikipedia',
                        ],
                    ],
                ],
                [
                    'type' => 'server_tool_use',
                    'id' => 'srvtoolu_second',
                    'name' => 'web_search',
                    'input' => ['query' => 'alan turing birth date'],
                ],
                [
                    'type' => 'web_search_tool_result',
                    'tool_use_id' => 'srvtoolu_second',
                    'content' => [
                        [
                            'type' => 'web_search_result',
                            'url' => 'https://en.wikipedia.org/wiki/Alan_Turing',
                            'title' => 'Alan Turing - Wikipedia',
                        ],
                    ],
                ],
            ],
        ]));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');

        $result = (new ResultConverter())->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();
        $this->assertCount(2, $parts);

        $this->assertInstanceOf(WebSearchResult::class, $parts[0]);
        $this->assertSame('claude shannon birth date', $parts[0]->getQuery());
        $this->assertSame('srvtoolu_first', $parts[0]->getId());
        $this->assertSame('completed', $parts[0]->getStatus());

        $this->assertInstanceOf(WebSearchResult::class, $parts[1]);
        $this->assertSame('alan turing birth date', $parts[1]->getQuery());
        $this->assertSame('srvtoolu_second', $parts[1]->getId());
        $this->assertSame('completed', $parts[1]->getStatus());
    }

    public function testStreamedWebSearchMergesCallAndResultIntoOneDelta()
    {
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $deltas = $this->webSearchDeltas(new InMemoryRawResult([], [
            ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => [
                'type' => 'server_tool_use',
                'id' => 'srvtoolu_1',
                'name' => 'web_search',
                'input' => [],
            ]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"query":"Symfony AI"}']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => [
                'type' => 'web_search_tool_result',
                'tool_use_id' => 'srvtoolu_1',
                'content' => [['type' => 'web_search_result', 'url' => 'https://symfony.com/ai']],
            ]],
            ['type' => 'content_block_stop', 'index' => 1],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn']],
            ['type' => 'message_stop'],
        ], $httpResponse));

        // The pair is one search, as it is for a buffered response.
        $this->assertCount(1, $deltas);
        $this->assertSame('Symfony AI', $deltas[0]->getQuery());
        $this->assertSame('srvtoolu_1', $deltas[0]->getId());
        $this->assertSame('completed', $deltas[0]->getStatus());
        $this->assertSame(['Symfony AI'], $deltas[0]->getQueries());
    }

    public function testStreamedWebSearchReportsErrorCodeAsStatus()
    {
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $deltas = $this->webSearchDeltas(new InMemoryRawResult([], [
            ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => [
                'type' => 'server_tool_use',
                'id' => 'srvtoolu_1',
                'name' => 'web_search',
                'input' => ['query' => 'Symfony AI'],
            ]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => [
                'type' => 'web_search_tool_result',
                'tool_use_id' => 'srvtoolu_1',
                'content' => ['type' => 'web_search_tool_result_error', 'error_code' => 'max_uses_exceeded'],
            ]],
            ['type' => 'content_block_stop', 'index' => 1],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn']],
            ['type' => 'message_stop'],
        ], $httpResponse));

        $this->assertCount(1, $deltas);
        $this->assertSame('max_uses_exceeded', $deltas[0]->getStatus());
    }

    public function testStreamedDistinctWebSearchesYieldOneDeltaEach()
    {
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $deltas = $this->webSearchDeltas(new InMemoryRawResult([], [
            ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => [
                'type' => 'server_tool_use',
                'id' => 'srvtoolu_1',
                'name' => 'web_search',
                'input' => ['query' => 'first'],
            ]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => [
                'type' => 'web_search_tool_result',
                'tool_use_id' => 'srvtoolu_1',
                'content' => [],
            ]],
            ['type' => 'content_block_stop', 'index' => 1],
            ['type' => 'content_block_start', 'index' => 2, 'content_block' => [
                'type' => 'server_tool_use',
                'id' => 'srvtoolu_2',
                'name' => 'web_search',
                'input' => ['query' => 'second'],
            ]],
            ['type' => 'content_block_stop', 'index' => 2],
            ['type' => 'content_block_start', 'index' => 3, 'content_block' => [
                'type' => 'web_search_tool_result',
                'tool_use_id' => 'srvtoolu_2',
                'content' => [],
            ]],
            ['type' => 'content_block_stop', 'index' => 3],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn']],
            ['type' => 'message_stop'],
        ], $httpResponse));

        $this->assertCount(2, $deltas);
        $this->assertSame(['first', 'second'], [$deltas[0]->getQuery(), $deltas[1]->getQuery()]);
        $this->assertSame(['srvtoolu_1', 'srvtoolu_2'], [$deltas[0]->getId(), $deltas[1]->getId()]);
    }

    public function testStreamedWebSearchWithoutResultBlockStillYieldsTheCall()
    {
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        // Anthropic stops the turn on `pause_turn` after the call block; the result arrives
        // only once the turn is continued.
        $deltas = $this->webSearchDeltas(new InMemoryRawResult([], [
            ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => [
                'type' => 'server_tool_use',
                'id' => 'srvtoolu_1',
                'name' => 'web_search',
                'input' => ['query' => 'Symfony AI'],
            ]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'pause_turn']],
            ['type' => 'message_stop'],
        ], $httpResponse));

        $this->assertCount(1, $deltas);
        $this->assertSame('Symfony AI', $deltas[0]->getQuery());
        $this->assertNull($deltas[0]->getStatus());
    }

    public function testConvertWebSearchMergedWithTextBlockKeepsWireOrder()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'content' => [
                [
                    'type' => 'server_tool_use',
                    'id' => 'srvtoolu_01WYG3ziw53XMcoyKL4XcZmE',
                    'name' => 'web_search',
                    'input' => ['query' => 'claude shannon birth date'],
                ],
                [
                    'type' => 'web_search_tool_result',
                    'tool_use_id' => 'srvtoolu_01WYG3ziw53XMcoyKL4XcZmE',
                    'content' => [
                        [
                            'type' => 'web_search_result',
                            'url' => 'https://en.wikipedia.org/wiki/Claude_Shannon',
                            'title' => 'Claude Shannon - Wikipedia',
                        ],
                    ],
                ],
                [
                    'type' => 'text',
                    'text' => 'Claude Shannon was born on April 30, 1916.',
                ],
            ],
        ]));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');

        $result = (new ResultConverter())->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();
        $this->assertCount(2, $parts);

        $this->assertInstanceOf(WebSearchResult::class, $parts[0]);
        $this->assertSame('claude shannon birth date', $parts[0]->getQuery());
        $this->assertSame('srvtoolu_01WYG3ziw53XMcoyKL4XcZmE', $parts[0]->getId());
        $this->assertSame('completed', $parts[0]->getStatus());

        $this->assertInstanceOf(TextResult::class, $parts[1]);
        $this->assertSame('Claude Shannon was born on April 30, 1916.', $parts[1]->getContent());
    }

    /**
     * @return list<WebSearchResult>
     */
    private function webSearchDeltas(InMemoryRawResult $raw): array
    {
        $searches = [];
        foreach ((new ResultConverter())->convert($raw, ['stream' => true])->getContent() as $delta) {
            if ($delta instanceof WebSearchComplete) {
                $searches[] = $delta->getWebSearch();
            }
        }

        return $searches;
    }

    /**
     * @param array<array<string, mixed>> $events
     */
    private function createRawResult(array $events): RawResultInterface
    {
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        return new class($httpResponse, $events) implements RawResultInterface {
            /**
             * @param array<array<string, mixed>> $events
             */
            public function __construct(
                private readonly ResponseInterface $response,
                private readonly array $events,
            ) {
            }

            public function getData(): array
            {
                return [];
            }

            public function getDataStream(): iterable
            {
                foreach ($this->events as $event) {
                    yield $event;
                }
            }

            public function getObject(): object
            {
                return $this->response;
            }
        };
    }
}
