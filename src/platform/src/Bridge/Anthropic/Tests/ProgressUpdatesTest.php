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

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Anthropic\Claude;
use Symfony\AI\Platform\Bridge\Anthropic\Contract\AnthropicContract;
use Symfony\AI\Platform\Bridge\Anthropic\ModelClient;
use Symfony\AI\Platform\Bridge\Anthropic\ResultConverter;
use Symfony\AI\Platform\Message\Content\Commentary;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\CommentaryResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\CommentaryComplete;
use Symfony\AI\Platform\Result\Stream\Delta\CommentaryDelta;
use Symfony\AI\Platform\Result\Stream\Delta\CommentaryStart;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingStart;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class ProgressUpdatesTest extends TestCase
{
    private const DISPLAY_UPDATES = ['thinking' => ['type' => 'adaptive', 'display' => 'updates']];

    public function testDisplayUpdatesAddsThinkingBetaHeader()
    {
        $capturedHeaders = null;
        $capturedBody = null;

        $httpClient = new MockHttpClient(static function ($method, $url, $options) use (&$capturedHeaders, &$capturedBody) {
            $capturedHeaders = $options['headers'];
            $capturedBody = json_decode($options['body'], true);

            return new JsonMockResponse(['content' => [['type' => 'text', 'text' => 'ok']]]);
        });

        (new ModelClient($httpClient, 'test-api-key'))->request(new Claude(Claude::SONNET_4_0), ['model' => Claude::SONNET_4_0], self::DISPLAY_UPDATES);

        $this->assertNotNull($capturedHeaders);
        $this->assertNotNull($capturedBody);

        $parsedHeaders = [];
        foreach ($capturedHeaders as $header) {
            if (str_contains($header, ':')) {
                [$key, $value] = explode(':', $header, 2);
                $parsedHeaders[trim($key)] = trim($value);
            }
        }

        $this->assertSame('thinking-display-updates-2026-08-18', $parsedHeaders['anthropic-beta'] ?? null);
        $this->assertSame('updates', $capturedBody['thinking']['display']);
    }

    public function testBufferedResponseMapsProgressUpdateToCommentaryAndKeepsReasoningAsThinking()
    {
        $response = [
            'content' => [
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig_reason'],
                ['type' => 'thinking', 'thinking' => 'Found the bug. Editing auth.py next.', 'signature' => 'sig_update'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'edit_file', 'input' => ['path' => 'auth.py']],
            ],
        ];

        $result = $this->convertBuffered($response, self::DISPLAY_UPDATES);

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();
        $this->assertCount(3, $parts);

        $this->assertInstanceOf(ThinkingResult::class, $parts[0]);
        $this->assertSame('', $parts[0]->getContent());
        $this->assertSame('sig_reason', $parts[0]->getSignature());

        $this->assertInstanceOf(CommentaryResult::class, $parts[1]);
        $this->assertSame('Found the bug. Editing auth.py next.', $parts[1]->getContent());
        $this->assertSame('sig_update', $parts[1]->getSignature());

        $this->assertInstanceOf(ToolCallResult::class, $parts[2]);
    }

    public function testNonUpdatesDisplayKeepsReasoningTextAsThinking()
    {
        $response = [
            'content' => [
                ['type' => 'thinking', 'thinking' => 'A summarized reasoning block.', 'signature' => 'sig_summary'],
                ['type' => 'text', 'text' => 'Answer.'],
            ],
        ];

        $result = $this->convertBuffered($response, ['thinking' => ['type' => 'adaptive', 'display' => 'summarized']]);

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();

        $this->assertInstanceOf(ThinkingResult::class, $parts[0]);
        $this->assertSame('A summarized reasoning block.', $parts[0]->getContent());
    }

    public function testStreamedResponseMapsProgressUpdateToCommentaryDeltasAndReplaysTheBlockUnchanged()
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);

        $result = (new ResultConverter())->convert(new InMemoryRawResult([], [
            ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'role' => 'assistant', 'content' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'sig_reason']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'thinking', 'thinking' => '']],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'Found the bug. ']],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'Editing auth.py next.']],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'signature_delta', 'signature' => 'sig_']],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'signature_delta', 'signature' => 'update']],
            ['type' => 'content_block_stop', 'index' => 1],
            ['type' => 'content_block_start', 'index' => 2, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'edit_file']],
            ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"path":"auth.py"}']],
            ['type' => 'content_block_stop', 'index' => 2],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use']],
            ['type' => 'message_stop'],
        ], $response), ['stream' => true] + self::DISPLAY_UPDATES);

        $deltas = iterator_to_array($result->getContent(), false);

        $commentaryStarts = array_values(array_filter($deltas, static fn ($delta): bool => $delta instanceof CommentaryStart));
        $this->assertCount(1, $commentaryStarts);

        $commentaryDeltas = array_values(array_filter($deltas, static fn ($delta): bool => $delta instanceof CommentaryDelta));
        $this->assertSame('Found the bug. Editing auth.py next.', implode('', array_map(static fn (CommentaryDelta $delta): string => $delta->getCommentary(), $commentaryDeltas)));

        $commentaryCompletes = array_values(array_filter($deltas, static fn ($delta): bool => $delta instanceof CommentaryComplete));
        $this->assertCount(1, $commentaryCompletes);
        $this->assertSame('Found the bug. Editing auth.py next.', $commentaryCompletes[0]->getCommentary());
        $this->assertSame('sig_update', $commentaryCompletes[0]->getSignature());

        $thinkingCompletes = array_values(array_filter($deltas, static fn ($delta): bool => $delta instanceof ThinkingComplete));
        $this->assertCount(1, $thinkingCompletes);
        $this->assertSame('', $thinkingCompletes[0]->getThinking());
        $this->assertSame('sig_reason', $thinkingCompletes[0]->getSignature());

        $this->assertCount(1, array_filter($deltas, static fn ($delta): bool => $delta instanceof ThinkingStart));

        $content = Message::ofAssistant($result)->getContent();
        $this->assertCount(3, $content);
        $this->assertInstanceOf(Thinking::class, $content[0]);
        $this->assertSame('', $content[0]->getContent());
        $this->assertSame('sig_reason', $content[0]->getSignature());
        $this->assertInstanceOf(Commentary::class, $content[1]);
        $this->assertSame('Found the bug. Editing auth.py next.', $content[1]->getContent());
        $this->assertSame('sig_update', $content[1]->getSignature());
        $this->assertInstanceOf(ToolCall::class, $content[2]);

        $payload = AnthropicContract::create()->createRequestPayload(new Claude(Claude::SONNET_4_0), new MessageBag(
            Message::ofUser('Fix the login test.'),
            Message::ofAssistant($result),
            Message::ofToolCall(new ToolCall('toolu_1', 'edit_file', ['path' => 'auth.py']), 'done'),
        ));

        $this->assertSame([
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig_reason'],
            ['type' => 'thinking', 'thinking' => 'Found the bug. Editing auth.py next.', 'signature' => 'sig_update'],
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'edit_file', 'input' => ['path' => 'auth.py']],
        ], $payload['messages'][1]['content']);
    }

    public function testBufferedProgressUpdateReplaysAsTheOriginalSignedThinkingBlock()
    {
        $response = [
            'content' => [
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig_reason'],
                ['type' => 'thinking', 'thinking' => 'Found the bug. Editing auth.py next.', 'signature' => 'sig_update'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'edit_file', 'input' => ['path' => 'auth.py']],
            ],
        ];

        $result = $this->convertBuffered($response, self::DISPLAY_UPDATES);

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $this->assertInstanceOf(CommentaryResult::class, $result->getContent()[1]);

        $payload = AnthropicContract::create()->createRequestPayload(new Claude(Claude::SONNET_4_0), new MessageBag(
            Message::ofUser('Fix the login test.'),
            Message::ofAssistant($result),
            Message::ofUser('Continue.'),
        ));

        $this->assertSame([
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig_reason'],
            ['type' => 'thinking', 'thinking' => 'Found the bug. Editing auth.py next.', 'signature' => 'sig_update'],
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'edit_file', 'input' => ['path' => 'auth.py']],
        ], $payload['messages'][1]['content']);
    }

    /**
     * @param array<string, mixed> $response
     * @param array<string, mixed> $options
     */
    private function convertBuffered(array $response, array $options): ResultInterface
    {
        $httpClient = new MockHttpClient(new JsonMockResponse($response));
        $httpResponse = $httpClient->request('POST', 'https://api.anthropic.com/v1/messages');

        return (new ResultConverter())->convert(new RawHttpResult($httpResponse), $options);
    }
}
