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
use Symfony\AI\Platform\Bridge\Cohere\Factory;
use Symfony\AI\Platform\Exception\MalformedToolCallException;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\FinishReason\FinishReasonCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ToolCallTokenLimitTest extends TestCase
{
    /** @param array<string, mixed> $options */
    #[DataProvider('provideToolCalls')]
    public function testToolCallsAtTheOutputLimit(bool $stream, array $options, ?int $limit, int|float|null $outputTokens, string $arguments, ?string $expectedException, string $finishReason = 'TOOL_CALL')
    {
        $usage = ['billed_units' => ['output_tokens' => 999]];
        if (null !== $outputTokens) {
            $usage['tokens'] = ['input_tokens' => 100, 'output_tokens' => $outputTokens];
        }

        $call = ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => $arguments]];
        if ($stream) {
            $events = [
                ['type' => 'tool-call-start', 'delta' => ['message' => ['tool_calls' => ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '']]]]],
                ['type' => 'tool-call-delta', 'delta' => ['message' => ['tool_calls' => ['function' => ['arguments' => $arguments]]]]],
                ['type' => 'message-end', 'delta' => ['finish_reason' => $finishReason, 'usage' => $usage]],
            ];
            $body = implode('', array_map(static fn (array $event): string => 'data: '.json_encode($event, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION)."\n\n", $events));
        } else {
            $body = json_encode(['finish_reason' => $finishReason, 'message' => ['tool_calls' => [$call]], 'usage' => $usage], \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
        }

        $httpClient = new MockHttpClient(function (string $method, string $url, array $request) use ($body, $stream, $limit): MockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.cohere.com/v2/chat', $url);
            $payload = json_decode($request['body'], true, flags: \JSON_THROW_ON_ERROR);
            $this->assertSame($limit, $payload['max_tokens'] ?? null);
            $this->assertArrayNotHasKey(PlatformOptions::MAX_OUTPUT_TOKENS, $payload);

            return new MockResponse($body, ['response_headers' => ['content-type: '.($stream ? 'text/event-stream' : 'application/json')]]);
        });

        $result = Factory::createPlatform('test-key', $httpClient)->invoke('command-a-03-2025', new MessageBag(Message::ofUser('Weather')), ['stream' => $stream] + $options);

        if (null !== $expectedException) {
            $this->expectException($expectedException);
        }

        if ($stream) {
            $calls = [];
            foreach ($result->asStream() as $delta) {
                if ($delta instanceof ToolCallComplete) {
                    $this->assertNull($expectedException, 'A potentially truncated call must never be completed.');
                    $calls = $delta->getToolCalls();
                }
            }
        } else {
            $converted = $result->getResult();
            $this->assertInstanceOf(ToolCallResult::class, $converted);
            $calls = $converted->getContent();
        }
        $this->assertCount(1, $calls);
        $this->assertSame(json_decode($arguments, true, flags: \JSON_THROW_ON_ERROR), $calls[0]->getArguments());
    }

    public function testTextAtTheLimitIsStillReturned()
    {
        $usage = ['tokens' => ['input_tokens' => 100, 'output_tokens' => 40]];
        $buffered = json_encode(['finish_reason' => 'MAX_TOKENS', 'message' => ['content' => [['type' => 'text', 'text' => 'Partial text']]], 'usage' => $usage], \JSON_THROW_ON_ERROR);
        $events = [
            ['type' => 'content-delta', 'delta' => ['message' => ['content' => ['text' => 'Partial text']]]],
            ['type' => 'message-end', 'delta' => ['finish_reason' => 'MAX_TOKENS', 'usage' => $usage]],
        ];
        $streamed = implode('', array_map(static fn (array $event): string => 'data: '.json_encode($event, \JSON_THROW_ON_ERROR)."\n\n", $events));
        $client = new MockHttpClient([
            new MockResponse($buffered, ['response_headers' => ['content-type: application/json']]),
            new MockResponse($streamed, ['response_headers' => ['content-type: text/event-stream']]),
        ]);
        $platform = Factory::createPlatform('test-key', $client);
        $input = new MessageBag(Message::ofUser('Weather'));
        $result = $platform->invoke('command-a-03-2025', $input, ['max_tokens' => 40]);
        $this->assertSame('Partial text', $result->asText());
        $this->assertTrue($result->getMetadata()->get('finish_reason')->is(FinishReasonCase::LENGTH));

        $result = $platform->invoke('command-a-03-2025', $input, ['max_tokens' => 40, 'stream' => true]);
        $text = '';
        foreach ($result->asStream() as $delta) {
            if ($delta instanceof TextDelta) {
                $text .= $delta->getText();
            }
        }
        $this->assertSame('Partial text', $text);
        $this->assertTrue($result->getMetadata()->get('finish_reason')->is(FinishReasonCase::LENGTH));
    }

    /** @return iterable<string, array{bool, array<string, mixed>, ?int, int|float|null, string, ?class-string<\Throwable>, 6?: string}> */
    public static function provideToolCalls(): iterable
    {
        foreach ([false, true] as $stream) {
            $prefix = $stream ? 'stream ' : 'buffered ';
            yield $prefix.'empty arguments at limit' => [$stream, ['max_tokens' => 40], 40, 40, '{}', MaxOutputTokensException::class];
            yield $prefix.'complete-looking call at limit' => [$stream, ['max_tokens' => 60], 60, 60.0, '{"city":"Paris"}', MaxOutputTokensException::class];
            yield $prefix.'malformed arguments at limit' => [$stream, ['max_tokens' => 40], 40, 40, '{"city":', MaxOutputTokensException::class];
            yield $prefix.'canonical option' => [$stream, [PlatformOptions::MAX_OUTPUT_TOKENS => 40], 40, 40, '{}', MaxOutputTokensException::class];
            yield $prefix.'explicit native option takes precedence' => [$stream, ['max_tokens' => 40, PlatformOptions::MAX_OUTPUT_TOKENS => 100], 40, 40, '{}', MaxOutputTokensException::class];
            yield $prefix.'above limit' => [$stream, ['max_tokens' => 40], 40, 41, '{}', MaxOutputTokensException::class];
            yield $prefix.'below limit' => [$stream, ['max_tokens' => 40], 40, 39, '{"city":"Paris"}', null];
            yield $prefix.'native option larger than canonical' => [$stream, ['max_tokens' => 100, PlatformOptions::MAX_OUTPUT_TOKENS => 40], 100, 40, '{}', null];
            yield $prefix.'without explicit limit' => [$stream, [], null, 40, '{}', null];
            yield $prefix.'without actual usage' => [$stream, ['max_tokens' => 40], 40, null, '{}', null];
            yield $prefix.'malformed below limit' => [$stream, ['max_tokens' => 40], 40, 39, '{"city":', MalformedToolCallException::class];
            yield $prefix.'MAX_TOKENS empty arguments' => [$stream, ['max_tokens' => 40], 40, 40, '', MaxOutputTokensException::class, 'MAX_TOKENS'];
            yield $prefix.'MAX_TOKENS partial arguments' => [$stream, ['max_tokens' => 40], 40, 40, '{"city":', MaxOutputTokensException::class, 'MAX_TOKENS'];
            yield $prefix.'MAX_TOKENS complete-looking arguments without usage or explicit limit' => [$stream, [], null, null, '{"city":"Paris"}', MaxOutputTokensException::class, 'MAX_TOKENS'];
        }
    }
}
