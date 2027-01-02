<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Ollama\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Ollama\Decision;
use Symfony\AI\Platform\Bridge\Ollama\Ollama;
use Symfony\AI\Platform\Bridge\Ollama\OllamaResultConverter;
use Symfony\AI\Platform\Bridge\Ollama\TextToSpeech;
use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\FinishReason\FinishReasonCase;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\Stream\Delta\MetadataDelta;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class OllamaResultConverterTest extends TestCase
{
    public function testSupportsLlamaModel()
    {
        $converter = new OllamaResultConverter();

        $this->assertTrue($converter->supports(new Ollama('llama3.2')));
        $this->assertFalse($converter->supports(new Model('any-model')));
    }

    public function testDoesNotSupportDecisionModels()
    {
        $this->assertFalse((new OllamaResultConverter())->supports(new Decision('nimble')));
    }

    public function testDoesNotSupportTextToSpeechModels()
    {
        $this->assertFalse((new OllamaResultConverter())->supports(new TextToSpeech('phonon')));
    }

    public function testConvertTextResponse()
    {
        $converter = new OllamaResultConverter();
        $rawResult = new InMemoryRawResult([
            'message' => [
                'content' => 'Hello world',
            ],
        ]);

        $result = $converter->convert($rawResult);

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertSame('Hello world', $result->getContent());
    }

    public function testConvertToolCallResponse()
    {
        $converter = new OllamaResultConverter();
        $rawResult = new InMemoryRawResult([
            'message' => [
                'content' => 'This content will be ignored because tool_calls are present',
                'tool_calls' => [
                    [
                        'function' => [
                            'name' => 'test_function',
                            'arguments' => ['arg1' => 'value1'],
                        ],
                    ],
                ],
            ],
        ]);

        $result = $converter->convert($rawResult);

        $this->assertInstanceOf(ToolCallResult::class, $result);
        $toolCalls = $result->getContent();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('0', $toolCalls[0]->getId()); // falls back to the position without an id
        $this->assertSame('test_function', $toolCalls[0]->getName());
        $this->assertSame(['arg1' => 'value1'], $toolCalls[0]->getArguments());
    }

    public function testConvertMultipleToolCallsResponse()
    {
        $converter = new OllamaResultConverter();
        $rawResult = new InMemoryRawResult([
            'message' => [
                'content' => 'This content will be ignored because tool_calls are present',
                'tool_calls' => [
                    [
                        'function' => [
                            'name' => 'function1',
                            'arguments' => ['param1' => 'value1'],
                        ],
                    ],
                    [
                        'function' => [
                            'name' => 'function2',
                            'arguments' => ['param2' => 'value2'],
                        ],
                    ],
                ],
            ],
        ]);

        $result = $converter->convert($rawResult);

        $this->assertInstanceOf(ToolCallResult::class, $result);
        $toolCalls = $result->getContent();
        $this->assertCount(2, $toolCalls);

        $this->assertSame('0', $toolCalls[0]->getId());
        $this->assertSame('function1', $toolCalls[0]->getName());
        $this->assertSame(['param1' => 'value1'], $toolCalls[0]->getArguments());

        $this->assertSame('1', $toolCalls[1]->getId());
        $this->assertSame('function2', $toolCalls[1]->getName());
        $this->assertSame(['param2' => 'value2'], $toolCalls[1]->getArguments());
    }

    public function testThrowsExceptionWhenNoMessage()
    {
        $converter = new OllamaResultConverter();
        $rawResult = new InMemoryRawResult([]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Response does not contain message');

        $converter->convert($rawResult);
    }

    public function testThrowsExceptionWhenNoContent()
    {
        $converter = new OllamaResultConverter();
        $rawResult = new InMemoryRawResult([
            'message' => [],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Message does not contain content');

        $converter->convert($rawResult);
    }

    public function testItThrowsServerExceptionOnServerError()
    {
        $response = (new MockHttpClient(new MockResponse('{"error":"Service unavailable."}', ['http_code' => 503])))->request('POST', 'http://localhost:11434/api/embed');

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage('Server error (HTTP 503). HTTP 503 returned for "http://localhost:11434/api/embed": Service unavailable.');

        (new OllamaResultConverter())->convert(new RawHttpResult($response));
    }

    public function testItThrowsModelNotFoundExceptionOnNotFound()
    {
        $response = (new MockHttpClient(new MockResponse('{"error":"model \"foo\" not found, try pulling it first"}', ['http_code' => 404])))->request('POST', 'http://localhost:11434/api/embed');

        $this->expectException(ModelNotFoundException::class);
        $this->expectExceptionMessage('model "foo" not found, try pulling it first');

        (new OllamaResultConverter())->convert(new RawHttpResult($response));
    }

    public function testItConvertsAResponseToAVectorResult()
    {
        $result = $this->createStub(ResponseInterface::class);
        $result
            ->method('toArray')
            ->willReturn([
                'model' => 'all-minilm',
                'embeddings' => [
                    [0.3, 0.4, 0.4],
                    [0.0, 0.0, 0.2],
                ],
                'total_duration' => 14143917,
                'load_duration' => 1019500,
                'prompt_eval_count' => 8,
            ]);

        $vectorResult = (new OllamaResultConverter())->convert(new RawHttpResult($result));
        $convertedContent = $vectorResult->getContent();

        $this->assertCount(2, $convertedContent);

        $this->assertSame([0.3, 0.4, 0.4], $convertedContent[0]->getData());
        $this->assertSame([0.0, 0.0, 0.2], $convertedContent[1]->getData());
    }

    public function testConvertStreamingResponse()
    {
        $converter = new OllamaResultConverter();
        $rawResult = new InMemoryRawResult([], $this->generateConvertStreamingStream());

        $result = $converter->convert($rawResult, ['stream' => true]);

        $this->assertInstanceOf(StreamResult::class, $result);

        $chunks = iterator_to_array($result->getContent());

        $this->assertCount(4, $chunks);
        $this->assertInstanceOf(TextDelta::class, $chunks[0]);
        $this->assertSame('Hello', $chunks[0]->getText());
        $this->assertInstanceOf(TextDelta::class, $chunks[1]);
        $this->assertSame(' world!', $chunks[1]->getText());
        $this->assertInstanceOf(TokenUsageInterface::class, $chunks[2]);
        $this->assertSame(42, $chunks[2]->getPromptTokens());
        $this->assertSame(17, $chunks[2]->getCompletionTokens());
        $this->assertInstanceOf(MetadataDelta::class, $chunks[3]);
        $this->assertSame('finish_reason', $chunks[3]->getKey());
        $this->assertTrue($chunks[3]->getValue()->is(FinishReasonCase::STOP));
    }

    public function testConvertThinkingStreamingResponse()
    {
        $converter = new OllamaResultConverter();
        $rawResult = new InMemoryRawResult([], $this->generateConvertThinkingStreamingStream());

        $result = $converter->convert($rawResult, ['stream' => true]);

        $this->assertInstanceOf(StreamResult::class, $result);

        $chunks = iterator_to_array($result->getContent());

        $this->assertCount(6, $chunks);
        $this->assertInstanceOf(ThinkingDelta::class, $chunks[0]);
        $this->assertSame('Thinking', $chunks[0]->getThinking());
        $this->assertInstanceOf(ThinkingDelta::class, $chunks[1]);
        $this->assertSame(' hard', $chunks[1]->getThinking());
        $this->assertInstanceOf(TextDelta::class, $chunks[2]);
        $this->assertSame('Hello', $chunks[2]->getText());
        $this->assertInstanceOf(TextDelta::class, $chunks[3]);
        $this->assertSame(' world!', $chunks[3]->getText());
        $this->assertInstanceOf(TokenUsageInterface::class, $chunks[4]);
        $this->assertSame(42, $chunks[4]->getPromptTokens());
        $this->assertSame(17, $chunks[4]->getCompletionTokens());
        $this->assertInstanceOf(MetadataDelta::class, $chunks[5]);
        $this->assertTrue($chunks[5]->getValue()->is(FinishReasonCase::STOP));
    }

    public function testItPromotesTokenUsageMetadataFromStreamingResponse()
    {
        $deferredResult = new DeferredResult(
            new OllamaResultConverter(),
            new InMemoryRawResult([], $this->generateConvertStreamingStream()),
            ['stream' => true],
        );

        iterator_to_array($deferredResult->asStream());

        $this->assertInstanceOf(TokenUsageInterface::class, $tokenUsage = $deferredResult->getMetadata()->get('token_usage'));
        $this->assertSame(42, $tokenUsage->getPromptTokens());
        $this->assertSame(17, $tokenUsage->getCompletionTokens());
        $this->assertSame(59, $tokenUsage->getTotalTokens());
        $this->assertSame('deepseek-r1:latest', $tokenUsage->getModel());
    }

    public function testConvertStreamingToolCallResponse()
    {
        $converter = new OllamaResultConverter();
        $rawResult = new InMemoryRawResult([], $this->generateConvertToolCallStreamingStream());

        $result = $converter->convert($rawResult, ['stream' => true]);

        $this->assertInstanceOf(StreamResult::class, $result);

        $chunks = iterator_to_array($result->getContent());

        $this->assertCount(4, $chunks);
        $this->assertInstanceOf(ToolCallStart::class, $chunks[0]);
        $this->assertSame('0', $chunks[0]->getId());
        $this->assertSame('clock', $chunks[0]->getName());
        $this->assertInstanceOf(ToolCallComplete::class, $chunks[1]);
        $toolCalls = $chunks[1]->getToolCalls();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('clock', $toolCalls[0]->getName());
        $this->assertSame(['timezone' => 'UTC'], $toolCalls[0]->getArguments());
        $this->assertInstanceOf(TokenUsageInterface::class, $chunks[2]);
        $this->assertSame(11, $chunks[2]->getPromptTokens());
        $this->assertSame(4, $chunks[2]->getCompletionTokens());
        $this->assertInstanceOf(MetadataDelta::class, $chunks[3]);
        $this->assertTrue($chunks[3]->getValue()->is(FinishReasonCase::STOP));
    }

    public function testConvertKeepsTheIdsOfToolCalls()
    {
        $result = (new OllamaResultConverter())->convert(new InMemoryRawResult([
            'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['id' => 'call_efgwrd83', 'function' => ['index' => 0, 'name' => 'clock', 'arguments' => []]],
                ['id' => 'call_z0y55qn7', 'function' => ['index' => 1, 'name' => 'weather', 'arguments' => ['city' => 'Berlin']]],
            ]],
            'done' => true,
        ]));

        $this->assertInstanceOf(ToolCallResult::class, $result);
        $this->assertSame(['call_efgwrd83', 'call_z0y55qn7'], \array_map(static fn (ToolCall $toolCall): string => $toolCall->getId(), $result->getContent()));
    }

    public function testConvertStreamingKeepsTheIdsOfToolCalls()
    {
        $rawResult = new InMemoryRawResult([], (static function (): iterable {
            yield ['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'call_4lra3e00', 'function' => ['index' => 0, 'name' => 'clock', 'arguments' => []]]]], 'done' => false];
            yield ['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'call_zyn4b1sa', 'function' => ['index' => 1, 'name' => 'weather', 'arguments' => ['city' => 'Berlin']]]]], 'done' => false];
            yield ['message' => ['role' => 'assistant', 'content' => ''], 'done' => true];
        })());

        $result = (new OllamaResultConverter())->convert($rawResult, ['stream' => true]);
        $chunks = iterator_to_array($result->getContent(), false);

        $this->assertInstanceOf(ToolCallStart::class, $chunks[0]);
        $this->assertSame('call_4lra3e00', $chunks[0]->getId());
        $this->assertInstanceOf(ToolCallStart::class, $chunks[1]);
        $this->assertSame('call_zyn4b1sa', $chunks[1]->getId());
        $this->assertInstanceOf(ToolCallComplete::class, $chunks[2]);
        $this->assertSame(['call_4lra3e00', 'call_zyn4b1sa'], \array_map(static fn (ToolCall $toolCall): string => $toolCall->getId(), $chunks[2]->getToolCalls()));
    }

    public function testConvertStreamingToolCallsArrivingInSeparateChunksKeepDistinctIds()
    {
        $converter = new OllamaResultConverter();
        $rawResult = new InMemoryRawResult([], (static function (): iterable {
            yield ['model' => 'llama3.2', 'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['function' => ['name' => 'clock', 'arguments' => ['timezone' => 'UTC']]]]], 'done' => false];
            yield ['model' => 'llama3.2', 'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['function' => ['name' => 'weather', 'arguments' => ['city' => 'Berlin']]]]], 'done' => false];
            yield ['model' => 'llama3.2', 'message' => ['role' => 'assistant', 'content' => ''], 'done' => true, 'done_reason' => 'stop'];
        })());

        $chunks = iterator_to_array($converter->convert($rawResult, ['stream' => true])->getContent());

        $this->assertInstanceOf(ToolCallStart::class, $chunks[0]);
        $this->assertSame('0', $chunks[0]->getId());
        $this->assertInstanceOf(ToolCallStart::class, $chunks[1]);
        $this->assertSame('1', $chunks[1]->getId());
        $this->assertInstanceOf(ToolCallComplete::class, $chunks[2]);

        $toolCalls = $chunks[2]->getToolCalls();
        $this->assertCount(2, $toolCalls);
        $this->assertSame('0', $toolCalls[0]->getId());
        $this->assertSame('clock', $toolCalls[0]->getName());
        $this->assertSame('1', $toolCalls[1]->getId());
        $this->assertSame('weather', $toolCalls[1]->getName());
    }

    public function testConvertStreamingThrowsWhenDoneIsMissing()
    {
        $converter = new OllamaResultConverter();
        $rawResult = new InMemoryRawResult([], (static function (): iterable {
            yield ['model' => 'llama3.2', 'message' => ['role' => 'assistant', 'content' => 'Hello'], 'done' => false];
            yield ['model' => 'llama3.2', 'message' => ['role' => 'assistant', 'content' => ' world'], 'done' => false];
            // stream cut off: no object with done => true
        })());

        $result = $converter->convert($rawResult, ['stream' => true]);

        $this->expectException(IncompleteStreamException::class);
        $this->expectExceptionMessage('Ollama stream ended before a "done" message.');

        iterator_to_array($result->getContent());
    }

    public function testConvertStreamingThrowsOnErrorObject()
    {
        $converter = new OllamaResultConverter();
        $rawResult = new InMemoryRawResult([], (static function (): iterable {
            yield ['model' => 'llama3.2', 'message' => ['role' => 'assistant', 'content' => 'Hello'], 'done' => false];
            yield ['error' => 'model runner crashed'];
        })());

        $result = $converter->convert($rawResult, ['stream' => true]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Ollama stream error: "model runner crashed".');

        iterator_to_array($result->getContent());
    }

    public function testConvertStreamingResponseWithCachedPromptTokens()
    {
        $converter = new OllamaResultConverter();
        $rawResult = new InMemoryRawResult([], (static function (): iterable {
            yield ['model' => 'llama3.2', 'created_at' => '2026-11-11T21:00:00.000000Z', 'message' => ['role' => 'assistant', 'content' => 'Hello'], 'done' => true,
                'done_reason' => 'stop', 'prompt_eval_count' => 42, 'prompt_eval_cached_count' => 36, 'eval_count' => 17];
        })());

        $result = $converter->convert($rawResult, ['stream' => true]);

        $tokenUsages = array_values(array_filter(iterator_to_array($result->getContent(), false), static fn ($chunk) => $chunk instanceof TokenUsageInterface));

        $this->assertCount(1, $tokenUsages);
        $this->assertSame(42, $tokenUsages[0]->getPromptTokens());
        $this->assertSame(36, $tokenUsages[0]->getCachedTokens());
    }

    /**
     * @return iterable<array<string, mixed>>
     */
    private function generateConvertStreamingStream(): iterable
    {
        yield ['model' => 'deepseek-r1:latest', 'created_at' => '2025-10-29T17:15:49.631700779Z', 'message' => ['role' => 'assistant', 'content' => 'Hello'], 'done' => false];
        yield ['model' => 'deepseek-r1:latest', 'created_at' => '2025-10-29T17:15:49.905924913Z', 'message' => ['role' => 'assistant', 'content' => ' world!'], 'done' => true,
            'done_reason' => 'stop', 'total_duration' => 100, 'load_duration' => 10, 'prompt_eval_count' => 42, 'prompt_eval_duration' => 30, 'eval_count' => 17, 'eval_duration' => 60];
    }

    /**
     * @return iterable<array<string, mixed>>
     */
    private function generateConvertThinkingStreamingStream(): iterable
    {
        yield ['model' => 'deepseek-r1:latest', 'created_at' => '2025-10-29T17:15:49.631700779Z', 'message' => ['role' => 'assistant', 'content' => '', 'thinking' => 'Thinking'], 'done' => false];
        yield ['model' => 'deepseek-r1:latest', 'created_at' => '2025-10-29T17:15:49.905924913Z', 'message' => ['role' => 'assistant', 'content' => '', 'thinking' => ' hard'], 'done' => false];
        yield ['model' => 'deepseek-r1:latest', 'created_at' => '2025-10-29T17:15:50.14497475Z', 'message' => ['role' => 'assistant', 'content' => 'Hello'], 'done' => false];
        yield ['model' => 'deepseek-r1:latest', 'created_at' => '2025-10-29T17:15:50.367912083Z', 'message' => ['role' => 'assistant', 'content' => ' world!'], 'done' => true,
            'done_reason' => 'stop', 'total_duration' => 100, 'load_duration' => 10, 'prompt_eval_count' => 42, 'prompt_eval_duration' => 30, 'eval_count' => 17, 'eval_duration' => 60];
    }

    /**
     * @return iterable<array<string, mixed>>
     */
    private function generateConvertToolCallStreamingStream(): iterable
    {
        yield ['model' => 'llama3.2', 'created_at' => '2026-03-16T10:57:17.936041Z', 'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['function' => ['name' => 'clock', 'arguments' => ['timezone' => 'UTC']]]]], 'done' => false];
        yield ['model' => 'llama3.2', 'created_at' => '2026-03-16T10:57:18.330845Z', 'message' => ['role' => 'assistant', 'content' => ''], 'done' => true,
            'done_reason' => 'stop', 'total_duration' => 100, 'load_duration' => 10, 'prompt_eval_count' => 11, 'prompt_eval_duration' => 30, 'eval_count' => 4, 'eval_duration' => 60];
    }
}
