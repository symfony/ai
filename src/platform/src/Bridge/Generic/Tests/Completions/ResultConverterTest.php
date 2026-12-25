<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Generic\Tests\Completions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Generic\Completions\ResultConverter;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\BadRequestException;
use Symfony\AI\Platform\Exception\ContentFilterException;
use Symfony\AI\Platform\Exception\ExceedContextSizeException;
use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\AI\Platform\Exception\MalformedToolCallException;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\FinishReason\FinishReason;
use Symfony\AI\Platform\FinishReason\FinishReasonCase;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Result\ChoiceResult;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface;
use Symfony\AI\Platform\Result\Stream\Delta\MetadataDelta;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\Result\Stream\Delta\ToolInputDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class ResultConverterTest extends TestCase
{
    public function testConvertTextResult()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'choices' => [
                [
                    'message' => [
                        'role' => 'assistant',
                        'content' => 'Hello world',
                    ],
                    'finish_reason' => 'stop',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertSame('Hello world', $result->getContent());
    }

    public function testConvertToolWithArgsCallResult()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'choices' => [
                [
                    'message' => [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [
                            [
                                'id' => 'call_123',
                                'type' => 'function',
                                'function' => [
                                    'name' => 'test_function',
                                    'arguments' => '{"arg1": "value1"}',
                                ],
                            ],
                        ],
                    ],
                    'finish_reason' => 'tool_calls',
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

    public function testConvertThrowsClearExceptionForMalformedToolCallArguments()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'choices' => [
                [
                    'message' => [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [
                            [
                                'id' => 'call_123',
                                'type' => 'function',
                                'function' => [
                                    'name' => 'get_weather',
                                    'arguments' => '{"city":Berlin}',
                                ],
                            ],
                        ],
                    ],
                    'finish_reason' => 'tool_calls',
                ],
            ],
        ]);

        $this->expectException(MalformedToolCallException::class);
        $this->expectExceptionMessage('Model returned malformed JSON arguments for the "get_weather" tool: "Syntax error');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    #[DataProvider('provideToolCallArgumentsCutByLength')]
    public function testConvertThrowsMaxOutputTokensExceptionWhenLengthFinishReasonCutsAToolCall(string $arguments)
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'choices' => [
                [
                    'message' => [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [
                            [
                                'id' => 'call_123',
                                'type' => 'function',
                                'function' => [
                                    'name' => 'save_note',
                                    'arguments' => $arguments,
                                ],
                            ],
                        ],
                    ],
                    'finish_reason' => 'length',
                ],
            ],
        ]);

        $this->expectException(MaxOutputTokensException::class);
        $this->expectExceptionMessage('Model truncated the response inside a tool call after reaching the output token limit.');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideToolCallArgumentsCutByLength(): iterable
    {
        yield 'mid-arguments' => ['{"title":"Test","body":"Call me Ishmael. Some years ago'];
        yield 'before any arguments' => [''];
    }

    public function testConvertToolWithEmptyArgsCallResult()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'choices' => [
                [
                    'message' => [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [
                            [
                                'id' => 'call_123',
                                'type' => 'function',
                                'function' => [
                                    'name' => 'test_function',
                                    'arguments' => '',
                                ],
                            ],
                        ],
                    ],
                    'finish_reason' => 'tool_calls',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(ToolCallResult::class, $result);
        $toolCalls = $result->getContent();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('call_123', $toolCalls[0]->getId());
        $this->assertSame('test_function', $toolCalls[0]->getName());
        $this->assertSame([], $toolCalls[0]->getArguments());
    }

    public function testConvertToolWithoutArgsCallResult()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'choices' => [
                [
                    'message' => [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [
                            [
                                'id' => 'call_123',
                                'type' => 'function',
                                'function' => [
                                    'name' => 'test_function',
                                ],
                            ],
                        ],
                    ],
                    'finish_reason' => 'tool_calls',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(ToolCallResult::class, $result);
        $toolCalls = $result->getContent();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('call_123', $toolCalls[0]->getId());
        $this->assertSame('test_function', $toolCalls[0]->getName());
        $this->assertSame([], $toolCalls[0]->getArguments());
    }

    public function testConvertToolCallResultWithStopFinishReason()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'choices' => [
                [
                    'message' => [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [
                            [
                                'id' => 'call_123',
                                'type' => 'function',
                                'function' => [
                                    'name' => 'test_function',
                                    'arguments' => '{"arg1": "value1"}',
                                ],
                            ],
                        ],
                    ],
                    'finish_reason' => 'stop',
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
        $this->assertSame('stop', $result->getMetadata()->get('finish_reason')->getRaw());
    }

    public function testConvertTextResultWithNullContent()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'choices' => [
                [
                    'message' => [
                        'role' => 'assistant',
                        'content' => null,
                    ],
                    'finish_reason' => 'stop',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertSame('', $result->getContent());
    }

    public function testConvertTextResultFromToolCallsFinishReasonWithContentOnly()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'choices' => [
                [
                    'message' => [
                        'role' => 'assistant',
                        'content' => '{"recipe":"Pasta Carbonara"}',
                    ],
                    'finish_reason' => 'tool_calls',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertSame('{"recipe":"Pasta Carbonara"}', $result->getContent());
        $this->assertSame('tool_calls', $result->getMetadata()->get('finish_reason')->getRaw());
    }

    public function testConvertThrowsOnToolCallsFinishReasonWithoutToolCallsOrContent()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'choices' => [
                [
                    'message' => [
                        'role' => 'assistant',
                    ],
                    'finish_reason' => 'tool_calls',
                ],
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported finish reason "tool_calls"');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testConvertMultipleChoices()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'choices' => [
                [
                    'message' => [
                        'role' => 'assistant',
                        'content' => 'Choice 1',
                    ],
                    'finish_reason' => 'stop',
                ],
                [
                    'message' => [
                        'role' => 'assistant',
                        'content' => 'Choice 2',
                    ],
                    'finish_reason' => 'stop',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(ChoiceResult::class, $result);
        $choices = $result->getContent();
        $this->assertCount(2, $choices);
        $this->assertSame('Choice 1', $choices[0]->getContent());
        $this->assertSame('Choice 2', $choices[1]->getContent());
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
        $httpResponse = $this->createResponse(json_encode([
            'error' => [
                'message' => 'Invalid API key provided: sk-invalid',
            ],
        ]), 401);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('HTTP 401 returned for "https://api.example.com/v1/chat/completions": Invalid API key provided: sk-invalid');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testThrowsAuthenticationExceptionOnDetailOnlyErrorPayload()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createResponse(json_encode([
            'detail' => 'User not found',
        ]), 401);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('HTTP 401 returned for "https://api.example.com/v1/chat/completions": User not found');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testFormatsFastApiValidationDetailOnUnauthorized()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createResponse(json_encode([
            'detail' => [['loc' => ['header', 'authorization'], 'msg' => 'Field required', 'type' => 'missing']],
        ]), 401);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('HTTP 401 returned for "https://api.example.com/v1/chat/completions": header.authorization: Field required');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testThrowsExceptionWhenNoChoices()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Response does not contain choices');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testThrowsExceptionForUnsupportedFinishReason()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('toArray')->willReturn([
            'choices' => [
                [
                    'message' => [
                        'role' => 'assistant',
                        'content' => 'Test content',
                    ],
                    'finish_reason' => 'unsupported_reason',
                ],
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported finish reason "unsupported_reason"');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    /**
     * @param array{message: string, code?: string|int} $error
     */
    #[DataProvider('provideContextOverflowErrors')]
    public function testThrowsExceedContextSizeExceptionOnContextOverflow(array $error)
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createResponse(json_encode(['error' => $error]), 400);

        $this->expectException(ExceedContextSizeException::class);
        $this->expectExceptionMessage($error['message']);

        $converter->convert(new RawHttpResult($httpResponse));
    }

    /**
     * @return iterable<string, array{array{message: string, code?: string|int}}>
     */
    public static function provideContextOverflowErrors(): iterable
    {
        yield 'error code' => [['message' => "This model's maximum context length is 128000 tokens.", 'code' => 'context_length_exceeded']];
        yield 'snake_case code in message' => [['message' => 'Error: context_length_exceeded', 'code' => 400]];
        yield 'spaced code variant in message' => [['message' => 'Context length exceeded for this request.']];
    }

    public function testThrowsBadRequestExceptionOnBadRequestResponse()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createResponse(json_encode([
            'error' => [
                'message' => 'Bad Request: invalid parameters',
            ],
        ]), 400);

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('HTTP 400 returned for "https://api.example.com/v1/chat/completions": Bad Request: invalid parameters');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testKeepsTheProviderErrorCodeAndTypeOnBadRequest()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createResponse(json_encode([
            'error' => [
                'message' => 'Parsing failed. The model generated output that could not be parsed.',
                'type' => 'invalid_request_error',
                'code' => 'tool_use_failed',
            ],
        ]), 400);

        try {
            $converter->convert(new RawHttpResult($httpResponse));
            $this->fail('Expected BadRequestException.');
        } catch (BadRequestException $e) {
            $this->assertSame('tool_use_failed', $e->getProviderCode());
            $this->assertSame('invalid_request_error', $e->getErrorType());
        }
    }

    public function testThrowsBadRequestExceptionOnBadRequestResponseWithNoResponseBody()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createResponse('', 400);

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('HTTP 400 returned for "https://api.example.com/v1/chat/completions".');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('provideTopLevelErrorMessages')]
    public function testThrowsWithTheErrorMessageFromATopLevelMessage(int $statusCode, string $message, string $exception)
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createResponse(json_encode(['message' => $message, 'type' => 'invalid_request_error']), $statusCode);

        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        $converter->convert(new RawHttpResult($httpResponse));
    }

    /**
     * @return iterable<string, array{int, string, class-string<\Throwable>}>
     */
    public static function provideTopLevelErrorMessages(): iterable
    {
        yield 'unauthorized' => [401, 'Invalid credentials in Authorization header', AuthenticationException::class];
        yield 'bad request' => [400, 'Failed to apply chat template to messages due to error: Tool "ping" is missing function parameters.', BadRequestException::class];
        yield 'rate limit' => [429, 'Rate limit reached, try again later', RateLimitExceededException::class];
        yield 'server error' => [503, 'Model is overloaded', ServerException::class];
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('provideNonStringErrorMessages')]
    public function testFallsBackToTheDefaultMessageOnANonStringErrorMessage(int $statusCode, string $body, string $exception, string $message)
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createResponse($body, $statusCode);

        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        $converter->convert(new RawHttpResult($httpResponse));
    }

    /**
     * @return iterable<string, array{int, string, class-string<\Throwable>, string}>
     */
    public static function provideNonStringErrorMessages(): iterable
    {
        yield 'unauthorized' => [401, '{"message":["a","b"]}', AuthenticationException::class, 'HTTP 401 returned for "https://api.example.com/v1/chat/completions".'];
        yield 'unauthorized non-string detail' => [401, '{"detail":{"foo":"bar"}}', AuthenticationException::class, 'HTTP 401 returned for "https://api.example.com/v1/chat/completions".'];
        yield 'bad request' => [400, '{"message":{"detail":[{"msg":"x"}]}}', BadRequestException::class, 'HTTP 400 returned for "https://api.example.com/v1/chat/completions".'];
        yield 'rate limit' => [429, '{"message":["a","b"]}', RateLimitExceededException::class, 'Rate limit exceeded. HTTP 429 returned for "https://api.example.com/v1/chat/completions".'];
        yield 'server error' => [503, '{"error":{"message":{"detail":[{"msg":"x"}]}}}', ServerException::class, 'Server error (HTTP 503). HTTP 503 returned for "https://api.example.com/v1/chat/completions".'];
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('provideStringErrorPayloads')]
    public function testThrowsWithStringErrorPayload(int $statusCode, string $body, string $exception, string $expectedMessage)
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createResponse($body, $statusCode);

        $this->expectException($exception);
        $this->expectExceptionMessage($expectedMessage);

        $converter->convert(new RawHttpResult($httpResponse));
    }

    /**
     * @return iterable<string, array{int, string, class-string<\Throwable>, string}>
     */
    public static function provideStringErrorPayloads(): iterable
    {
        yield 'payment required' => [402, '{"error":"You have exceeded your monthly included credits."}', RuntimeException::class, 'HTTP 402 returned for "https://api.example.com/v1/chat/completions": You have exceeded your monthly included credits.'];
        yield 'forbidden' => [403, '{"error":"Access to model is restricted"}', AuthenticationException::class, 'HTTP 403 returned for "https://api.example.com/v1/chat/completions": Access to model is restricted'];
        yield 'not found' => [404, '{"error":"Model not found"}', ModelNotFoundException::class, 'HTTP 404 returned for "https://api.example.com/v1/chat/completions": Model not found'];
        yield 'unprocessable entity' => [422, '{"error":"Unprocessable entity"}', BadRequestException::class, 'HTTP 422 returned for "https://api.example.com/v1/chat/completions": Unprocessable entity'];
        yield 'service unavailable' => [503, '{"error":"Model is loading"}', ServerException::class, 'Server error (HTTP 503). HTTP 503 returned for "https://api.example.com/v1/chat/completions": Model is loading'];
    }

    public function testThrowsModelNotFoundExceptionOn404WithStructuredError()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createResponse('{"error":{"code":"model_not_found","message":"The requested model does not exist"}}', 404);

        $this->expectException(ModelNotFoundException::class);
        $this->expectExceptionMessage('HTTP 404 returned for "https://api.example.com/v1/chat/completions": The requested model does not exist');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('provideNonJsonErrorBodies')]
    public function testThrowsPlatformExceptionOnNonJsonErrorBody(int $statusCode, string $body, string $exception, string $expectedMessage)
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createResponse($body, $statusCode);

        $this->expectException($exception);
        $this->expectExceptionMessage($expectedMessage);

        $converter->convert(new RawHttpResult($httpResponse));
    }

    /**
     * @return iterable<string, array{int, string, class-string<\Throwable>, string}>
     */
    public static function provideNonJsonErrorBodies(): iterable
    {
        yield '402 html' => [402, '<html><body>Payment Required</body></html>', RuntimeException::class, 'HTTP 402 returned for "https://api.example.com/v1/chat/completions".'];
        yield '403 plain text' => [403, 'Forbidden', AuthenticationException::class, 'HTTP 403 returned for "https://api.example.com/v1/chat/completions".'];
        yield '404 html' => [404, '<html><body>Not Found</body></html>', ModelNotFoundException::class, 'HTTP 404 returned for "https://api.example.com/v1/chat/completions".'];
    }

    #[DataProvider('provideStringErrorsInSuccessBody')]
    public function testThrowsRuntimeExceptionOnStringErrorInSuccessBody(string $body, string $expectedMessage)
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createResponse($body, 200);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expectedMessage);

        $converter->convert(new RawHttpResult($httpResponse));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideStringErrorsInSuccessBody(): iterable
    {
        yield 'non-empty error' => ['{"error":"Upstream inference error"}', 'Upstream inference error'];
        yield 'empty error' => ['{"error":""}', 'Response does not contain choices.'];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('provideRetryAfterHeaders')]
    public function testThrowsRateLimitExceededExceptionWithRetryAfterHeader(array $headers, ?int $retryAfter, string $body = '{"error":{"message":"Rate limit reached"}}')
    {
        $httpResponse = (new MockHttpClient(new MockResponse($body, [
            'http_code' => 429,
            'response_headers' => $headers,
        ])))->request('POST', 'https://api.example.com/v1/chat/completions');

        $exception = null;
        try {
            (new ResultConverter())->convert(new RawHttpResult($httpResponse));
        } catch (RateLimitExceededException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertSame($retryAfter, $exception->getRetryAfter());
        $this->assertSame('Rate limit exceeded. HTTP 429 returned for "https://api.example.com/v1/chat/completions": Rate limit reached', $exception->getMessage());
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: int|null, 2?: string}>
     */
    public static function provideRetryAfterHeaders(): iterable
    {
        yield 'seconds' => [['retry-after' => '7'], 7];
        yield 'seconds with string error payload' => [['retry-after' => '7'], 7, '{"error":"Rate limit reached"}'];
        yield 'zero seconds' => [['retry-after' => '0'], 0];
        yield 'HTTP date' => [['retry-after' => 'Wed, 21 Oct 2015 07:28:00 GMT'], null];
        yield 'negative seconds' => [['retry-after' => '-1'], null];
        yield 'fractional seconds' => [['retry-after' => '1.5'], null];
        yield 'non-numeric' => [['retry-after' => 'later'], null];
    }

    public function testThrowsRateLimitExceededExceptionWithoutRetryAfterHeader()
    {
        $converter = new ResultConverter();

        $exception = null;
        try {
            $converter->convert(new RawHttpResult($this->createResponse('{"error":{"message":"Rate limit reached"}}', 429)));
        } catch (RateLimitExceededException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertNull($exception->getRetryAfter());
    }

    public function testThrowsExceedContextSizeExceptionOnATopLevelErrorCode()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createResponse('{"message":"This request exceeds the model\'s maximum of 8192 tokens.","code":"context_length_exceeded"}', 400);

        $this->expectException(ExceedContextSizeException::class);
        $this->expectExceptionMessage('This request exceeds the model\'s maximum of 8192 tokens.');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testThrowsOnUnhandledErrorStatusBeforeStreaming()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createResponse('{"error":"Payment required"}', 402);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 402 returned for "https://api.example.com/v1/chat/completions": Payment required');

        $converter->convert(new RawHttpResult($httpResponse), ['stream' => true]);
    }

    public function testThrowsServerExceptionOnServerErrorStatus()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createResponse('{"error":{"message":"service unavailable"}}', 503);

        try {
            $converter->convert(new RawHttpResult($httpResponse), ['stream' => true]);
            $this->fail('Expected a ServerException to be thrown.');
        } catch (ServerException $e) {
            $this->assertSame(503, $e->getStatusCode());
            $this->assertStringContainsString('service unavailable', $e->getMessage());
        }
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
                'message' => 'The model `gpt-5` does not exist',
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Error "invalid_request_error"-invalid_request (model): "The model `gpt-5` does not exist".');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testStreamingInterleavedReasoningContentAndToolCalls()
    {
        $converter = new ResultConverter();

        $events = [
            ['choices' => [['index' => 0, 'delta' => ['reasoning_content' => 'I need to check the weather']]]],
            ['choices' => [['index' => 0, 'delta' => ['reasoning_content' => 'Let me call the tool']]]],
            ['choices' => [['index' => 0, 'delta' => ['content' => 'Let me check']]]],
            ['choices' => [['index' => 0, 'delta' => [
                'tool_calls' => [
                    [
                        'id' => 'call_1',
                        'type' => 'function',
                        'function' => [
                            'name' => 'get_weather',
                            'arguments' => '',
                        ],
                    ],
                ],
            ]]]],
            ['choices' => [['index' => 0, 'delta' => [
                'tool_calls' => [
                    [
                        'function' => [
                            'arguments' => '{"city":"Beijing"}',
                        ],
                    ],
                ],
            ]]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'tool_calls']]],
        ];

        $raw = new InMemoryRawResult([], $events, $this->httpResponseStub());
        $streamResult = $converter->convert($raw, ['stream' => true]);

        $this->assertInstanceOf(StreamResult::class, $streamResult);

        $chunks = [];
        foreach ($streamResult->getContent() as $part) {
            $chunks[] = $part;
        }

        $thinkingDeltas = array_values(array_filter($chunks, static fn ($c) => $c instanceof ThinkingDelta));
        $this->assertCount(2, $thinkingDeltas);
        $this->assertSame('I need to check the weather', $thinkingDeltas[0]->getThinking());
        $this->assertSame('Let me call the tool', $thinkingDeltas[1]->getThinking());

        $thinkingCompletes = array_values(array_filter($chunks, static fn ($c) => $c instanceof ThinkingComplete));
        $this->assertCount(1, $thinkingCompletes);
        $this->assertSame('I need to check the weatherLet me call the tool', $thinkingCompletes[0]->getThinking());

        $textDeltas = array_values(array_filter($chunks, static fn ($c) => $c instanceof TextDelta));
        $this->assertCount(1, $textDeltas);
        $this->assertSame('Let me check', $textDeltas[0]->getText());

        $toolCallStarts = array_values(array_filter($chunks, static fn ($c) => $c instanceof ToolCallStart));
        $this->assertCount(1, $toolCallStarts);
        $this->assertSame('call_1', $toolCallStarts[0]->getId());
        $this->assertSame('get_weather', $toolCallStarts[0]->getName());

        $toolInputDeltas = array_values(array_filter($chunks, static fn ($c) => $c instanceof ToolInputDelta));
        $this->assertCount(1, $toolInputDeltas);
        $this->assertSame('call_1', $toolInputDeltas[0]->getId());
        $this->assertSame('get_weather', $toolInputDeltas[0]->getName());
        $this->assertSame('{"city":"Beijing"}', $toolInputDeltas[0]->getPartialJson());

        $toolCallCompletes = array_values(array_filter($chunks, static fn ($c) => $c instanceof ToolCallComplete));
        $this->assertCount(1, $toolCallCompletes);
        $completed = $toolCallCompletes[0]->getToolCalls();
        $this->assertCount(1, $completed);
        $this->assertSame('call_1', $completed[0]->getId());
        $this->assertSame('get_weather', $completed[0]->getName());
        $this->assertSame(['city' => 'Beijing'], $completed[0]->getArguments());
    }

    public function testStreamingTextPrecedesTheToolCallOfTheSameChunk()
    {
        $events = [
            ['choices' => [['index' => 0, 'delta' => ['reasoning_content' => 'I need the weather.']]]],
            ['choices' => [['index' => 0, 'delta' => [
                'content' => 'Let me check',
                'tool_calls' => [
                    ['index' => 0, 'id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Beijing"}']],
                ],
            ]]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'tool_calls']]],
        ];

        $streamResult = (new ResultConverter())->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);
        $this->assertInstanceOf(StreamResult::class, $streamResult);

        $this->assertSame([
            ThinkingDelta::class,
            ThinkingComplete::class,
            TextDelta::class,
            ToolCallStart::class,
            ToolInputDelta::class,
            ToolCallComplete::class,
            MetadataDelta::class,
        ], array_map(static fn (DeltaInterface $delta): string => $delta::class, iterator_to_array($streamResult->getContent(), false)));
    }

    public function testStreamingEmptyToolCallsDoNotSplitTheReasoning()
    {
        $events = [
            ['choices' => [['index' => 0, 'delta' => ['reasoning_content' => 'I need ', 'tool_calls' => []]]]],
            ['choices' => [['index' => 0, 'delta' => ['reasoning_content' => 'the weather.', 'tool_calls' => []]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['index' => 0, 'id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Beijing"}']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'tool_calls']]],
        ];

        $streamResult = (new ResultConverter())->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);
        $this->assertInstanceOf(StreamResult::class, $streamResult);

        $thinkingCompletes = array_values(array_filter(iterator_to_array($streamResult->getContent(), false), static fn (DeltaInterface $delta): bool => $delta instanceof ThinkingComplete));
        $this->assertCount(1, $thinkingCompletes);
        $this->assertSame('I need the weather.', $thinkingCompletes[0]->getThinking());
    }

    /**
     * @param list<array<string, mixed>> $deltas
     */
    #[DataProvider('provideReasoningAfterToolCallArguments')]
    public function testStreamingReasoningAfterTheToolCallArgumentsIsStoredOnce(array $deltas)
    {
        $events = [
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['index' => 0, 'id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Beijing"}']],
            ]]]]],
        ];
        foreach ($deltas as $i => $delta) {
            $events[] = ['choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => array_key_last($deltas) === $i ? 'tool_calls' : null]]];
        }

        $streamResult = (new ResultConverter())->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);
        $this->assertInstanceOf(StreamResult::class, $streamResult);

        $this->assertSame([
            ToolCallStart::class,
            ToolInputDelta::class,
            ThinkingDelta::class,
            ThinkingComplete::class,
            ToolCallComplete::class,
            MetadataDelta::class,
        ], array_map(static fn (DeltaInterface $delta): string => $delta::class, iterator_to_array($streamResult->getContent(), false)));

        $content = $streamResult->getAssistantMessage()->getContent();
        $this->assertCount(2, $content);
        $this->assertInstanceOf(ToolCall::class, $content[0]);
        $this->assertInstanceOf(Thinking::class, $content[1]);
        $this->assertSame('That should do.', $content[1]->getContent());
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>}>
     */
    public static function provideReasoningAfterToolCallArguments(): iterable
    {
        yield 'in a chunk of its own' => [[['reasoning_content' => 'That should do.'], []]];
        yield 'in the terminal chunk' => [[['reasoning_content' => 'That should do.']]];
    }

    public function testStreamingToolCallsWithEmptyStringIdOnContinuationChunks()
    {
        // Some OpenAI-compatible providers (e.g. Alibaba Cloud Qwen / DashScope) send the tool-call
        // id ONLY on the first delta as a real value and then repeat it as an EMPTY STRING on every
        // continuation chunk (OpenAI itself omits the key entirely). `isset()` is true for "", so a
        // start must be keyed on a NON-EMPTY id — otherwise each continuation is misread as a new
        // tool-call start, the name is read from a delta that has none (Undefined array key "name"),
        // and the accumulated arguments are clobbered.
        $converter = new ResultConverter();

        $events = [
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['id' => 'call_1', 'type' => 'function', 'index' => 0, 'function' => ['name' => 'get_weather', 'arguments' => '']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['id' => '', 'type' => 'function', 'index' => 0, 'function' => ['arguments' => '{"city":']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['id' => '', 'type' => 'function', 'index' => 0, 'function' => ['arguments' => '"Beijing"}']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'tool_calls']]],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $chunks = [];
        foreach ($streamResult->getContent() as $part) {
            $chunks[] = $part;
        }

        $toolCallStarts = array_values(array_filter($chunks, static fn ($c) => $c instanceof ToolCallStart));
        $this->assertCount(1, $toolCallStarts, 'an empty-string id on continuation chunks must not start a new tool call');
        $this->assertSame('call_1', $toolCallStarts[0]->getId());
        $this->assertSame('get_weather', $toolCallStarts[0]->getName());

        $toolCallCompletes = array_values(array_filter($chunks, static fn ($c) => $c instanceof ToolCallComplete));
        $this->assertCount(1, $toolCallCompletes);
        $completed = $toolCallCompletes[0]->getToolCalls();
        $this->assertCount(1, $completed);
        $this->assertSame('call_1', $completed[0]->getId());
        $this->assertSame('get_weather', $completed[0]->getName());
        $this->assertSame(['city' => 'Beijing'], $completed[0]->getArguments());
    }

    public function testStreamingToolCallWithTheNameArrivingInALaterChunk()
    {
        // A provider may send the id chunk without a name and carry the name on a later chunk (the Hugging
        // Face router has been seen doing this, symfony/ai#3007). The name must be read defensively — an
        // unchecked read warned "Undefined array key name" and stopped the stream — and captured so the
        // finished tool call is never nameless, even though continuation chunks otherwise only add arguments.
        $converter = new ResultConverter();

        $events = [
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['id' => 'call_1', 'type' => 'function', 'index' => 0],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['id' => '', 'type' => 'function', 'index' => 0, 'function' => ['name' => 'get_weather']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['id' => '', 'type' => 'function', 'index' => 0, 'function' => ['arguments' => '{"city":"Paris"}']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'tool_calls']]],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $chunks = [];
        foreach ($streamResult->getContent() as $part) {
            $chunks[] = $part;
        }

        $toolCallStarts = array_values(array_filter($chunks, static fn ($c) => $c instanceof ToolCallStart));
        $this->assertCount(1, $toolCallStarts, 'the id chunk without a name must still start exactly one tool call');
        $this->assertSame('call_1', $toolCallStarts[0]->getId());

        $toolCallCompletes = array_values(array_filter($chunks, static fn ($c) => $c instanceof ToolCallComplete));
        $this->assertCount(1, $toolCallCompletes);
        $completed = $toolCallCompletes[0]->getToolCalls();
        $this->assertCount(1, $completed);
        $this->assertSame('call_1', $completed[0]->getId());
        $this->assertSame('get_weather', $completed[0]->getName(), 'the name from the later chunk must reach the finished tool call');
        $this->assertSame(['city' => 'Paris'], $completed[0]->getArguments());
    }

    public function testStreamingToolInputDeltasIncludeTheArgumentsOfTheStartChunk()
    {
        // llama.cpp sends the opening "{" in the chunk that carries the id and the name
        $converter = new ResultConverter();

        $events = [
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['id' => 'call_1', 'type' => 'function', 'index' => 0, 'function' => ['name' => 'get_weather', 'arguments' => '{']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['index' => 0, 'function' => ['arguments' => '"city":']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['index' => 0, 'function' => ['arguments' => '"Paris"}']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'tool_calls']]],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $chunks = [];
        foreach ($streamResult->getContent() as $part) {
            $chunks[] = $part;
        }

        $toolInputDeltas = array_values(array_filter($chunks, static fn ($c) => $c instanceof ToolInputDelta));
        $this->assertSame('{"city":"Paris"}', implode('', array_map(static fn (ToolInputDelta $d) => $d->getPartialJson(), $toolInputDeltas)));
        foreach ($toolInputDeltas as $delta) {
            $this->assertSame('call_1', $delta->getId());
            $this->assertSame('get_weather', $delta->getName());
        }
    }

    public function testStreamingParallelToolCallsWithProviderIndexOnSingleElementChunks()
    {
        // OpenAI-compatible streams often send one tool_calls[] entry per chunk; the real slot is
        // tool_calls[].index, not the PHP array key (always 0). Without index-based correlation,
        // parallel tool calls collapse into a single entry (symfony/ai#2193).
        $converter = new ResultConverter();

        $events = [
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['index' => 0, 'id' => 'call_a', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['index' => 0, 'function' => ['arguments' => '{"city":']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['index' => 0, 'function' => ['arguments' => '"Paris"}']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['index' => 1, 'id' => 'call_b', 'type' => 'function', 'function' => ['name' => 'get_time', 'arguments' => '']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['index' => 1, 'function' => ['arguments' => '{"tz":']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['index' => 1, 'function' => ['arguments' => '"CET"}']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'tool_calls']]],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $chunks = [];
        foreach ($streamResult->getContent() as $part) {
            $chunks[] = $part;
        }

        $toolCallStarts = array_values(array_filter($chunks, static fn ($c) => $c instanceof ToolCallStart));
        $this->assertCount(2, $toolCallStarts);
        $this->assertSame('call_a', $toolCallStarts[0]->getId());
        $this->assertSame('get_weather', $toolCallStarts[0]->getName());
        $this->assertSame('call_b', $toolCallStarts[1]->getId());
        $this->assertSame('get_time', $toolCallStarts[1]->getName());

        $toolInputDeltas = array_values(array_filter($chunks, static fn ($c) => $c instanceof ToolInputDelta));
        $this->assertCount(4, $toolInputDeltas);
        $this->assertSame('call_a', $toolInputDeltas[0]->getId());
        $this->assertSame('{"city":', $toolInputDeltas[0]->getPartialJson());
        $this->assertSame('call_a', $toolInputDeltas[1]->getId());
        $this->assertSame('"Paris"}', $toolInputDeltas[1]->getPartialJson());
        $this->assertSame('call_b', $toolInputDeltas[2]->getId());
        $this->assertSame('{"tz":', $toolInputDeltas[2]->getPartialJson());
        $this->assertSame('call_b', $toolInputDeltas[3]->getId());
        $this->assertSame('"CET"}', $toolInputDeltas[3]->getPartialJson());

        $toolCallCompletes = array_values(array_filter($chunks, static fn ($c) => $c instanceof ToolCallComplete));
        $this->assertCount(1, $toolCallCompletes);
        $completed = $toolCallCompletes[0]->getToolCalls();
        $this->assertCount(2, $completed);

        $byId = [];
        foreach ($completed as $toolCall) {
            $byId[$toolCall->getId()] = $toolCall;
        }

        $this->assertArrayHasKey('call_a', $byId);
        $this->assertSame('get_weather', $byId['call_a']->getName());
        $this->assertSame(['city' => 'Paris'], $byId['call_a']->getArguments());

        $this->assertArrayHasKey('call_b', $byId);
        $this->assertSame('get_time', $byId['call_b']->getName());
        $this->assertSame(['tz' => 'CET'], $byId['call_b']->getArguments());
    }

    public function testStreamingToolCallsWithoutIndexContinueOnRepeatedIdOrBareFragment()
    {
        $converter = new ResultConverter();

        $events = [
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['id' => 'call_a', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['id' => 'call_a', 'function' => ['arguments' => '"Paris"']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['function' => ['arguments' => '}']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['id' => 'call_b', 'type' => 'function', 'function' => ['name' => 'get_time', 'arguments' => '{"tz":"CET"}']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']]],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $chunks = [];
        foreach ($streamResult->getContent() as $part) {
            $chunks[] = $part;
        }

        $toolCallStarts = array_values(array_filter($chunks, static fn ($c) => $c instanceof ToolCallStart));
        $this->assertSame(['call_a', 'call_b'], array_map(static fn (ToolCallStart $start): string => $start->getId(), $toolCallStarts));

        $toolInputDeltas = array_values(array_filter($chunks, static fn ($c) => $c instanceof ToolInputDelta));
        $this->assertSame([['call_a', '{"city":'], ['call_a', '"Paris"'], ['call_a', '}'], ['call_b', '{"tz":"CET"}']], array_map(static fn (ToolInputDelta $delta): array => [$delta->getId(), $delta->getPartialJson()], $toolInputDeltas));

        $toolCallCompletes = array_values(array_filter($chunks, static fn ($c) => $c instanceof ToolCallComplete));
        $this->assertCount(1, $toolCallCompletes);
        $completed = $toolCallCompletes[0]->getToolCalls();
        $this->assertCount(2, $completed);
        $this->assertSame(['city' => 'Paris'], $completed[0]->getArguments());
        $this->assertSame(['tz' => 'CET'], $completed[1]->getArguments());
    }

    public function testStreamingParallelToolCallsWithProviderIndexInOneChunk()
    {
        $converter = new ResultConverter();

        $events = [
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['index' => 1, 'id' => 'call_b', 'type' => 'function', 'function' => ['name' => 'get_time', 'arguments' => '']],
                ['index' => 0, 'id' => 'call_a', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['index' => 0, 'function' => ['arguments' => '{"city":"Paris"}']],
                ['index' => 1, 'function' => ['arguments' => '{"tz":"CET"}']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'tool_calls']]],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $chunks = [];
        foreach ($streamResult->getContent() as $part) {
            $chunks[] = $part;
        }

        $toolInputDeltas = array_values(array_filter($chunks, static fn ($c) => $c instanceof ToolInputDelta));
        $this->assertSame([['call_a', '{"city":"Paris"}'], ['call_b', '{"tz":"CET"}']], array_map(static fn (ToolInputDelta $delta): array => [$delta->getId(), $delta->getPartialJson()], $toolInputDeltas));

        $toolCallCompletes = array_values(array_filter($chunks, static fn ($c) => $c instanceof ToolCallComplete));
        $this->assertCount(1, $toolCallCompletes);

        $byId = [];
        foreach ($toolCallCompletes[0]->getToolCalls() as $toolCall) {
            $byId[$toolCall->getId()] = $toolCall->getArguments();
        }
        ksort($byId);

        $this->assertSame(['call_a' => ['city' => 'Paris'], 'call_b' => ['tz' => 'CET']], $byId);
    }

    public function testStreamingThrowsWhenFinishReasonIsMissing()
    {
        $converter = new ResultConverter();

        $events = [
            ['choices' => [['index' => 0, 'delta' => ['content' => 'Hello, ']]]],
            ['choices' => [['index' => 0, 'delta' => ['content' => 'world!']]]],
            // stream cut off: no terminal chunk carrying a non-null finish_reason
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $this->expectException(IncompleteStreamException::class);
        $this->expectExceptionMessage('Completions stream ended before a finish reason was received.');

        iterator_to_array($streamResult->getContent());
    }

    public function testStreamingDoesNotThrowWhenFinishReasonIsPresent()
    {
        $converter = new ResultConverter();

        $events = [
            ['choices' => [['index' => 0, 'delta' => ['content' => 'Hello, ']]]],
            ['choices' => [['index' => 0, 'delta' => ['content' => 'world!']]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']]],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $chunks = iterator_to_array($streamResult->getContent());

        $this->assertCount(3, $chunks);
        $this->assertInstanceOf(TextDelta::class, $chunks[0]);
        $this->assertInstanceOf(TextDelta::class, $chunks[1]);
        $this->assertInstanceOf(MetadataDelta::class, $chunks[2]);
        $this->assertSame('finish_reason', $chunks[2]->getKey());
        $this->assertSame(FinishReasonCase::STOP, $chunks[2]->getValue()->getCase());
    }

    public function testStreamingDoesNotThrowWithUsageOnlyFinalChunk()
    {
        $converter = new ResultConverter();

        $events = [
            ['choices' => [['index' => 0, 'delta' => ['content' => 'Hi']]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']]],
            ['choices' => [], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $textDeltas = array_values(array_filter(iterator_to_array($streamResult->getContent()), static fn ($c) => $c instanceof TextDelta));
        $this->assertCount(1, $textDeltas);
        $this->assertSame('Hi', $textDeltas[0]->getText());
    }

    public function testStreamingYieldsTokenUsageWithModel()
    {
        $converter = new ResultConverter();

        $events = [
            ['model' => 'some-model', 'choices' => [['index' => 0, 'delta' => ['content' => 'Hi']]]],
            ['model' => 'some-model', 'choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']]],
            ['model' => 'some-model', 'choices' => [], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $usages = array_values(array_filter(iterator_to_array($streamResult->getContent()), static fn ($c) => $c instanceof TokenUsage));

        $this->assertCount(1, $usages);
        $this->assertSame(1, $usages[0]->getPromptTokens());
        $this->assertSame(2, $usages[0]->getTotalTokens());
        $this->assertSame('some-model', $usages[0]->getModel());
    }

    public function testStreamingDoesNotThrowOnEmptyStream()
    {
        $converter = new ResultConverter();

        $streamResult = $converter->convert(new InMemoryRawResult([], [], $this->httpResponseStub()), ['stream' => true]);

        $this->assertSame([], iterator_to_array($streamResult->getContent()));
    }

    public function testStreamingThrowsOnTopLevelErrorEvent()
    {
        $converter = new ResultConverter();

        $events = [
            ['choices' => [['index' => 0, 'delta' => ['content' => 'partial']]]],
            ['error' => ['message' => 'Invalid model', 'code' => 'invalid_request_error']],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Stream error: "Invalid model".');

        iterator_to_array($streamResult->getContent());
    }

    public function testStreamingThrowsServerExceptionOnServerErrorEvent()
    {
        $converter = new ResultConverter();

        $streamResult = $converter->convert(new InMemoryRawResult([], [[
            'error' => ['message' => 'Provider exploded mid-stream', 'code' => 'server_error'],
        ]], $this->httpResponseStub()), ['stream' => true]);

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage('Server error. Stream error: "Provider exploded mid-stream".');

        iterator_to_array($streamResult->getContent());
    }

    public function testStreamingThrowsRateLimitExceptionOnRateLimitEvent()
    {
        $converter = new ResultConverter();

        $streamResult = $converter->convert(new InMemoryRawResult([], [[
            'error' => ['message' => 'Too many requests', 'code' => 'rate_limit_error'],
        ]], $this->httpResponseStub()), ['stream' => true]);

        $this->expectException(RateLimitExceededException::class);
        $this->expectExceptionMessage('Rate limit exceeded. Stream error: "Too many requests".');

        iterator_to_array($streamResult->getContent());
    }

    #[DataProvider('provideStreamedFinishReasons')]
    public function testStreamingExposesFinishReasonAsMetadataDelta(string $rawFinishReason, FinishReasonCase $expectedCase)
    {
        $converter = new ResultConverter();

        $events = [
            ['choices' => [['index' => 0, 'delta' => ['content' => 'Hello']]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => $rawFinishReason]]],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $metadataDeltas = array_values(array_filter(iterator_to_array($streamResult->getContent()), static fn (DeltaInterface $delta) => $delta instanceof MetadataDelta));

        $this->assertCount(1, $metadataDeltas);
        $this->assertSame('finish_reason', $metadataDeltas[0]->getKey());
        $this->assertSame($expectedCase, $metadataDeltas[0]->getValue()->getCase());
        $this->assertSame($rawFinishReason, $metadataDeltas[0]->getValue()->getRaw());
    }

    /**
     * @return iterable<string, array{string, FinishReasonCase}>
     */
    public static function provideStreamedFinishReasons(): iterable
    {
        yield 'stop' => ['stop', FinishReasonCase::STOP];
        yield 'length' => ['length', FinishReasonCase::LENGTH];
        yield 'content_filter' => ['content_filter', FinishReasonCase::CONTENT_FILTER];
    }

    public function testStreamingEmitsFinishReasonAfterTheToolCallItTerminates()
    {
        $converter = new ResultConverter();

        $events = [
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [['id' => 'call_1', 'function' => ['name' => 'get_weather', 'arguments' => '{}']]]]]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'tool_calls']]],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $chunks = iterator_to_array($streamResult->getContent());

        $this->assertCount(4, $chunks);
        $this->assertInstanceOf(ToolCallStart::class, $chunks[0]);
        $this->assertInstanceOf(ToolInputDelta::class, $chunks[1]);
        $this->assertSame('{}', $chunks[1]->getPartialJson());
        $this->assertInstanceOf(ToolCallComplete::class, $chunks[2]);
        $this->assertInstanceOf(MetadataDelta::class, $chunks[3]);
        $this->assertSame(FinishReasonCase::TOOL_CALL, $chunks[3]->getValue()->getCase());
    }

    public function testStreamingCompletesToolCallsWithStopFinishReason()
    {
        $converter = new ResultConverter();

        $events = [
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [['id' => 'call_1', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Berlin"}']]]]]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']]],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $chunks = iterator_to_array($streamResult->getContent());

        $this->assertCount(4, $chunks);
        $this->assertInstanceOf(ToolCallStart::class, $chunks[0]);
        $this->assertInstanceOf(ToolInputDelta::class, $chunks[1]);
        $this->assertSame('{"city":"Berlin"}', $chunks[1]->getPartialJson());
        $this->assertInstanceOf(ToolCallComplete::class, $chunks[2]);

        $completed = $chunks[2]->getToolCalls();
        $this->assertCount(1, $completed);
        $this->assertSame('call_1', $completed[0]->getId());
        $this->assertSame('get_weather', $completed[0]->getName());
        $this->assertSame(['city' => 'Berlin'], $completed[0]->getArguments());

        $this->assertInstanceOf(MetadataDelta::class, $chunks[3]);
        $this->assertSame(FinishReasonCase::STOP, $chunks[3]->getValue()->getCase());
        $this->assertSame('stop', $chunks[3]->getValue()->getRaw());
    }

    public function testStreamingCompletesToolCallsOnceWhenTheFinishReasonIsRepeated()
    {
        $converter = new ResultConverter();

        // OpenRouter repeats the terminal choice, finish_reason included, on the trailing usage chunk.
        $events = [
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['index' => 0, 'id' => 'call_a', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Paris"}']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [
                ['index' => 1, 'id' => 'call_b', 'type' => 'function', 'function' => ['name' => 'get_time', 'arguments' => '{"tz":"CET"}']],
            ]]]]],
            ['choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'content' => ''], 'finish_reason' => 'tool_calls']]],
            [
                'choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'content' => ''], 'finish_reason' => 'tool_calls']],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
            ],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $chunks = iterator_to_array($streamResult->getContent(), false);

        $toolCallCompletes = array_values(array_filter($chunks, static fn ($c) => $c instanceof ToolCallComplete));
        $this->assertCount(1, $toolCallCompletes);

        $completed = $toolCallCompletes[0]->getToolCalls();
        $this->assertCount(2, $completed);
        $this->assertSame('call_a', $completed[0]->getId());
        $this->assertSame(['city' => 'Paris'], $completed[0]->getArguments());
        $this->assertSame('call_b', $completed[1]->getId());
        $this->assertSame(['tz' => 'CET'], $completed[1]->getArguments());
    }

    #[DataProvider('provideToolCallArgumentsCutByLength')]
    public function testStreamingThrowsMaxOutputTokensExceptionWhenLengthFinishReasonCutsAToolCall(string $arguments)
    {
        $converter = new ResultConverter();

        $events = [
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [['id' => 'call_1', 'function' => ['name' => 'get_weather', 'arguments' => $arguments]]]]]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'length']]],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $this->expectException(MaxOutputTokensException::class);
        $this->expectExceptionMessage('Model truncated the response inside a tool call after reaching the output token limit.');

        foreach ($streamResult->getContent() as $chunk) {
            $this->assertNotInstanceOf(ToolCallComplete::class, $chunk);
        }
    }

    public function testStreamingThrowsMalformedToolCallExceptionWhenArgumentsAreBrokenOnAToolCallsFinishReason()
    {
        $converter = new ResultConverter();

        $events = [
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [['id' => 'call_1', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Ber']]]]]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'tool_calls']]],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $this->expectException(MalformedToolCallException::class);
        $this->expectExceptionMessage('Model returned malformed JSON arguments for the "get_weather" tool');

        iterator_to_array($streamResult->getContent());
    }

    public function testStreamingEmitsFinishReasonAfterTheContentOfTheChunkThatCarriedIt()
    {
        $converter = new ResultConverter();

        // Mistral and other compatible providers bundle the final content token with the finish_reason.
        $events = [
            ['choices' => [['index' => 0, 'delta' => ['content' => 'Hel']]]],
            ['choices' => [['index' => 0, 'delta' => ['content' => 'lo!'], 'finish_reason' => 'stop']]],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);

        $chunks = iterator_to_array($streamResult->getContent());

        $this->assertCount(3, $chunks);
        $this->assertInstanceOf(TextDelta::class, $chunks[0]);
        $this->assertInstanceOf(TextDelta::class, $chunks[1]);
        $this->assertSame('lo!', $chunks[1]->getText());
        $this->assertInstanceOf(MetadataDelta::class, $chunks[2]);
    }

    public function testStreamingPromotesFinishReasonToResultMetadata()
    {
        $events = [
            ['choices' => [['index' => 0, 'delta' => ['content' => 'Hello']]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'length']]],
        ];

        $deferredResult = new DeferredResult(
            new ResultConverter(),
            new InMemoryRawResult([], $events, $this->httpResponseStub()),
            ['stream' => true],
        );

        $chunks = iterator_to_array($deferredResult->asStream());

        $this->assertCount(1, $chunks);
        $this->assertInstanceOf(TextDelta::class, $chunks[0]);
        $this->assertSame('Hello', $chunks[0]->getText());
        $this->assertTrue($deferredResult->getMetadata()->has('finish_reason'));

        $finishReason = $deferredResult->getMetadata()->get('finish_reason');
        $this->assertInstanceOf(FinishReason::class, $finishReason);
        $this->assertTrue($finishReason->is(FinishReasonCase::LENGTH));
        $this->assertSame('length', $finishReason->getRaw());
    }

    public function testStreamingEmitsFinishReasonOnlyOnceWithUsageOnlyFinalChunk()
    {
        $converter = new ResultConverter();

        $events = [
            ['choices' => [['index' => 0, 'delta' => ['content' => 'Hi']]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']]],
            ['choices' => [], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]],
        ];

        $streamResult = $converter->convert(new InMemoryRawResult([], $events, $this->httpResponseStub()), ['stream' => true]);
        $chunks = iterator_to_array($streamResult->getContent());

        $metadataDeltas = array_values(array_filter($chunks, static fn (DeltaInterface $delta) => $delta instanceof MetadataDelta));
        $this->assertCount(1, $metadataDeltas);
        $this->assertSame(FinishReasonCase::STOP, $metadataDeltas[0]->getValue()->getCase());
    }

    public function testBufferedResultCarriesFinishReasonMetadata()
    {
        $converter = new ResultConverter();

        $data = [
            'choices' => [
                ['index' => 0, 'finish_reason' => 'length', 'message' => ['role' => 'assistant', 'content' => 'Truncated']],
            ],
        ];

        $result = $converter->convert(new InMemoryRawResult($data, [], $this->httpResponseStub()));

        $finishReason = $result->getMetadata()->get('finish_reason');
        $this->assertInstanceOf(FinishReason::class, $finishReason);
        $this->assertTrue($finishReason->is(FinishReasonCase::LENGTH));
        $this->assertSame('length', $finishReason->getRaw());
    }

    private function createResponse(string $body, int $statusCode): ResponseInterface
    {
        return (new MockHttpClient(new MockResponse($body, ['http_code' => $statusCode])))->request('POST', 'https://api.example.com/v1/chat/completions');
    }

    private function httpResponseStub(): object
    {
        return new class {
            public function getStatusCode(): int
            {
                return 200;
            }
        };
    }
}
