<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\OpenResponses\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\OpenResponses\ResultConverter;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\BadRequestException;
use Symfony\AI\Platform\Exception\ContentFilterException;
use Symfony\AI\Platform\Exception\ExceedContextSizeException;
use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\AI\Platform\Exception\MalformedToolCallException;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\FinishReason\FinishReason;
use Symfony\AI\Platform\FinishReason\FinishReasonCase;
use Symfony\AI\Platform\Message\Content\Commentary;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\CodeExecutionResult;
use Symfony\AI\Platform\Result\CommentaryResult;
use Symfony\AI\Platform\Result\ComputerCallResult;
use Symfony\AI\Platform\Result\CustomToolCallResult;
use Symfony\AI\Platform\Result\ExecutableCodeResult;
use Symfony\AI\Platform\Result\FileSearchResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\LocalShellCallResult;
use Symfony\AI\Platform\Result\McpApprovalRequestResult;
use Symfony\AI\Platform\Result\McpCallResult;
use Symfony\AI\Platform\Result\McpListToolsResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\Stream\AssistantMessageStreamListener;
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
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\WebSearchResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class ResultConverterTest extends TestCase
{
    public function testConvertTextResult()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'message',
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => 'Hello world',
                    ]],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertSame('Hello world', $result->getContent());
    }

    public function testConvertTextResultWithUrlCitations()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'message',
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => 'Sentiment is bearish.',
                        'annotations' => [
                            [
                                'type' => 'url_citation',
                                'url' => 'https://x.com/i/status/1',
                                'title' => 'https://x.com/i/status/1',
                                'start_index' => 0,
                                'end_index' => 0,
                            ],
                            [
                                'type' => 'url_citation',
                                'url' => 'https://x.com/i/status/2',
                                'title' => 'https://x.com/i/status/2',
                                'start_index' => 0,
                                'end_index' => 0,
                            ],
                            [
                                'type' => 'url_citation',
                                'url' => 'https://x.com/i/status/1',
                                'title' => 'https://x.com/i/status/1',
                                'start_index' => 0,
                                'end_index' => 0,
                            ],
                        ],
                    ]],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertSame('Sentiment is bearish.', $result->getContent());
        $this->assertSame(
            ['https://x.com/i/status/1', 'https://x.com/i/status/2'],
            $result->getMetadata()->get('citations')
        );
    }

    public function testConvertTextResultWithoutAnnotationsHasNoCitationsMetadata()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'message',
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => 'Hello world',
                    ]],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertFalse($result->getMetadata()->has('citations'));
    }

    public function testConvertToolCallResult()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'function_call',
                    'id' => 'call_123',
                    'name' => 'test_function',
                    'arguments' => '{"arg1": "value1"}',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(ToolCallResult::class, $result);
        $toolCalls = $result->getContent();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('call_123', $toolCalls[0]->getId());
        $this->assertSame('test_function', $toolCalls[0]->getName());
        $this->assertSame(['arg1' => 'value1'], $toolCalls[0]->getArguments());
    }

    public function testConvertKeepsOneToolCallWhenOutputRepeatsACallId()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $call = [
            'type' => 'function_call',
            'id' => 'fc_123',
            'call_id' => 'call_123',
            'name' => 'test_function',
            'arguments' => '{"arg1": "value1"}',
        ];
        $httpResponse->method('toArray')->willReturn(['output' => [$call, $call]]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(ToolCallResult::class, $result);
        $toolCalls = $result->getContent();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('call_123', $toolCalls[0]->getId());
    }

    public function testConvertThrowsClearExceptionForMalformedToolCallArguments()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'function_call',
                    'id' => 'call_123',
                    'name' => 'get_weather',
                    'arguments' => '{"city":Berlin}',
                ],
            ],
        ]);

        $this->expectException(MalformedToolCallException::class);
        $this->expectExceptionMessage('OpenResponses returned malformed JSON arguments for the "get_weather" tool: "Syntax error');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testConvertToolCallResultUsesCallIdWhenIdIsMissing()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'function_call',
                    'id' => null,
                    'call_id' => 'call_789',
                    'name' => 'test_function',
                    'arguments' => '{"arg1": "value1"}',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(ToolCallResult::class, $result);
        $toolCalls = $result->getContent();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('call_789', $toolCalls[0]->getId());
        $this->assertSame('test_function', $toolCalls[0]->getName());
        $this->assertSame(['arg1' => 'value1'], $toolCalls[0]->getArguments());
    }

    public function testConvertCustomToolCallResult()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'custom_tool_call',
                    'id' => 'ctc_123',
                    'call_id' => 'call_123',
                    'name' => 'x_keyword_search',
                    'input' => '{"query": "BETR stock"}',
                    'status' => 'completed',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(CustomToolCallResult::class, $result);
        $this->assertSame('x_keyword_search', $result->getName());
        $this->assertSame('{"query": "BETR stock"}', $result->getInput());
        $this->assertSame('{"query": "BETR stock"}', $result->getContent());
        $this->assertSame('ctc_123', $result->getId());
        $this->assertSame('completed', $result->getStatus());
    }

    public function testConvertCustomToolCallResultWithMissingIdAndStatus()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'custom_tool_call',
                    'name' => 'x_keyword_search',
                    'input' => '{"query": "BETR stock"}',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(CustomToolCallResult::class, $result);
        $this->assertNull($result->getId());
        $this->assertNull($result->getStatus());
    }

    public function testConvertCustomToolCallResultPreservesFreeformInputVerbatim()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'custom_tool_call',
                    'id' => 'ctc_456',
                    'name' => 'run_sql',
                    'input' => 'SELECT * FROM users',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(CustomToolCallResult::class, $result);
        $this->assertSame('SELECT * FROM users', $result->getInput());
    }

    public function testConvertCustomToolCallAlongsideMessageDoesNotBecomeToolCallResult()
    {
        // Regression test: xAI's x_search reports its own sub-calls (e.g. "x_keyword_search")
        // as custom_tool_call items next to the assistant's already-generated answer. They must
        // NOT be surfaced as a ToolCallResult, since AgentProcessor would then try to execute
        // "x_keyword_search" against the application's own Toolbox and fail -- the provider has
        // already resolved the call by the time it is reported.
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'custom_tool_call',
                    'id' => 'ctc_123',
                    'call_id' => 'xs_call_123',
                    'name' => 'x_keyword_search',
                    'input' => '{"query": "BETR stock"}',
                    'status' => 'completed',
                ],
                [
                    'type' => 'message',
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => 'Sentiment is bearish.',
                    ]],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertNotInstanceOf(ToolCallResult::class, $result);
        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();
        $this->assertCount(2, $parts);
        $this->assertInstanceOf(CustomToolCallResult::class, $parts[0]);
        $this->assertSame('x_keyword_search', $parts[0]->getName());
        $this->assertInstanceOf(TextResult::class, $parts[1]);
        $this->assertSame('Sentiment is bearish.', $parts[1]->getContent());
    }

    public function testConvertFunctionCallAlongsideCustomToolCall()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'function_call',
                    'id' => 'call_123',
                    'name' => 'test_function',
                    'arguments' => '{"arg1": "value1"}',
                ],
                [
                    'type' => 'custom_tool_call',
                    'id' => 'ctc_123',
                    'name' => 'x_keyword_search',
                    'input' => '{"query": "BETR stock"}',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();
        $this->assertCount(2, $parts);
        $this->assertInstanceOf(CustomToolCallResult::class, $parts[0]);
        $this->assertInstanceOf(ToolCallResult::class, $parts[1]);
        $toolCalls = $parts[1]->getContent();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('test_function', $toolCalls[0]->getName());
    }

    public function testConvertMultipleMessagesIntoMultiPartResult()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'role' => 'assistant',
                    'type' => 'message',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => 'Part 1',
                    ]],
                ],
                [
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => 'Part 2',
                    ]],
                    'type' => 'message',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $output = $result->getContent();
        $this->assertCount(2, $output);
        $this->assertSame('Part 1', $output[0]->getContent());
        $this->assertSame('Part 2', $output[1]->getContent());
    }

    public function testConvertEveryCommentaryContentPart()
    {
        $httpClient = new MockHttpClient(new MockResponse(json_encode([
            'output' => [[
                'type' => 'message',
                'role' => 'assistant',
                'phase' => 'commentary',
                'content' => [
                    ['type' => 'output_text', 'text' => 'First I will search. '],
                    ['type' => 'output_text', 'text' => 'Then I will compare the results.'],
                ],
            ], [
                'type' => 'message',
                'role' => 'assistant',
                'phase' => 'final_answer',
                'content' => [['type' => 'output_text', 'text' => 'The answer.']],
            ]],
        ], \JSON_THROW_ON_ERROR)));

        $result = (new ResultConverter())->convert(new RawHttpResult($httpClient->request('POST', 'https://api.example.com/v1/responses')));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();
        $this->assertCount(3, $parts);
        $this->assertInstanceOf(CommentaryResult::class, $parts[0]);
        $this->assertInstanceOf(CommentaryResult::class, $parts[1]);
        $this->assertSame('First I will search. ', $parts[0]->getContent());
        $this->assertSame('Then I will compare the results.', $parts[1]->getContent());
        $this->assertInstanceOf(TextResult::class, $parts[2]);
        $this->assertSame('The answer.', $parts[2]->getContent());
    }

    public function testConvertRefusalAlongsideOtherContentParts()
    {
        $httpClient = new MockHttpClient(new MockResponse(json_encode([
            'output' => [[
                'type' => 'message',
                'role' => 'assistant',
                'content' => [
                    ['type' => 'refusal', 'refusal' => 'I cannot provide that information.'],
                    ['type' => 'output_text', 'text' => 'I can explain the general principles.'],
                ],
            ]],
        ], \JSON_THROW_ON_ERROR)));

        $result = (new ResultConverter())->convert(new RawHttpResult($httpClient->request('POST', 'https://api.example.com/v1/responses')));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();
        $this->assertCount(2, $parts);
        $this->assertSame('Model refused to generate output: I cannot provide that information.', $parts[0]->getContent());
        $this->assertSame('I can explain the general principles.', $parts[1]->getContent());
    }

    public function testConvertReasoningPlusMessageIntoMultiPartResult()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'reasoning',
                    'id' => 'rs_1',
                    'summary' => [
                        ['type' => 'summary_text', 'text' => 'Let me work through this.'],
                    ],
                ],
                [
                    'type' => 'message',
                    'id' => 'msg_1',
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => '{"answer": 42}',
                    ]],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();
        $this->assertCount(2, $parts);
        $this->assertInstanceOf(ThinkingResult::class, $parts[0]);
        $this->assertSame('Let me work through this.', $parts[0]->getContent());
        $this->assertSame('summary_text', $parts[0]->getType());
        $this->assertInstanceOf(TextResult::class, $parts[1]);
        $this->assertSame('{"answer": 42}', $parts[1]->getContent());
    }

    public function testConvertReasoningEmitsOneThinkingResultPerSummaryChunk()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'reasoning',
                    'id' => 'rs_1',
                    'summary' => [
                        ['type' => 'summary_text', 'text' => 'First, I subtract 7.'],
                        ['type' => 'summary_text', 'text' => 'Then I divide by 8.'],
                    ],
                ],
                [
                    'type' => 'message',
                    'id' => 'msg_1',
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => 'x = -3.75',
                    ]],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();
        $this->assertCount(3, $parts);
        $this->assertInstanceOf(ThinkingResult::class, $parts[0]);
        $this->assertSame('First, I subtract 7.', $parts[0]->getContent());
        $this->assertSame('summary_text', $parts[0]->getType());
        $this->assertInstanceOf(ThinkingResult::class, $parts[1]);
        $this->assertSame('Then I divide by 8.', $parts[1]->getContent());
        $this->assertSame('summary_text', $parts[1]->getType());
        $this->assertInstanceOf(TextResult::class, $parts[2]);
        $this->assertSame('x = -3.75', $parts[2]->getContent());
    }

    public function testConvertReasoningAttachesSerializedItemAsSignature()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $reasoningItem = [
            'type' => 'reasoning',
            'id' => 'rs_1',
            'summary' => [
                ['type' => 'summary_text', 'text' => 'Thinking it through.'],
            ],
            'content' => [
                ['type' => 'reasoning_text', 'text' => 'The complete detail of thinking it through.'],
            ],
            'encrypted_content' => 'gAAAAA-encrypted',
        ];
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                $reasoningItem,
                [
                    'type' => 'message',
                    'id' => 'msg_1',
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => 'final',
                    ]],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);

        $parts = $result->getContent();

        $this->assertInstanceOf(ThinkingResult::class, $parts[0]);
        $this->assertSame('summary_text', $parts[0]->getType());
        $this->assertSame('Thinking it through.', $parts[0]->getContent());
        $this->assertSame($reasoningItem, json_decode($parts[0]->getSignature(), true));

        $this->assertInstanceOf(ThinkingResult::class, $parts[1]);
        $this->assertSame('reasoning_text', $parts[1]->getType());
        $this->assertSame('The complete detail of thinking it through.', $parts[1]->getContent());
    }

    public function testConvertContentOnlyReasoningAttachesSerializedItemAsSignature()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $reasoningItem0 = [
            'type' => 'reasoning',
            'id' => 'rs_1',
            'summary' => [],
            'content' => [
                ['type' => 'reasoning_text', 'text' => 'The complete detail of thinking it through.'],
            ],
            'encrypted_content' => 'gAAAAA-encrypted',
        ];
        $reasoningItem1 = [
            'type' => 'reasoning',
            'id' => 'rs_2',
            'content' => [
                ['type' => 'reasoning_text', 'text' => 'The complete detail of thinking it through again.'],
            ],
            'encrypted_content' => 'gAAAAA-encrypted-rs2',
        ];
        $reasoningItem2 = [
            'type' => 'reasoning',
            'id' => 'rs_3',
            'content' => [
                ['text' => 'The complete detail of thinking it through again with no type.'],
            ],
            'encrypted_content' => 'gAAAAA-encrypted-rs3',
        ];
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                $reasoningItem0,
                $reasoningItem1,
                $reasoningItem2,
                [
                    'type' => 'message',
                    'id' => 'msg_1',
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => 'final',
                    ]],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);

        $parts = $result->getContent();

        $this->assertInstanceOf(ThinkingResult::class, $parts[0]);
        $this->assertSame('reasoning_text', $parts[0]->getType());
        $this->assertSame('The complete detail of thinking it through.', $parts[0]->getContent());
        $this->assertSame($reasoningItem0, json_decode($parts[0]->getSignature(), true));

        $this->assertInstanceOf(ThinkingResult::class, $parts[1]);
        $this->assertSame('reasoning_text', $parts[1]->getType());
        $this->assertSame('The complete detail of thinking it through again.', $parts[1]->getContent());
        $this->assertSame($reasoningItem1, json_decode($parts[1]->getSignature(), true));

        $this->assertInstanceOf(ThinkingResult::class, $parts[2]);
        $this->assertNull($parts[2]->getType());
        $this->assertSame('The complete detail of thinking it through again with no type.', $parts[2]->getContent());
        $this->assertSame($reasoningItem2, json_decode($parts[2]->getSignature(), true));
    }

    public function testConvertReasoningWithEncryptedContentButNoSummaryKeepsSignature()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $reasoningItem = [
            'type' => 'reasoning',
            'id' => 'rs_1',
            'summary' => [],
            'encrypted_content' => 'gAAAAA-encrypted',
        ];
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                $reasoningItem,
                [
                    'type' => 'message',
                    'id' => 'msg_1',
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => 'final',
                    ]],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();
        $this->assertInstanceOf(ThinkingResult::class, $parts[0]);
        $this->assertNull($parts[0]->getContent());
        $this->assertNull($parts[0]->getType());
        $this->assertSame($reasoningItem, json_decode($parts[0]->getSignature(), true));
    }

    public function testConvertReasoningWithoutSummaryIsDropped()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'reasoning',
                    'id' => 'rs_1',
                    'summary' => [],
                ],
                [
                    'type' => 'message',
                    'id' => 'msg_1',
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => 'final',
                    ]],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertSame('final', $result->getContent());
    }

    public function testConvertWebSearchCallIntoTypedResultAlongsideMessage()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'web_search_call',
                    'id' => 'ws_1',
                    'status' => 'completed',
                    'action' => [
                        'type' => 'search',
                        'query' => 'latest AI news',
                        'queries' => ['latest AI news', 'AI industry developments today'],
                    ],
                ],
                [
                    'type' => 'message',
                    'id' => 'msg_1',
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => 'The answer is 42.',
                    ]],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();
        $this->assertCount(2, $parts);
        $this->assertInstanceOf(WebSearchResult::class, $parts[0]);
        $this->assertSame('latest AI news', $parts[0]->getQuery());
        $this->assertSame('ws_1', $parts[0]->getId());
        $this->assertSame('completed', $parts[0]->getStatus());
        $this->assertInstanceOf(TextResult::class, $parts[1]);
        $this->assertSame('The answer is 42.', $result->asText());
        $this->assertSame(['latest AI news', 'AI industry developments today'], $parts[0]->getQueries());
    }

    public function testConvertWebSearchCallReadsQuery()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'web_search_call',
                    'id' => 'ws_2',
                    'status' => 'completed',
                    'action' => ['type' => 'search', 'query' => 'first query', 'queries' => ['second query', 'third query']],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(WebSearchResult::class, $result);
        $this->assertSame('first query', $result->getQuery());
    }

    public function testConvertWebSearchCallReadsFallbackQueryFromQueriesList()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'web_search_call',
                    'id' => 'ws_2',
                    'status' => 'completed',
                    'action' => ['type' => 'search', 'queries' => ['first query', 'second query']],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(WebSearchResult::class, $result);
        $this->assertSame('first query', $result->getQuery());
    }

    public function testConvertFileSearchCall()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'file_search_call',
                    'id' => 'fs_1',
                    'status' => 'completed',
                    'queries' => ['What is deep research?'],
                    'results' => [['file_id' => 'file-1', 'filename' => 'doc.pdf', 'text' => 'lorem', 'score' => 0.9]],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(FileSearchResult::class, $result);
        $this->assertSame(['What is deep research?'], $result->getQueries());
        $this->assertSame([['file_id' => 'file-1', 'filename' => 'doc.pdf', 'text' => 'lorem', 'score' => 0.9]], $result->getContent());
        $this->assertSame('fs_1', $result->getId());
        $this->assertSame('completed', $result->getStatus());
    }

    public function testConvertCodeInterpreterCall()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'code_interpreter_call',
                    'id' => 'ci_1',
                    'status' => 'completed',
                    'code' => "print('hi')",
                    'outputs' => [['type' => 'logs', 'logs' => "hi\n"]],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();
        $this->assertInstanceOf(ExecutableCodeResult::class, $parts[0]);
        $this->assertSame("print('hi')", $parts[0]->getContent());
        $this->assertSame('python', $parts[0]->getLanguage());
        $this->assertSame('ci_1', $parts[0]->getId());
        $this->assertInstanceOf(CodeExecutionResult::class, $parts[1]);
        $this->assertTrue($parts[1]->isSucceeded());
        $this->assertSame("hi\n", $parts[1]->getContent());
    }

    public function testConvertCodeInterpreterCallWithoutOutputs()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                ['type' => 'code_interpreter_call', 'id' => 'ci_2', 'status' => 'in_progress', 'code' => 'x = 1'],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(ExecutableCodeResult::class, $result);
        $this->assertSame('x = 1', $result->getContent());
    }

    public function testConvertImageGenerationCall()
    {
        $converter = new ResultConverter();
        $base64 = base64_encode('image-bytes');
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                ['type' => 'image_generation_call', 'id' => 'ig_1', 'status' => 'completed', 'result' => $base64],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(BinaryResult::class, $result);
        $this->assertSame('image-bytes', $result->getContent());
        $this->assertSame('image/png', $result->getMimeType());
    }

    public function testConvertMcpCall()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'mcp_call',
                    'id' => 'mcp_1',
                    'status' => 'completed',
                    'server_label' => 'deepwiki',
                    'name' => 'ask_question',
                    'arguments' => '{"q":"hi"}',
                    'output' => 'the answer',
                    'error' => null,
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(McpCallResult::class, $result);
        $this->assertSame('deepwiki', $result->getServerLabel());
        $this->assertSame('ask_question', $result->getName());
        $this->assertSame('{"q":"hi"}', $result->getArguments());
        $this->assertSame('the answer', $result->getContent());
        $this->assertNull($result->getError());
    }

    public function testConvertMcpCallWithStructuredError()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'mcp_call',
                    'id' => 'mcp_1',
                    'status' => 'failed',
                    'server_label' => 'deepwiki',
                    'name' => 'ask_wiki_question',
                    'arguments' => '{"q":"hi"}',
                    'output' => null,
                    'error' => [
                        'type' => 'mcp_protocol_error',
                        'code' => -32602,
                        'message' => 'Tool ask_wiki_question not found',
                    ],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(McpCallResult::class, $result);
        $this->assertNull($result->getContent());
        $this->assertSame('Tool ask_wiki_question not found', $result->getError());
    }

    public function testConvertMcpListTools()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'mcp_list_tools',
                    'id' => 'mcpl_1',
                    'server_label' => 'deepwiki',
                    'tools' => [['name' => 'ask_question', 'description' => 'Ask.']],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(McpListToolsResult::class, $result);
        $this->assertSame('deepwiki', $result->getServerLabel());
        $this->assertSame([['name' => 'ask_question', 'description' => 'Ask.']], $result->getContent());
    }

    public function testConvertMcpApprovalRequest()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'mcp_approval_request',
                    'id' => 'mcpr_1',
                    'server_label' => 'deepwiki',
                    'name' => 'ask_question',
                    'arguments' => '{"q":"hi"}',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(McpApprovalRequestResult::class, $result);
        $this->assertSame('deepwiki', $result->getServerLabel());
        $this->assertSame('ask_question', $result->getName());
        $this->assertSame('{"q":"hi"}', $result->getArguments());
    }

    public function testConvertComputerCall()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'computer_call',
                    'id' => 'cu_1',
                    'call_id' => 'call_1',
                    'status' => 'completed',
                    'action' => ['type' => 'click', 'button' => 'left', 'x' => 1, 'y' => 2],
                    'pending_safety_checks' => [['id' => 'cu_sc_1', 'code' => 'x', 'message' => 'y']],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(ComputerCallResult::class, $result);
        $this->assertSame(['type' => 'click', 'button' => 'left', 'x' => 1, 'y' => 2], $result->getContent());
        $this->assertSame('call_1', $result->getCallId());
        $this->assertSame([['id' => 'cu_sc_1', 'code' => 'x', 'message' => 'y']], $result->getPendingSafetyChecks());
    }

    public function testConvertLocalShellCall()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'local_shell_call',
                    'id' => 'lsh_1',
                    'call_id' => 'call_1',
                    'status' => 'completed',
                    'action' => ['type' => 'exec', 'command' => ['bash', '-lc', 'ls']],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(LocalShellCallResult::class, $result);
        $this->assertSame(['bash', '-lc', 'ls'], $result->getContent());
        $this->assertSame('call_1', $result->getCallId());
    }

    public function testConvertExposesIncompleteReasonAsFinishReasonMetadata()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'status' => 'incomplete',
            'incomplete_details' => ['reason' => 'max_output_tokens'],
            'output' => [
                [
                    'type' => 'message',
                    'id' => 'msg_1',
                    'role' => 'assistant',
                    'content' => [['type' => 'output_text', 'text' => 'Truncated']],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $finishReason = $result->getMetadata()->get('finish_reason');
        $this->assertInstanceOf(FinishReason::class, $finishReason);
        $this->assertTrue($finishReason->is(FinishReasonCase::LENGTH));
        $this->assertSame('max_output_tokens', $finishReason->getRaw());
    }

    public function testConvertReportsCompletedResponseAsStop()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'status' => 'completed',
            'output' => [
                [
                    'type' => 'message',
                    'id' => 'msg_1',
                    'role' => 'assistant',
                    'content' => [['type' => 'output_text', 'text' => 'Hello']],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $finishReason = $result->getMetadata()->get('finish_reason');
        $this->assertTrue($finishReason->is(FinishReasonCase::STOP));
        $this->assertSame('completed', $finishReason->getRaw());
    }

    public function testConvertReportsCompletedToolCallResponseAsToolCall()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'status' => 'completed',
            'output' => [
                [
                    'type' => 'function_call',
                    'id' => 'fc_1',
                    'call_id' => 'call_1',
                    'name' => 'get_weather',
                    'arguments' => '{"city":"Berlin"}',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        // The Responses API reports `completed` for tool calls too; the normalized case still says TOOL_CALL.
        $finishReason = $result->getMetadata()->get('finish_reason');
        $this->assertTrue($finishReason->is(FinishReasonCase::TOOL_CALL));
        $this->assertSame('completed', $finishReason->getRaw());
    }

    public function testThrowsRuntimeExceptionWhenIncompleteResponseHasNoContent()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'status' => 'incomplete',
            'incomplete_details' => ['reason' => 'content_filter'],
            'output' => [
                [
                    'type' => 'reasoning',
                    'id' => 'rs_1',
                    'summary' => [],
                ],
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Responses API response is incomplete (content_filter) and contains no content.');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testThrowsMaxOutputTokensExceptionWhenIncompleteResponseHasNoContent()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'status' => 'incomplete',
            'incomplete_details' => ['reason' => 'max_output_tokens'],
            'output' => [
                [
                    'type' => 'reasoning',
                    'id' => 'rs_1',
                    'summary' => [],
                    'encrypted_content' => 'gAAAAA-encrypted',
                ],
            ],
        ]);

        $this->expectException(MaxOutputTokensException::class);
        $this->expectExceptionMessage('Responses API truncated the response after reaching the output token limit.');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testThrowsMaxOutputTokensExceptionWhenIncompleteResponseHasEmptyOutput()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'status' => 'incomplete',
            'incomplete_details' => ['reason' => 'max_output_tokens'],
            'output' => [],
        ]);

        $this->expectException(MaxOutputTokensException::class);
        $this->expectExceptionMessage('Responses API truncated the response after reaching the output token limit.');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    /**
     * @param array<string, mixed> $item
     */
    #[DataProvider('provideToolCallItemsCutByMaxOutputTokens')]
    public function testThrowsMaxOutputTokensExceptionWhenIncompleteResponseCutsAToolCall(array $item)
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'status' => 'incomplete',
            'incomplete_details' => ['reason' => 'max_output_tokens'],
            'output' => [$item],
        ]);

        $this->expectException(MaxOutputTokensException::class);
        $this->expectExceptionMessage('Responses API truncated the response after reaching the output token limit.');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideToolCallItemsCutByMaxOutputTokens(): iterable
    {
        yield 'function_call' => [[
            'type' => 'function_call',
            'id' => 'fc_1',
            'call_id' => 'call_1',
            'name' => 'save_note',
            'arguments' => '{"title":"Test","body":"Call me Ishmael. Some years ago',
        ]];
        yield 'custom_tool_call' => [[
            'type' => 'custom_tool_call',
            'id' => 'ctc_1',
            'call_id' => 'call_1',
            'name' => 'run_sql',
            'input' => 'SELECT * FROM users WHERE id = 1 AND na',
            'status' => 'incomplete',
        ]];
    }

    public function testKeepsCompleteFunctionCallWhenTextAfterItIsCutByMaxOutputTokens()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'status' => 'incomplete',
            'incomplete_details' => ['reason' => 'max_output_tokens'],
            'output' => [
                [
                    'type' => 'function_call',
                    'id' => 'fc_1',
                    'call_id' => 'call_1',
                    'name' => 'save_note',
                    'arguments' => '{"title":"Test"}',
                ],
                [
                    'type' => 'message',
                    'role' => 'assistant',
                    'content' => [['type' => 'output_text', 'text' => 'The note is saved and']],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $toolCallResults = array_values(array_filter($result->getContent(), static fn ($part): bool => $part instanceof ToolCallResult));
        $this->assertCount(1, $toolCallResults);
        $this->assertSame(['title' => 'Test'], $toolCallResults[0]->getContent()[0]->getArguments());
        $this->assertTrue($result->getMetadata()->get('finish_reason')->is(FinishReasonCase::LENGTH));
    }

    public function testThrowsMaxOutputTokensExceptionWhenIncompleteResponseHoldsOnlyCommentary()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'status' => 'incomplete',
            'incomplete_details' => ['reason' => 'max_output_tokens'],
            'output' => [
                [
                    'type' => 'message',
                    'role' => 'assistant',
                    'phase' => 'commentary',
                    'content' => [['type' => 'output_text', 'text' => 'I will look up the weather and']],
                ],
            ],
        ]);

        $this->expectException(MaxOutputTokensException::class);
        $this->expectExceptionMessage('Responses API truncated the response after reaching the output token limit.');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testThrowsRuntimeExceptionWhenOutputHoldsOnlyCommentary()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'status' => 'completed',
            'output' => [
                [
                    'type' => 'message',
                    'role' => 'assistant',
                    'phase' => 'commentary',
                    'content' => [['type' => 'output_text', 'text' => 'I will look up the weather.']],
                ],
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Response does not contain any content.');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testConvertKeepsThePhaseOfTheAnswer()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'status' => 'completed',
            'output' => [
                [
                    'type' => 'message',
                    'role' => 'assistant',
                    'phase' => 'final_answer',
                    'content' => [['type' => 'output_text', 'text' => '425']],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertSame('425', $result->getContent());
        $this->assertSame('final_answer', $result->getPhase());
    }

    public function testConvertLeavesThePhaseEmptyWithoutOne()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'status' => 'completed',
            'output' => [
                [
                    'type' => 'message',
                    'role' => 'assistant',
                    'content' => [['type' => 'output_text', 'text' => '425']],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertNull($result->getPhase());
    }

    public function testStreamKeepsThePhaseOfTheAnswerNextToCommentary()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $events = [
            ['type' => 'response.output_item.added', 'item' => ['type' => 'message', 'id' => 'msg_1', 'phase' => 'commentary']],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'delta' => 'I will run code.'],
            ['type' => 'response.output_item.done', 'item' => ['type' => 'message', 'id' => 'msg_1', 'phase' => 'commentary']],
            ['type' => 'response.output_item.added', 'item' => ['type' => 'message', 'id' => 'msg_2', 'phase' => 'final_answer']],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_2', 'delta' => '4'],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_2', 'delta' => '25'],
            ['type' => 'response.output_item.done', 'item' => ['type' => 'message', 'id' => 'msg_2', 'phase' => 'final_answer']],
            ['type' => 'response.completed', 'response' => ['output' => []]],
        ];

        $listener = new AssistantMessageStreamListener();
        foreach ($converter->convert(new InMemoryRawResult([], $events, $httpResponse), ['stream' => true])->getContent() as $delta) {
            if ($delta instanceof DeltaInterface) {
                $listener->accumulate($delta);
            }
        }

        $this->assertEquals(
            [new Commentary('I will run code.'), new Text('425', null, 'final_answer')],
            $listener->getAssistantMessage()->getContent(),
        );
    }

    public function testStreamLeavesThePhaseOfTextWithoutOneEmpty()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $events = [
            ['type' => 'response.output_item.added', 'item' => ['type' => 'message', 'id' => 'msg_1']],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'delta' => '425'],
            ['type' => 'response.output_item.done', 'item' => ['type' => 'message', 'id' => 'msg_1']],
            ['type' => 'response.completed', 'response' => ['output' => []]],
        ];

        $chunks = iterator_to_array($converter->convert(new InMemoryRawResult([], $events, $httpResponse), ['stream' => true])->getContent());

        $this->assertInstanceOf(TextDelta::class, $chunks[0]);
        $this->assertSame('425', $chunks[0]->getText());
        $this->assertNull($chunks[0]->getPhase());
    }

    public function testConvertCommentaryNextToFunctionCallIntoMultiPartResult()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'status' => 'completed',
            'output' => [
                [
                    'type' => 'message',
                    'role' => 'assistant',
                    'phase' => 'commentary',
                    'content' => [['type' => 'output_text', 'text' => 'I will look up the weather.']],
                ],
                [
                    'type' => 'function_call',
                    'id' => 'fc_1',
                    'call_id' => 'call_1',
                    'name' => 'weather',
                    'arguments' => '{"city":"Berlin"}',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        [$commentary, $toolCall] = $result->getContent();
        $this->assertInstanceOf(CommentaryResult::class, $commentary);
        $this->assertSame('I will look up the weather.', $commentary->getContent());
        $this->assertInstanceOf(ToolCallResult::class, $toolCall);
        $this->assertSame('weather', $toolCall->getContent()[0]->getName());
    }

    public function testThrowsRuntimeExceptionWhenOutputYieldsNoContent()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'output' => [
                [
                    'type' => 'reasoning',
                    'id' => 'rs_1',
                    'summary' => [],
                    'content' => [],
                    'encrypted_content' => 'gAAAAA-encrypted',
                ],
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Response does not contain any content.');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testContentFilterException()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);

        $httpResponse->expects($this->exactly(1))
            ->method('toArray')
            ->willReturnCallback(static function ($throw = true) {
                if ($throw) {
                    throw new class extends \Exception implements ClientExceptionInterface {
                        public function getResponse(): ResponseInterface
                        {
                            throw new RuntimeException('Not implemented');
                        }
                    };
                }

                return [
                    'error' => [
                        'code' => 'content_filter',
                        'message' => 'Content was filtered',
                    ],
                ];
            });

        $this->expectException(ContentFilterException::class);
        $this->expectExceptionMessage('Content was filtered');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testThrowsAuthenticationExceptionOnInvalidApiKey()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(401);
        $httpResponse->method('getContent')->willReturn(json_encode([
            'error' => [
                'message' => 'Invalid API key provided',
            ],
        ]));

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid API key provided');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    #[DataProvider('provideAuthenticationErrorBodies')]
    public function testThrowsAuthenticationExceptionWithUnexpectedBody(string $body)
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => 401]));

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Authentication failed (HTTP 401).');

        (new ResultConverter())->convert(new RawHttpResult($client->request('POST', 'https://example.com/v1/responses')));
    }

    public static function provideAuthenticationErrorBodies(): iterable
    {
        yield 'empty object' => ['{}'];
        yield 'empty body' => [''];
        yield 'HTML' => ['<html>Unauthorized</html>'];
        yield 'JSON null' => ['null'];
        yield 'JSON string' => ['"Unauthorized"'];
        yield 'string error' => ['{"error":"Unauthorized"}'];
        yield 'null message' => ['{"error":{"message":null}}'];
        yield 'array message' => ['{"error":{"message":[]}}'];
        yield 'integer message' => ['{"error":{"message":401}}'];
        yield 'empty message' => ['{"error":{"message":""}}'];
        yield 'array detail' => ['{"detail":[{"msg":"Unauthorized"}]}'];
    }

    /**
     * @param class-string<\Throwable> $exceptionClass
     */
    #[DataProvider('provideErrorStatusCodes')]
    public function testUsesDetailAsErrorMessageFallback(int $statusCode, string $exceptionClass)
    {
        $client = new MockHttpClient(new MockResponse('{"detail":"Missing Bearer authorization header"}', ['http_code' => $statusCode]));

        $this->expectException($exceptionClass);
        $this->expectExceptionMessage('Missing Bearer authorization header');

        (new ResultConverter())->convert(new RawHttpResult($client->request('POST', 'https://example.com/v1/responses')));
    }

    public function testPrefersErrorMessageOverDetail()
    {
        $client = new MockHttpClient(new MockResponse('{"error":{"message":"Invalid API key provided"},"detail":"Unauthorized"}', ['http_code' => 401]));

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid API key provided');

        (new ResultConverter())->convert(new RawHttpResult($client->request('POST', 'https://example.com/v1/responses')));
    }

    /**
     * @param class-string<\Throwable> $exceptionClass
     */
    #[DataProvider('provideErrorStatusCodes')]
    public function testThrowsPlatformExceptionWithNonStringErrorMessage(int $statusCode, string $exceptionClass)
    {
        $client = new MockHttpClient(new MockResponse('{"error":{"message":[]}}', ['http_code' => $statusCode]));

        $this->expectException($exceptionClass);

        (new ResultConverter())->convert(new RawHttpResult($client->request('POST', 'https://example.com/v1/responses')));
    }

    public static function provideErrorStatusCodes(): iterable
    {
        yield 'bad request' => [400, BadRequestException::class];
        yield 'authentication' => [401, AuthenticationException::class];
        yield 'rate limit' => [429, RateLimitExceededException::class];
        yield 'server error' => [500, ServerException::class];
    }

    public function testThrowsExceptionWhenNoOutput()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Response does not contain output');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testThrowsExceedContextSizeExceptionWhenInputExceedsContextWindow()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(400);
        $httpResponse->method('getContent')->willReturn(json_encode([
            'error' => [
                'message' => 'Your input exceeds the context window of this model. Please decrease the length of your messages.',
                'type' => 'invalid_request_error',
            ],
        ]));

        $this->expectException(ExceedContextSizeException::class);
        $this->expectExceptionMessage('Your input exceeds the context window of this model.');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testThrowsExceedContextSizeExceptionOnContextLengthExceededCode()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(400);
        $httpResponse->method('getContent')->willReturn(json_encode([
            'error' => [
                'message' => 'Context length exceeded for this request.',
                'type' => 'invalid_request_error',
                'code' => 'context_length_exceeded',
            ],
        ]));

        $this->expectException(ExceedContextSizeException::class);
        $this->expectExceptionMessage('Context length exceeded for this request.');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testThrowsExceedContextSizeExceptionOnVllmMaxModelLen()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(400);
        $httpResponse->method('getContent')->willReturn(json_encode([
            'error' => [
                'message' => 'The engine prompt length 300072 exceeds the max_model_len 131072. Please reduce prompt.',
                'type' => 'invalid_request_error',
            ],
        ]));

        $this->expectException(ExceedContextSizeException::class);
        $this->expectExceptionMessage('exceeds the max_model_len');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testThrowsBadRequestExceptionOnBadRequestResponse()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(400);
        $httpResponse->method('getContent')->willReturn(json_encode([
            'error' => [
                'message' => 'Bad Request: invalid parameters',
            ],
        ]));

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Bad Request: invalid parameters');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testKeepsTheProviderErrorCodeAndTypeOnBadRequest()
    {
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(400);
        $httpResponse->method('getContent')->willReturn(json_encode([
            'error' => [
                'message' => 'Invalid value.',
                'type' => 'invalid_request_error',
                'code' => 'invalid_value',
            ],
        ]));

        try {
            (new ResultConverter())->convert(new RawHttpResult($httpResponse));
            $this->fail('Expected BadRequestException.');
        } catch (BadRequestException $e) {
            $this->assertSame('invalid_value', $e->getProviderCode());
            $this->assertSame('invalid_request_error', $e->getErrorType());
        }
    }

    public function testThrowsBadRequestExceptionOnBadRequestResponseWithNoResponseBody()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(400);

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Bad Request');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testThrowsRateLimitExceededExceptionOn429()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(429);
        $httpResponse->method('getContent')->willReturn('{"error":{"message":"You exceeded your current quota, please check your plan and billing details."}}');

        $this->expectException(RateLimitExceededException::class);
        $this->expectExceptionMessage('Rate limit exceeded. You exceeded your current quota, please check your plan and billing details.');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testThrowsDetailedErrorException()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'error' => [
                'code' => 'invalid_request_error',
                'type' => 'invalid_request',
                'param' => 'model',
                'message' => 'The model `unknown` does not exist',
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Error "invalid_request_error"-invalid_request (model): "The model `unknown` does not exist".');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    #[DataProvider('provideCacheWriteTokens')]
    public function testStreamTransmitsUsageToResultMetadata(?int $cacheWriteTokens)
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $inputTokensDetails = ['cached_tokens' => 3];
        if (null !== $cacheWriteTokens) {
            $inputTokensDetails['cache_write_tokens'] = $cacheWriteTokens;
        }

        $events = [
            [
                'type' => 'message.delta.output_text.delta',
                'delta' => 'Hello',
            ],
            [
                'type' => 'message.delta.output_text.delta',
                'delta' => ' world',
            ],
            [
                'type' => 'response.completed',
                'response' => [
                    'usage' => [
                        'input_tokens' => 11,
                        'output_tokens' => 7,
                        'output_tokens_details' => [
                            'reasoning_tokens' => 2,
                        ],
                        'input_tokens_details' => $inputTokensDetails,
                        'total_tokens' => 18,
                    ],
                    'output' => [],
                ],
            ],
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

        $this->assertInstanceOf(TextDelta::class, $chunks[0]);
        $this->assertSame('Hello', $chunks[0]->getText());
        $this->assertInstanceOf(TextDelta::class, $chunks[1]);
        $this->assertSame(' world', $chunks[1]->getText());

        $this->assertInstanceOf(TokenUsage::class, $chunks[2]);
        $this->assertSame(11, $chunks[2]->getPromptTokens());
        $this->assertSame(7, $chunks[2]->getCompletionTokens());
        $this->assertSame(2, $chunks[2]->getThinkingTokens());
        $this->assertSame(3, $chunks[2]->getCachedTokens());
        $this->assertSame($cacheWriteTokens, $chunks[2]->getCacheCreationTokens());
        $this->assertSame(18, $chunks[2]->getTotalTokens());
    }

    /**
     * @return iterable<string, array{int|null}>
     */
    public static function provideCacheWriteTokens(): iterable
    {
        yield 'positive' => [4];
        yield 'zero' => [0];
        yield 'missing' => [null];
    }

    public function testStreamWithToolCalls()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $events = [
            [
                'type' => 'response.completed',
                'response' => [
                    'output' => [
                        [
                            'type' => 'function_call',
                            'id' => 'call_456',
                            'name' => 'get_weather',
                            'arguments' => '{"city": "Berlin"}',
                        ],
                    ],
                ],
            ],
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

        $this->assertCount(2, $chunks);
        $this->assertInstanceOf(ToolCallComplete::class, $chunks[0]);
        $this->assertInstanceOf(MetadataDelta::class, $chunks[1]);
        $this->assertTrue($chunks[1]->getValue()->is(FinishReasonCase::TOOL_CALL));
        $toolCalls = $chunks[0]->getToolCalls();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('call_456', $toolCalls[0]->getId());
        $this->assertSame('get_weather', $toolCalls[0]->getName());
        $this->assertSame(['city' => 'Berlin'], $toolCalls[0]->getArguments());
    }

    public function testStreamWithToolCallOutputItemDone()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $events = [
            [
                'type' => 'response.output_item.done',
                'item' => [
                    'type' => 'function_call',
                    'id' => 'call_456',
                    'name' => 'get_weather',
                    'arguments' => '{"city": "Berlin"}',
                ],
            ],
            [
                'type' => 'response.completed',
                'response' => [
                    'output' => [],
                ],
            ],
        ];

        $raw = new InMemoryRawResult([], $events, $httpResponse);
        $streamResult = $converter->convert($raw, ['stream' => true]);

        $chunks = iterator_to_array($streamResult->getContent());

        $this->assertCount(2, $chunks);
        $this->assertInstanceOf(ToolCallComplete::class, $chunks[0]);
        $this->assertInstanceOf(MetadataDelta::class, $chunks[1]);
        $this->assertTrue($chunks[1]->getValue()->is(FinishReasonCase::TOOL_CALL));
        $toolCalls = $chunks[0]->getToolCalls();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('call_456', $toolCalls[0]->getId());
        $this->assertSame('get_weather', $toolCalls[0]->getName());
        $this->assertSame(['city' => 'Berlin'], $toolCalls[0]->getArguments());
    }

    public function testStreamKeepsOneToolCallWhenOutputItemDoneRepeatsACallId()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $done = [
            'type' => 'response.output_item.done',
            'item' => [
                'type' => 'function_call',
                'id' => 'fc_456',
                'call_id' => 'call_456',
                'name' => 'get_weather',
                'arguments' => '{"city": "Berlin"}',
            ],
        ];
        $events = [
            $done,
            $done,
            [
                'type' => 'response.completed',
                'response' => [
                    'output' => [],
                ],
            ],
        ];

        $raw = new InMemoryRawResult([], $events, $httpResponse);
        $streamResult = $converter->convert($raw, ['stream' => true]);

        $chunks = iterator_to_array($streamResult->getContent());

        $this->assertCount(2, $chunks);
        $this->assertInstanceOf(ToolCallComplete::class, $chunks[0]);
        $toolCalls = $chunks[0]->getToolCalls();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('call_456', $toolCalls[0]->getId());
    }

    public function testStreamAnnouncesToolCallsAndStreamsTheirArguments()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $events = [
            [
                'type' => 'response.output_item.added',
                'item' => [
                    'type' => 'function_call',
                    'id' => 'fc_1',
                    'call_id' => 'call_1',
                    'name' => 'get_weather',
                    'arguments' => '',
                ],
            ],
            ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_1', 'delta' => '{"city":'],
            ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_1', 'delta' => '"Berlin"}'],
            [
                'type' => 'response.output_item.done',
                'item' => [
                    'type' => 'function_call',
                    'id' => 'fc_1',
                    'call_id' => 'call_1',
                    'name' => 'get_weather',
                    'arguments' => '{"city": "Berlin"}',
                ],
            ],
            ['type' => 'response.completed', 'response' => ['output' => []]],
        ];

        $chunks = iterator_to_array($converter->convert(new InMemoryRawResult([], $events, $httpResponse), ['stream' => true])->getContent());

        $this->assertCount(5, $chunks);

        $this->assertInstanceOf(ToolCallStart::class, $chunks[0]);
        $this->assertSame('call_1', $chunks[0]->getId());
        $this->assertSame('get_weather', $chunks[0]->getName());

        $this->assertInstanceOf(ToolInputDelta::class, $chunks[1]);
        $this->assertSame('call_1', $chunks[1]->getId());
        $this->assertSame('get_weather', $chunks[1]->getName());
        $this->assertSame('{"city":', $chunks[1]->getPartialJson());

        $this->assertInstanceOf(ToolInputDelta::class, $chunks[2]);
        $this->assertSame('"Berlin"}', $chunks[2]->getPartialJson());

        $this->assertInstanceOf(ToolCallComplete::class, $chunks[3]);
        $this->assertSame('call_1', $chunks[3]->getToolCalls()[0]->getId());
        $this->assertInstanceOf(MetadataDelta::class, $chunks[4]);
    }

    public function testStreamAnnouncesToolCallsWithoutCallIdAndStreamsTheirArguments()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $events = [
            [
                'type' => 'response.output_item.added',
                'item' => [
                    'type' => 'function_call',
                    'id' => 'fc_1',
                    'name' => 'get_weather',
                    'arguments' => '',
                ],
            ],
            ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_1', 'delta' => '{"city":'],
            ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_1', 'delta' => '"Berlin"}'],
            [
                'type' => 'response.output_item.done',
                'item' => [
                    'type' => 'function_call',
                    'id' => 'fc_1',
                    'name' => 'get_weather',
                    'arguments' => '{"city": "Berlin"}',
                ],
            ],
            ['type' => 'response.completed', 'response' => ['output' => []]],
        ];

        $chunks = iterator_to_array($converter->convert(new InMemoryRawResult([], $events, $httpResponse), ['stream' => true])->getContent());

        $this->assertCount(5, $chunks);

        // Without a "call_id" the output item id addresses the call, so it is used all the way through
        $this->assertInstanceOf(ToolCallStart::class, $chunks[0]);
        $this->assertSame('fc_1', $chunks[0]->getId());
        $this->assertSame('get_weather', $chunks[0]->getName());

        $this->assertInstanceOf(ToolInputDelta::class, $chunks[1]);
        $this->assertSame('fc_1', $chunks[1]->getId());
        $this->assertSame('{"city":', $chunks[1]->getPartialJson());

        $this->assertInstanceOf(ToolInputDelta::class, $chunks[2]);
        $this->assertSame('"Berlin"}', $chunks[2]->getPartialJson());

        $this->assertInstanceOf(ToolCallComplete::class, $chunks[3]);
        $this->assertSame('fc_1', $chunks[3]->getToolCalls()[0]->getId());
        $this->assertInstanceOf(MetadataDelta::class, $chunks[4]);
    }

    public function testStreamAnnouncesCallIdOnlyToolCallsWithoutStreamingTheirArguments()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        // Providers that only send "call_id" leave the output item without an id, so the argument
        // deltas keep addressing an item id that was never announced and cannot be mapped back
        $events = [
            [
                'type' => 'response.output_item.added',
                'item' => [
                    'type' => 'function_call',
                    'id' => null,
                    'call_id' => 'call_789',
                    'name' => 'get_weather',
                    'arguments' => '',
                ],
            ],
            ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_1', 'delta' => '{"city":'],
            ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_1', 'delta' => '"Berlin"}'],
            [
                'type' => 'response.output_item.done',
                'item' => [
                    'type' => 'function_call',
                    'id' => null,
                    'call_id' => 'call_789',
                    'name' => 'get_weather',
                    'arguments' => '{"city": "Berlin"}',
                ],
            ],
            ['type' => 'response.completed', 'response' => ['output' => []]],
        ];

        $chunks = iterator_to_array($converter->convert(new InMemoryRawResult([], $events, $httpResponse), ['stream' => true])->getContent());

        // The call is still announced and completed under its call id, only the arguments stay silent
        $this->assertCount(3, $chunks);

        $this->assertInstanceOf(ToolCallStart::class, $chunks[0]);
        $this->assertSame('call_789', $chunks[0]->getId());
        $this->assertSame('get_weather', $chunks[0]->getName());

        $this->assertInstanceOf(ToolCallComplete::class, $chunks[1]);
        $this->assertSame('call_789', $chunks[1]->getToolCalls()[0]->getId());
        $this->assertSame(['city' => 'Berlin'], $chunks[1]->getToolCalls()[0]->getArguments());

        $this->assertInstanceOf(MetadataDelta::class, $chunks[2]);
        $this->assertTrue($chunks[2]->getValue()->is(FinishReasonCase::TOOL_CALL));
    }

    public function testStreamKeepsReasoningItemsAndToolCallsInOrder()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $firstReasoning = ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'encrypted_content' => 'enc_1'];
        $secondReasoning = ['type' => 'reasoning', 'id' => 'rs_2', 'summary' => [], 'content' => [], 'encrypted_content' => 'enc_2'];

        $events = [
            ['type' => 'response.output_item.done', 'item' => $firstReasoning],
            [
                'type' => 'response.output_item.added',
                'item' => ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'get_weather', 'arguments' => ''],
            ],
            [
                'type' => 'response.output_item.done',
                'item' => ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'get_weather', 'arguments' => '{}'],
            ],
            ['type' => 'response.output_item.done', 'item' => $secondReasoning],
            [
                'type' => 'response.output_item.added',
                'item' => ['type' => 'function_call', 'id' => 'fc_2', 'call_id' => 'call_2', 'name' => 'get_time', 'arguments' => ''],
            ],
            [
                'type' => 'response.output_item.done',
                'item' => ['type' => 'function_call', 'id' => 'fc_2', 'call_id' => 'call_2', 'name' => 'get_time', 'arguments' => '{}'],
            ],
            ['type' => 'response.completed', 'response' => ['output' => []]],
        ];

        $chunks = iterator_to_array($converter->convert(new InMemoryRawResult([], $events, $httpResponse), ['stream' => true])->getContent());

        // The reasoning item belonging to a call is replayable in front of it, which the
        // Responses API requires when the reasoning is sent back with "store" => false
        $this->assertInstanceOf(ThinkingSignature::class, $chunks[0]);
        $this->assertSame(json_encode($firstReasoning), $chunks[0]->getSignature());
        $this->assertInstanceOf(ToolCallStart::class, $chunks[1]);
        $this->assertSame('call_1', $chunks[1]->getId());
        $this->assertInstanceOf(ThinkingSignature::class, $chunks[2]);
        $this->assertSame(json_encode($secondReasoning), $chunks[2]->getSignature());
        $this->assertInstanceOf(ToolCallStart::class, $chunks[3]);
        $this->assertSame('call_2', $chunks[3]->getId());

        $this->assertInstanceOf(ToolCallComplete::class, $chunks[4]);
        $toolCalls = $chunks[4]->getToolCalls();
        $this->assertCount(2, $toolCalls);
        $this->assertSame('call_1', $toolCalls[0]->getId());
        $this->assertSame('call_2', $toolCalls[1]->getId());
    }

    public function testStreamIgnoresCustomToolCallOutputItemDone()
    {
        // Like the other built-in server-side tool calls (web_search_call, mcp_call, ...),
        // custom_tool_call results are only available on non-streamed responses, so it must not
        // be surfaced as a ToolCallComplete during streaming.
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $events = [
            [
                'type' => 'response.output_item.done',
                'item' => [
                    'type' => 'custom_tool_call',
                    'id' => 'ctc_123',
                    'name' => 'x_keyword_search',
                    'input' => '{"query": "BETR stock"}',
                ],
            ],
            [
                'type' => 'response.completed',
                'response' => [
                    'output' => [],
                ],
            ],
        ];

        $raw = new InMemoryRawResult([], $events, $httpResponse);
        $streamResult = $converter->convert($raw, ['stream' => true]);

        $chunks = iterator_to_array($streamResult->getContent());

        $this->assertCount(1, $chunks);
        $this->assertInstanceOf(MetadataDelta::class, $chunks[0]);
        $this->assertTrue($chunks[0]->getValue()->is(FinishReasonCase::STOP));
    }

    public function testStreamThrowsClearExceptionForMalformedToolCallArguments()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $raw = new InMemoryRawResult([], [
            [
                'type' => 'response.output_item.done',
                'item' => [
                    'type' => 'function_call',
                    'id' => 'call_456',
                    'name' => 'read_file',
                    'arguments' => '{"path":"C:\docs'."\n".'next"}',
                ],
            ],
            [
                'type' => 'response.completed',
                'response' => ['output' => []],
            ],
        ], $httpResponse);

        $streamResult = $converter->convert($raw, ['stream' => true]);

        try {
            iterator_to_array($streamResult->getContent());
            $this->fail('Expected malformed tool arguments to throw.');
        } catch (MalformedToolCallException $e) {
            $this->assertStringStartsWith('OpenResponses returned malformed JSON arguments for the "read_file" tool: "Syntax error', $e->getMessage());
            $this->assertInstanceOf(\JsonException::class, $e->getPrevious());
        }
    }

    public function testStreamWithToolCallOutputItemDoneUsesCallIdWhenIdIsMissing()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $events = [
            [
                'type' => 'response.output_item.done',
                'item' => [
                    'type' => 'function_call',
                    'id' => null,
                    'call_id' => 'call_789',
                    'name' => 'get_weather',
                    'arguments' => '{"city": "Berlin"}',
                ],
            ],
            [
                'type' => 'response.completed',
                'response' => [
                    'output' => [],
                ],
            ],
        ];

        $raw = new InMemoryRawResult([], $events, $httpResponse);
        $streamResult = $converter->convert($raw, ['stream' => true]);

        $chunks = iterator_to_array($streamResult->getContent());

        $this->assertCount(2, $chunks);
        $this->assertInstanceOf(ToolCallComplete::class, $chunks[0]);
        $this->assertInstanceOf(MetadataDelta::class, $chunks[1]);
        $this->assertTrue($chunks[1]->getValue()->is(FinishReasonCase::TOOL_CALL));
        $toolCalls = $chunks[0]->getToolCalls();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('call_789', $toolCalls[0]->getId());
        $this->assertSame('get_weather', $toolCalls[0]->getName());
        $this->assertSame(['city' => 'Berlin'], $toolCalls[0]->getArguments());
    }

    public function testStreamThrowsWhenResponseCompletedIsMissing()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $raw = new InMemoryRawResult([], [
            [
                'type' => 'response.output_text.delta',
                'delta' => 'Hello',
            ],
        ], $httpResponse);

        $streamResult = $converter->convert($raw, ['stream' => true]);

        $this->expectException(IncompleteStreamException::class);
        $this->expectExceptionMessage('Responses API stream ended before response.completed.');

        iterator_to_array($streamResult->getContent());
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    #[DataProvider('provideStreamTerminalErrorEvents')]
    public function testStreamThrowsExceptionOnTerminalErrorEvents(array $events, string $expectedMessage)
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $httpResponse), ['stream' => true]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expectedMessage);

        iterator_to_array($streamResult->getContent());
    }

    /**
     * @return iterable<string, array{0: list<array<string, mixed>>, 1: string}>
     */
    public static function provideStreamTerminalErrorEvents(): iterable
    {
        yield 'top-level error' => [[
            [
                'type' => 'error',
                'code' => 'insufficient_quota',
                'message' => 'You exceeded your current quota',
                'param' => null,
                'sequence_number' => 2,
            ],
        ], 'Error "insufficient_quota"-- (-): "You exceeded your current quota".'];

        yield 'response failed' => [[
            [
                'type' => 'response.failed',
                'response' => [
                    'error' => [
                        'code' => 'server_error',
                        'message' => 'The model failed to generate a response',
                    ],
                ],
            ],
        ], 'Error "server_error"-- (-): "The model failed to generate a response".'];

        yield 'response incomplete' => [[
            [
                'type' => 'response.incomplete',
                'response' => [
                    'incomplete_details' => [
                        'reason' => 'max_tokens',
                    ],
                ],
            ],
        ], 'Responses API response is incomplete (max_tokens).'];
    }

    public function testStreamThrowsWhenTruncatedAtMaxOutputTokens()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $streamResult = $converter->convert(new InMemoryRawResult([], [[
            'type' => 'response.incomplete',
            'response' => ['incomplete_details' => ['reason' => 'max_output_tokens']],
        ]], $httpResponse), ['stream' => true]);

        $this->expectException(MaxOutputTokensException::class);
        $this->expectExceptionMessage('Responses API truncated the response after reaching the output token limit.');

        iterator_to_array($streamResult->getContent());
    }

    #[DataProvider('provideFunctionCallArgumentsCutByMaxOutputTokens')]
    public function testStreamThrowsMaxOutputTokensExceptionWhenTheLimitCutsAFunctionCall(string $arguments)
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $streamResult = $converter->convert(new InMemoryRawResult([], [
            [
                'type' => 'response.output_item.done',
                'item' => [
                    'type' => 'function_call',
                    'id' => 'fc_1',
                    'call_id' => 'call_1',
                    'name' => 'save_note',
                    'arguments' => $arguments,
                ],
            ],
            [
                'type' => 'response.incomplete',
                'response' => ['status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens']],
            ],
        ], $httpResponse), ['stream' => true]);

        $this->expectException(MaxOutputTokensException::class);
        $this->expectExceptionMessage('Responses API truncated the response after reaching the output token limit.');

        foreach ($streamResult->getContent() as $chunk) {
            $this->assertNotInstanceOf(ToolCallComplete::class, $chunk);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFunctionCallArgumentsCutByMaxOutputTokens(): iterable
    {
        yield 'mid-arguments' => ['{"title":"Test","body":"Call me'];
        yield 'after parsable arguments' => ['{"title":"Test"}'];
    }

    public function testStreamThrowsRateLimitExceptionOnRateLimitEvent()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $streamResult = $converter->convert(new InMemoryRawResult([], [[
            'type' => 'error',
            'code' => 'rate_limit_exceeded',
            'message' => 'Rate limit reached for requests',
        ]], $httpResponse), ['stream' => true]);

        $this->expectException(RateLimitExceededException::class);
        $this->expectExceptionMessage('Rate limit exceeded. Error "rate_limit_exceeded"-- (-): "Rate limit reached for requests".');

        iterator_to_array($streamResult->getContent());
    }

    public function testStreamThrowsServerExceptionOnServerErrorEvent()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $streamResult = $converter->convert(new InMemoryRawResult([], [[
            'type' => 'response.failed',
            'response' => [
                'error' => [
                    'code' => 'server_error',
                    'message' => 'The model failed to generate a response',
                ],
            ],
        ]], $httpResponse), ['stream' => true]);

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage('Server error. Error "server_error"-- (-): "The model failed to generate a response".');

        iterator_to_array($streamResult->getContent());
    }

    /**
     * @param array{code?: string, type?: string, message: string} $error
     */
    #[DataProvider('provideOverloadedResponses')]
    public function testStreamThrowsServerExceptionOnOverloadedResponse(array $error)
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $streamResult = $converter->convert(new InMemoryRawResult([], [[
            'type' => 'response.failed',
            'response' => ['error' => $error],
        ]], $httpResponse), ['stream' => true]);

        $this->expectException(ServerException::class);

        iterator_to_array($streamResult->getContent());
    }

    /**
     * @return iterable<string, array{array{code?: string, type?: string, message: string}}>
     */
    public static function provideOverloadedResponses(): iterable
    {
        yield 'overloaded code' => [[
            'code' => 'server_is_overloaded',
            'message' => 'Our servers are currently overloaded. Please try again later.',
        ]];
        yield 'service unavailable type' => [[
            'type' => 'service_unavailable_error',
            'message' => 'Service unavailable.',
        ]];
    }

    public function testStreamThrowsExceptionOnErrorEvent()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $events = [
            [
                'type' => 'error',
                'error' => [
                    'type' => 'insufficient_quota',
                    'code' => 'insufficient_quota',
                    'message' => 'You exceeded your current quota',
                    'param' => null,
                ],
                'sequence_number' => 2,
            ],
        ];

        $raw = new InMemoryRawResult([], $events, $httpResponse);

        $streamResult = $converter->convert($raw, ['stream' => true]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Error "insufficient_quota"-insufficient_quota (-): "You exceeded your current quota".');

        foreach ($streamResult->getContent() as $part) {
            // Iterate to trigger the generator
        }
    }

    public function testStreamWithReasoningContent()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $events = [
            [
                'type' => 'response.reasoning_text.delta',
                'delta' => 'Let me think in detail and show my working',
            ],
            [
                'type' => 'response.reasoning_text.delta',
                'delta' => ' about this and this and this...',
            ],
            [
                'type' => 'response.reasoning_text.done',
            ],
            [
                'type' => 'response.reasoning_summary_text.delta',
                'delta' => 'Let me think',
            ],
            [
                'type' => 'response.reasoning_summary_text.delta',
                'delta' => ' about this...',
            ],
            [
                'type' => 'response.reasoning_summary_text.done',
            ],
            [
                'type' => 'response.output_text.delta',
                'delta' => 'The answer is 42.',
            ],
            [
                'type' => 'response.completed',
                'response' => [
                    'output' => [],
                ],
            ],
        ];

        $raw = new InMemoryRawResult([], $events, $httpResponse);

        $streamResult = $converter->convert($raw, ['stream' => true]);

        $this->assertInstanceOf(StreamResult::class, $streamResult);

        $chunks = iterator_to_array($streamResult->getContent());

        $this->assertCount(10, $chunks);
        $this->assertInstanceOf(ThinkingStart::class, $chunks[0]);
        $this->assertSame('reasoning_text', $chunks[0]->getType());
        $this->assertInstanceOf(ThinkingDelta::class, $chunks[1]);
        $this->assertSame('Let me think in detail and show my working', $chunks[1]->getThinking());
        $this->assertSame('reasoning_text', $chunks[1]->getType());
        $this->assertInstanceOf(ThinkingDelta::class, $chunks[2]);
        $this->assertSame(' about this and this and this...', $chunks[2]->getThinking());
        $this->assertSame('reasoning_text', $chunks[2]->getType());
        $this->assertInstanceOf(ThinkingComplete::class, $chunks[3]);
        $this->assertSame('Let me think in detail and show my working about this and this and this...', $chunks[3]->getThinking());
        $this->assertSame('reasoning_text', $chunks[3]->getType());
        $this->assertInstanceOf(ThinkingStart::class, $chunks[4]);
        $this->assertSame('summary_text', $chunks[4]->getType());
        $this->assertInstanceOf(ThinkingDelta::class, $chunks[5]);
        $this->assertSame('Let me think', $chunks[5]->getThinking());
        $this->assertSame('summary_text', $chunks[5]->getType());
        $this->assertInstanceOf(ThinkingDelta::class, $chunks[6]);
        $this->assertSame(' about this...', $chunks[6]->getThinking());
        $this->assertSame('summary_text', $chunks[6]->getType());
        $this->assertInstanceOf(ThinkingComplete::class, $chunks[7]);
        $this->assertSame('Let me think about this...', $chunks[7]->getThinking());
        $this->assertSame('summary_text', $chunks[7]->getType());
        $this->assertInstanceOf(TextDelta::class, $chunks[8]);
        $this->assertSame('The answer is 42.', $chunks[8]->getText());
    }

    public function testStreamEmitsThinkingSignatureForReasoningItems()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $reasoningItem = [
            'type' => 'reasoning',
            'id' => 'rs_1',
            'summary' => [
                ['type' => 'summary_text', 'text' => 'Reasoning about it.'],
            ],
            'encrypted_content' => 'gAAAAA-encrypted',
        ];

        $events = [
            [
                'type' => 'response.output_item.done',
                'item' => $reasoningItem,
            ],
            [
                'type' => 'response.output_text.delta',
                'delta' => 'The answer is 42.',
            ],
            [
                'type' => 'response.completed',
                'response' => [
                    'output' => [],
                ],
            ],
        ];

        $raw = new InMemoryRawResult([], $events, $httpResponse);

        $streamResult = $converter->convert($raw, ['stream' => true]);

        $this->assertInstanceOf(StreamResult::class, $streamResult);

        $chunks = iterator_to_array($streamResult->getContent());

        $this->assertInstanceOf(ThinkingSignature::class, $chunks[0]);
        $this->assertSame($reasoningItem, json_decode($chunks[0]->getSignature(), true));
        $this->assertInstanceOf(TextDelta::class, $chunks[1]);
    }

    public function testThrowsServerExceptionOnServerErrorStatusBeforeStreaming()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(500);
        $httpResponse->method('getContent')->willReturn('{"error":{"message":"Service Unavailable"}}');

        try {
            $converter->convert(new RawHttpResult($httpResponse), ['stream' => true]);
            $this->fail('Expected a ServerException to be thrown.');
        } catch (ServerException $e) {
            $this->assertSame(500, $e->getStatusCode());
            $this->assertStringContainsString('Service Unavailable', $e->getMessage());
        }
    }
}
