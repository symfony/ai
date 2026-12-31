<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cohere\Tests\Llm;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Cohere\Cohere;
use Symfony\AI\Platform\Bridge\Cohere\Llm\ResultConverter;
use Symfony\AI\Platform\Exception\ExceedContextSizeException;
use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\AI\Platform\Exception\MalformedToolCallException;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\FinishReason\FinishReasonCase;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\Result\Stream\Delta\ToolInputDelta;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class ResultConverterTest extends TestCase
{
    public function testItSupportsCohereModel()
    {
        $converter = new ResultConverter();

        $this->assertTrue($converter->supports(new Cohere('command-a-03-2025')));
    }

    public function testItThrowsExceptionOnNon200StatusCode()
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(500);
        $response->method('getContent')->willReturn('Internal Server Error');

        $converter = new ResultConverter();

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage('Server error (HTTP 500');

        $converter->convert(new RawHttpResult($response));
    }

    public function testItThrowsExceedContextSizeExceptionOnContextOverflow()
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(400);
        $response->method('getContent')->willReturn(json_encode([
            'message' => 'too many tokens: size limit exceeded by 213302 tokens. Try using shorter or fewer inputs. The limit for this model is 288000 tokens.',
        ]));

        $converter = new ResultConverter();

        $this->expectException(ExceedContextSizeException::class);
        $this->expectExceptionMessage('too many tokens');

        $converter->convert(new RawHttpResult($response));
    }

    public function testItConvertsCompleteResponseToTextResult()
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('toArray')->willReturn([
            'finish_reason' => 'COMPLETE',
            'message' => [
                'content' => [
                    ['type' => 'text', 'text' => 'Hello, world!'],
                ],
            ],
        ]);

        $converter = new ResultConverter();
        $result = $converter->convert(new RawHttpResult($response));

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertSame('Hello, world!', $result->getContent());
    }

    #[DataProvider('provideTextFinishReasons')]
    public function testItConvertsAnIncompleteResponseToTextResult(string $finishReason, FinishReasonCase $expected)
    {
        $result = $this->convertBody([
            'finish_reason' => $finishReason,
            'message' => [
                'content' => [
                    ['type' => 'thinking', 'thinking' => 'Let me think.'],
                    ['type' => 'text', 'text' => 'Hello, '],
                    ['type' => 'text', 'text' => 'wor'],
                ],
            ],
        ]);

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertSame('Hello, wor', $result->getContent());
        $this->assertTrue($result->getMetadata()->get('finish_reason')->is($expected));
    }

    /**
     * @return iterable<string, array{string, FinishReasonCase}>
     */
    public static function provideTextFinishReasons(): iterable
    {
        yield 'max tokens' => ['MAX_TOKENS', FinishReasonCase::LENGTH];
        yield 'stop sequence' => ['STOP_SEQUENCE', FinishReasonCase::STOP_SEQUENCE];
    }

    public function testPreservesCompletedTextWithoutAType()
    {
        $result = $this->convertBody([
            'finish_reason' => 'COMPLETE',
            'message' => ['content' => [['text' => 'Complete answer']]],
        ]);

        $this->assertSame('Complete answer', $result->getContent());
    }

    public function testItReturnsTheTextOfACompletedResponseThatStartsWithThinking()
    {
        $result = $this->convertBody([
            'finish_reason' => 'COMPLETE',
            'message' => [
                'content' => [
                    ['type' => 'thinking', 'thinking' => 'Let me think.'],
                    ['type' => 'text', 'text' => 'The answer to 2 + 2 is 4.'],
                ],
            ],
        ]);

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertSame('The answer to 2 + 2 is 4.', $result->getContent());
        $this->assertTrue($result->getMetadata()->get('finish_reason')->is(FinishReasonCase::STOP));
    }

    public function testItThrowsWhenMaxTokensReturnsAnEmptyTextBlock()
    {
        $this->expectException(MaxOutputTokensException::class);

        $this->convertBody([
            'finish_reason' => 'MAX_TOKENS',
            'message' => ['content' => [['type' => 'text', 'text' => '']]],
        ]);
    }

    public function testItThrowsWhenMaxTokensCutsAToolCall()
    {
        $this->expectException(MaxOutputTokensException::class);

        $this->convertBody([
            'finish_reason' => 'MAX_TOKENS',
            'message' => [
                'tool_calls' => [
                    ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'get_time', 'arguments' => '{"tz":']],
                ],
            ],
        ]);
    }

    public function testItThrowsWhenMaxTokensCutsTheResponseBeforeAnyText()
    {
        $this->expectException(MaxOutputTokensException::class);

        $this->convertBody([
            'finish_reason' => 'MAX_TOKENS',
            'message' => [
                'content' => [
                    ['type' => 'thinking', 'thinking' => 'Let me think.'],
                ],
            ],
        ]);
    }

    public function testItConvertsToolCallResponseToToolCallResult()
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('toArray')->willReturn([
            'finish_reason' => 'TOOL_CALL',
            'message' => [
                'tool_calls' => [
                    [
                        'id' => 'call_123',
                        'function' => [
                            'name' => 'get_weather',
                            'arguments' => '{"city":"Paris"}',
                        ],
                    ],
                ],
            ],
        ]);

        $converter = new ResultConverter();
        $result = $converter->convert(new RawHttpResult($response));

        $this->assertInstanceOf(ToolCallResult::class, $result);
        $toolCalls = $result->getContent();
        $this->assertCount(1, $toolCalls);
        $this->assertInstanceOf(ToolCall::class, $toolCalls[0]);
        $this->assertSame('call_123', $toolCalls[0]->getId());
        $this->assertSame('get_weather', $toolCalls[0]->getName());
        $this->assertSame(['city' => 'Paris'], $toolCalls[0]->getArguments());
    }

    public function testItThrowsClearExceptionForMalformedToolCallArguments()
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('toArray')->willReturn([
            'finish_reason' => 'TOOL_CALL',
            'message' => [
                'tool_calls' => [
                    [
                        'id' => 'call_123',
                        'function' => [
                            'name' => 'get_weather',
                            'arguments' => '{"city":Berlin}',
                        ],
                    ],
                ],
            ],
        ]);

        $converter = new ResultConverter();

        $this->expectException(MalformedToolCallException::class);
        $this->expectExceptionMessage('Cohere returned malformed JSON arguments for the "get_weather" tool: "Syntax error');

        $converter->convert(new RawHttpResult($response));
    }

    public function testItThrowsExceptionOnUnsupportedFinishReason()
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('toArray')->willReturn([
            'finish_reason' => 'UNKNOWN',
            'message' => [],
        ]);

        $converter = new ResultConverter();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported finish reason "UNKNOWN".');

        $converter->convert(new RawHttpResult($response));
    }

    public function testItConvertsStreamWithTextContent()
    {
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $converter = new ResultConverter();
        $result = $converter->convert(
            new InMemoryRawResult([], [
                ['type' => 'content-delta', 'delta' => ['message' => ['content' => ['text' => 'Hello']]]],
                ['type' => 'content-delta', 'delta' => ['message' => ['content' => ['text' => ', world!']]]],
                ['type' => 'message-end', 'delta' => []],
            ], $httpResponse),
            ['stream' => true],
        );

        $chunks = iterator_to_array($result->getContent(), false);
        $this->assertCount(2, $chunks);
        $this->assertInstanceOf(TextDelta::class, $chunks[0]);
        $this->assertInstanceOf(TextDelta::class, $chunks[1]);
        $this->assertSame('Hello', $chunks[0]->getText());
        $this->assertSame(', world!', $chunks[1]->getText());
    }

    public function testItConvertsStreamWithToolCalls()
    {
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $converter = new ResultConverter();
        $result = $converter->convert(
            new InMemoryRawResult([], [
                ['type' => 'tool-call-start', 'delta' => ['message' => ['tool_calls' => ['id' => 'call_1', 'function' => ['name' => 'get_time', 'arguments' => '']]]]],
                ['type' => 'tool-call-delta', 'delta' => ['message' => ['tool_calls' => ['function' => ['arguments' => '{"tz":']]]]],
                ['type' => 'tool-call-delta', 'delta' => ['message' => ['tool_calls' => ['function' => ['arguments' => '"UTC"}']]]]],
                ['type' => 'message-end', 'delta' => []],
            ], $httpResponse),
            ['stream' => true],
        );

        $chunks = iterator_to_array($result->getContent(), false);
        $this->assertCount(4, $chunks);

        $this->assertInstanceOf(ToolCallStart::class, $chunks[0]);
        $this->assertSame('call_1', $chunks[0]->getId());
        $this->assertSame('get_time', $chunks[0]->getName());

        $this->assertInstanceOf(ToolInputDelta::class, $chunks[1]);
        $this->assertSame('call_1', $chunks[1]->getId());
        $this->assertSame('get_time', $chunks[1]->getName());
        $this->assertSame('{"tz":', $chunks[1]->getPartialJson());

        $this->assertInstanceOf(ToolInputDelta::class, $chunks[2]);
        $this->assertSame('"UTC"}', $chunks[2]->getPartialJson());

        $this->assertInstanceOf(ToolCallComplete::class, $chunks[3]);
        $toolCalls = $chunks[3]->getToolCalls();
        $this->assertSame('call_1', $toolCalls[0]->getId());
        $this->assertSame('get_time', $toolCalls[0]->getName());
        $this->assertSame(['tz' => 'UTC'], $toolCalls[0]->getArguments());
    }

    public function testItConvertsToolCallWithEmptyArguments()
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('toArray')->willReturn([
            'finish_reason' => 'TOOL_CALL',
            'message' => [
                'tool_calls' => [
                    [
                        'id' => 'call_456',
                        'function' => [
                            'name' => 'get_time',
                            'arguments' => '',
                        ],
                    ],
                ],
            ],
        ]);

        $converter = new ResultConverter();
        $result = $converter->convert(new RawHttpResult($response));

        $this->assertInstanceOf(ToolCallResult::class, $result);
        $toolCalls = $result->getContent();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('call_456', $toolCalls[0]->getId());
        $this->assertSame('get_time', $toolCalls[0]->getName());
        $this->assertSame([], $toolCalls[0]->getArguments());
    }

    public function testItConvertsStreamWithToolCallsWithEmptyArguments()
    {
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $converter = new ResultConverter();
        $result = $converter->convert(
            new InMemoryRawResult([], [
                ['type' => 'tool-call-start', 'delta' => ['message' => ['tool_calls' => ['id' => 'call_1', 'function' => ['name' => 'get_time', 'arguments' => '']]]]],
                ['type' => 'message-end', 'delta' => []],
            ], $httpResponse),
            ['stream' => true],
        );

        $chunks = iterator_to_array($result->getContent(), false);
        $this->assertCount(2, $chunks);
        $this->assertInstanceOf(ToolCallStart::class, $chunks[0]);
        $this->assertSame('call_1', $chunks[0]->getId());
        $this->assertInstanceOf(ToolCallComplete::class, $chunks[1]);
        $toolCalls = $chunks[1]->getToolCalls();
        $this->assertSame('call_1', $toolCalls[0]->getId());
        $this->assertSame('get_time', $toolCalls[0]->getName());
        $this->assertSame([], $toolCalls[0]->getArguments());
    }

    public function testItDoesNotAnnounceStreamedToolCallWithoutId()
    {
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $converter = new ResultConverter();
        $result = $converter->convert(
            new InMemoryRawResult([], [
                ['type' => 'tool-call-start', 'delta' => ['message' => ['tool_calls' => ['function' => ['name' => 'get_time', 'arguments' => '']]]]],
                ['type' => 'tool-call-delta', 'delta' => ['message' => ['tool_calls' => ['function' => ['arguments' => '{"tz":']]]]],
                ['type' => 'tool-call-delta', 'delta' => ['message' => ['tool_calls' => ['function' => ['arguments' => '"UTC"}']]]]],
                ['type' => 'message-end', 'delta' => []],
            ], $httpResponse),
            ['stream' => true],
        );

        $chunks = iterator_to_array($result->getContent(), false);
        $this->assertCount(1, $chunks);

        $this->assertInstanceOf(ToolCallComplete::class, $chunks[0]);
        $toolCalls = $chunks[0]->getToolCalls();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('', $toolCalls[0]->getId());
        $this->assertSame('get_time', $toolCalls[0]->getName());
        $this->assertSame(['tz' => 'UTC'], $toolCalls[0]->getArguments());
    }

    public function testItSkipsToolInputDeltaWithoutPartialJson()
    {
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $converter = new ResultConverter();
        $result = $converter->convert(
            new InMemoryRawResult([], [
                ['type' => 'tool-call-start', 'delta' => ['message' => ['tool_calls' => ['id' => 'call_1', 'function' => ['name' => 'get_time', 'arguments' => '']]]]],
                ['type' => 'tool-call-delta', 'delta' => ['message' => ['tool_calls' => ['function' => []]]]],
                ['type' => 'tool-call-delta', 'delta' => ['message' => ['tool_calls' => ['function' => ['arguments' => '{"tz":"UTC"}']]]]],
                ['type' => 'message-end', 'delta' => []],
            ], $httpResponse),
            ['stream' => true],
        );

        $chunks = iterator_to_array($result->getContent(), false);
        $this->assertCount(3, $chunks);

        $this->assertInstanceOf(ToolCallStart::class, $chunks[0]);
        $this->assertSame('call_1', $chunks[0]->getId());

        $this->assertInstanceOf(ToolInputDelta::class, $chunks[1]);
        $this->assertSame('{"tz":"UTC"}', $chunks[1]->getPartialJson());

        $this->assertInstanceOf(ToolCallComplete::class, $chunks[2]);
        $toolCalls = $chunks[2]->getToolCalls();
        $this->assertSame(['tz' => 'UTC'], $toolCalls[0]->getArguments());
    }

    public function testItThrowsIncompleteStreamWhenMessageEndIsMissing()
    {
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $converter = new ResultConverter();
        $result = $converter->convert(
            new InMemoryRawResult([], [
                ['type' => 'content-delta', 'delta' => ['message' => ['content' => ['text' => 'Hello']]]],
                // stream cut off: no message-end event
            ], $httpResponse),
            ['stream' => true],
        );

        $this->expectException(IncompleteStreamException::class);
        $this->expectExceptionMessage('Cohere stream ended before message-end.');

        iterator_to_array($result->getContent());
    }

    public function testItThrowsOnMessageEndError()
    {
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $converter = new ResultConverter();
        $result = $converter->convert(
            new InMemoryRawResult([], [
                ['type' => 'content-delta', 'delta' => ['message' => ['content' => ['text' => 'Hello']]]],
                ['type' => 'message-end', 'delta' => ['finish_reason' => 'ERROR', 'error' => 'Something went wrong']],
            ], $httpResponse),
            ['stream' => true],
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cohere stream error: "Something went wrong".');

        iterator_to_array($result->getContent());
    }

    public function testItThrowsOnStructuredMessageEndError()
    {
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $converter = new ResultConverter();
        $result = $converter->convert(
            new InMemoryRawResult([], [
                ['type' => 'content-delta', 'delta' => ['message' => ['content' => ['text' => 'Hello']]]],
                ['type' => 'message-end', 'delta' => ['finish_reason' => 'ERROR', 'error' => ['message' => 'Something went wrong']]],
            ], $httpResponse),
            ['stream' => true],
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cohere stream error: "Something went wrong".');

        iterator_to_array($result->getContent());
    }

    public function testItDoesNotThrowOnEmptyStream()
    {
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $converter = new ResultConverter();
        $result = $converter->convert(
            new InMemoryRawResult([], [], $httpResponse),
            ['stream' => true],
        );

        $this->assertSame([], iterator_to_array($result->getContent()));
    }

    public function testGetTokenUsageExtractor()
    {
        $converter = new ResultConverter();

        $this->assertNotNull($converter->getTokenUsageExtractor());
    }

    public function testThrowsServerExceptionOnServerErrorStatusBeforeStreaming()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(500);
        $httpResponse->method('getContent')->willReturn('Service Unavailable');

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage('Server error (HTTP 500');

        $converter->convert(new RawHttpResult($httpResponse), ['stream' => true]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function convertBody(array $body): ResultInterface
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('toArray')->willReturn($body);

        return (new ResultConverter())->convert(new RawHttpResult($response));
    }
}
