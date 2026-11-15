<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Generic\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\AI\Platform\Bridge\Generic\CompletionsModel;
use Symfony\AI\Platform\Bridge\Generic\EmbeddingsModel;
use Symfony\AI\Platform\Bridge\Generic\Factory;
use Symfony\AI\Platform\Bridge\Generic\ModelCatalog;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\Result\Stream\Delta\ToolInputDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\Replay\AbstractBridgeReplayTestCase;
use Symfony\AI\Platform\Test\Replay\CassetteHttpClient;
use Symfony\AI\Platform\Test\Replay\HttpCassette;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Replays the response shape of https://github.com/symfony/ai/issues/2542: a tool call reported with
 * a "stop" finish reason and a null message.content.
 *
 * The "stop" finish reason cassettes are hand-seeded from a stub OpenAI-compatible gateway rather than recorded
 * against a hosted provider - the managed gateways reachable from CI normalize the finish reason back to
 * "tool_calls", so none of them reproduces it, while self-hosted ones do. They replay offline like
 * any other cassette; the localhost URL they carry is the stub they were seeded from and is never
 * dialed.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ReplayTest extends AbstractBridgeReplayTestCase
{
    public function testToolCallWithStopFinishReason()
    {
        $platform = $this->platformForCassette('tool_call_with_stop_finish_reason');

        $result = $platform->invoke('gpt-oss-120b', new MessageBag(Message::ofUser('What time is it?')));

        $this->assertInstanceOf(ToolCallResult::class, $result->getResult());

        $toolCalls = $result->asToolCalls();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('call_1', $toolCalls[0]->getId());
        $this->assertSame('clock', $toolCalls[0]->getName());

        // The raw reason is reported as the gateway sent it, not rewritten to "tool_calls".
        $this->assertSame('stop', $result->getResult()->getMetadata()->get('finish_reason')->getRaw());
    }

    public function testStreamingToolCallWithStopFinishReason()
    {
        $platform = $this->platformForCassette('streaming_tool_call_with_stop_finish_reason');

        $result = $platform->invoke('gpt-oss-120b', new MessageBag(Message::ofUser('What time is it?')), ['stream' => true]);

        $deltas = iterator_to_array($result->asStream(), false);

        $starts = array_values(array_filter($deltas, static fn ($delta): bool => $delta instanceof ToolCallStart));
        $this->assertCount(1, $starts, 'the tool call opens exactly once');

        $completed = array_values(array_filter($deltas, static fn ($delta): bool => $delta instanceof ToolCallComplete));
        $this->assertCount(1, $completed, 'a "stop" finish reason completes the accumulated tool call');

        $toolCalls = $completed[0]->getToolCalls();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('call_1', $toolCalls[0]->getId());
        $this->assertSame('clock', $toolCalls[0]->getName());

        // StreamListener promotes the finish reason off the visible stream onto the result metadata.
        $this->assertSame('stop', $result->getResult()->getMetadata()->get('finish_reason')->getRaw());
    }

    /**
     * @param list<array{string, string}> $expectedDeltas
     */
    #[DataProvider('parallelToolCallsWithoutIndexProvider')]
    public function testStreamingParallelToolCallsWithoutIndex(string $cassette, array $expectedDeltas)
    {
        $platform = $this->platformForCassette($cassette);

        $result = $platform->invoke('gemini-3.5-flash', new MessageBag(Message::ofUser('What is the weather in Paris and Tokyo?')), ['stream' => true]);

        $deltas = iterator_to_array($result->asStream(), false);

        $starts = array_values(array_filter($deltas, static fn ($delta): bool => $delta instanceof ToolCallStart));
        $this->assertSame(['call_4234484', 'call_4234487'], array_map(static fn (ToolCallStart $start): string => $start->getId(), $starts));

        $inputs = array_values(array_filter($deltas, static fn ($delta): bool => $delta instanceof ToolInputDelta));
        $this->assertSame($expectedDeltas, array_map(static fn (ToolInputDelta $delta): array => [$delta->getId(), $delta->getPartialJson()], $inputs));

        $completed = array_values(array_filter($deltas, static fn ($delta): bool => $delta instanceof ToolCallComplete));
        $this->assertCount(1, $completed);

        $toolCalls = $completed[0]->getToolCalls();
        $this->assertCount(2, $toolCalls);
        $this->assertSame('call_4234484', $toolCalls[0]->getId());
        $this->assertSame(['city' => 'Paris'], $toolCalls[0]->getArguments());
        $this->assertSame('call_4234487', $toolCalls[1]->getId());
        $this->assertSame(['city' => 'Tokyo'], $toolCalls[1]->getArguments());
    }

    public static function parallelToolCallsWithoutIndexProvider(): iterable
    {
        yield 'Gemini recording' => ['gemini_openai_parallel_tool_calls', [
            ['call_4234484', '{"city":"Paris"}'],
            ['call_4234487', '{"city":"Tokyo"}'],
        ]];

        yield 'synthetic interleaved fragments' => ['openai_compatible_interleaved_tool_calls', [
            ['call_4234484', '{"city":'],
            ['call_4234487', '{"city":'],
            ['call_4234484', '"Paris"}'],
            ['call_4234487', '"Tokyo"}'],
        ]];
    }

    public function testStreamingUsageIsNotCountedTwice()
    {
        // Recorded from OpenCode Go: usage appears on both the terminal choice and the trailing usage-only chunk.
        $httpClient = new CassetteHttpClient(new HttpCassette($this->cassetteDirectory().'/opencode_go_duplicate_usage.json'), null, false);
        $platform = Factory::createPlatform('https://opencode.ai/zen/go/v1', 'test-api-key', $httpClient);

        $result = $platform->invoke('deepseek-v4.1-flash', new MessageBag(Message::ofUser('Reply with the word hello.')), [
            'stream' => true,
            PlatformOptions::PROVIDER_OPTIONS => ['max_tokens' => 32],
        ]);

        iterator_to_array($result->asStream(), false);

        $usage = $result->getResult()->getMetadata()->get('token_usage');
        $this->assertSame(36, $usage->getPromptTokens());
        $this->assertSame(32, $usage->getCompletionTokens());
        $this->assertSame(32, $usage->getThinkingTokens());
        $this->assertSame(68, $usage->getTotalTokens());
    }

    public function testStreamingToolCallIsCompletedOnceWhenTheUsageChunkRepeatsTheFinishReason()
    {
        // Recorded from OpenRouter: the trailing usage chunk repeats the terminal choice, finish_reason included.
        $httpClient = new CassetteHttpClient(new HttpCassette($this->cassetteDirectory().'/openrouter_repeated_finish_reason.json'), null, false);
        $platform = Factory::createPlatform('https://openrouter.ai/api/v1', 'test-api-key', $httpClient);

        $result = $platform->invoke('openai/gpt-4o-mini', new MessageBag(Message::ofUser('What time is it right now?')), [
            'stream' => true,
            'tools' => [new Tool(new ExecutionReference(self::class), 'clock', 'Provides the current date and time.')],
        ]);

        $deltas = iterator_to_array($result->asStream(), false);

        $completed = array_values(array_filter($deltas, static fn ($delta): bool => $delta instanceof ToolCallComplete));
        $this->assertCount(1, $completed, 'the repeated finish reason does not complete the tool call again');
        $this->assertCount(1, $completed[0]->getToolCalls());

        $streamResult = $result->getResult();
        $this->assertInstanceOf(StreamResult::class, $streamResult);

        $toolCalls = $streamResult->getAssistantMessage()->getToolCalls();
        $this->assertCount(1, $toolCalls, 'the assistant turn replays the tool call once');
        $this->assertSame('clock', $toolCalls[0]->getName());
    }

    public function testCompletionRateLimitWithHttpDate()
    {
        $platform = $this->platformForCassette('completion_rate_limit_http_date');

        $exception = null;
        try {
            $platform->invoke('gpt-oss-120b', new MessageBag(Message::ofUser('Hello')))->getResult();
        } catch (RateLimitExceededException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertNull($exception->getRetryAfter());
        $this->assertSame('Rate limit exceeded. HTTP 429 returned for "http://127.0.0.1:8799/v1/chat/completions": Too many requests.', $exception->getMessage());
    }

    public function testStreamingCompletionRateLimitWithHttpDate()
    {
        $platform = $this->platformForCassette('streaming_completion_rate_limit_http_date');

        $exception = null;
        try {
            iterator_to_array($platform->invoke('gpt-oss-120b', new MessageBag(Message::ofUser('Hello')), ['stream' => true])->asStream());
        } catch (RateLimitExceededException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertNull($exception->getRetryAfter());
        $this->assertSame('Rate limit exceeded. HTTP 429 returned for "http://127.0.0.1:8799/v1/chat/completions": Too many requests.', $exception->getMessage());
    }

    public function testEmbeddingRateLimitWithHttpDate()
    {
        $platform = $this->platformForCassette('embedding_rate_limit_http_date');

        $exception = null;
        try {
            $platform->invoke('generic-embedding', 'Hello')->getResult();
        } catch (RateLimitExceededException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertNull($exception->getRetryAfter());
        $this->assertSame('Rate limit exceeded. Too many requests.', $exception->getMessage());
    }

    public function testStreamingReasoningBeforeAToolCallIsStoredOnce()
    {
        // Recorded from a llama.cpp OpenAI-compatible server: the model reasons, calls a tool and emits no
        // text. Ids, the model name and the server's timing details are neutralized.
        $platform = $this->platformForCassette('streaming_reasoning_before_tool_call');

        $result = $platform->invoke('test-model', new MessageBag(Message::ofUser('Call the echo tool exactly once with text "cassette-ping". Do not reply with plain text.')), [
            'stream' => true,
            PlatformOptions::PROVIDER_OPTIONS => [
                'reasoning_effort' => 'low',
            ],
            'tools' => [
                new Tool(new ExecutionReference(self::class), 'echo', 'Returns the given text unchanged.', [
                    'type' => 'object',
                    'properties' => [
                        'text' => ['type' => 'string', 'description' => 'Text to return.'],
                    ],
                    'required' => ['text'],
                    'additionalProperties' => false,
                ]),
            ],
        ]);

        $deltas = iterator_to_array($result->asStream(), false);

        $thinkingCompletes = array_values(array_filter($deltas, static fn ($delta): bool => $delta instanceof ThinkingComplete));
        $this->assertCount(1, $thinkingCompletes, 'the reasoning is completed once');
        $this->assertSame('Just call the tool once.', $thinkingCompletes[0]->getThinking());

        $toolCallStarts = array_values(array_filter($deltas, static fn ($delta): bool => $delta instanceof ToolCallStart));
        $this->assertCount(1, $toolCallStarts, 'the tool call opens exactly once');
        $this->assertLessThan(array_search($toolCallStarts[0], $deltas, true), array_search($thinkingCompletes[0], $deltas, true), 'the reasoning is completed before the tool call starts');

        $streamResult = $result->getResult();
        $this->assertInstanceOf(StreamResult::class, $streamResult);

        $content = $streamResult->getAssistantMessage()->getContent();
        $this->assertCount(2, $content, 'the assistant turn holds the reasoning and the tool call, nothing twice');

        $thinking = $content[0];
        $this->assertInstanceOf(Thinking::class, $thinking);
        $this->assertSame('Just call the tool once.', $thinking->getContent());

        $toolCall = $content[1];
        $this->assertInstanceOf(ToolCall::class, $toolCall);
        $this->assertSame('echo', $toolCall->getName());
        $this->assertSame(['text' => 'cassette-ping'], $toolCall->getArguments());
    }

    protected function createPlatform(HttpClientInterface $httpClient): PlatformInterface
    {
        $completions = [
            'class' => CompletionsModel::class,
            'capabilities' => [
                Capability::INPUT_MESSAGES,
                Capability::OUTPUT_TEXT,
                Capability::OUTPUT_STREAMING,
                Capability::TOOL_CALLING,
            ],
        ];

        return Factory::createPlatform('http://127.0.0.1:8799/v1', 'test-api-key', $httpClient, new ModelCatalog([
            'generic-embedding' => [
                'class' => EmbeddingsModel::class,
                'capabilities' => [Capability::INPUT_TEXT, Capability::EMBEDDINGS],
            ],
            'gpt-oss-120b' => $completions,
            'gemini-3.5-flash' => $completions,
            'test-model' => $completions,
        ]));
    }

    protected function cassetteDirectory(): string
    {
        return __DIR__.'/Fixtures/cassettes';
    }
}
