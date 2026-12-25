<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Gemini\Tests\Gemini;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Gemini\Batch\JobClient;
use Symfony\AI\Platform\Bridge\Gemini\Gemini\ResultConverter;
use Symfony\AI\Platform\Exception\ExceedContextSizeException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\FinishReason\FinishReason;
use Symfony\AI\Platform\FinishReason\FinishReasonCase;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\JobResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\BinaryDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ChoiceDelta;
use Symfony\AI\Platform\Result\Stream\Delta\MetadataDelta;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingStart;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\TokenUsage\StreamListener as TokenUsageStreamListener;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Oskar Stark <oskar@php.com>
 */
final class ResultConverterTest extends TestCase
{
    public function testConvertThrowsExceptionWithDetailedErrorInformation()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(403);
        $httpResponse->method('toArray')->willReturn([
            'error' => [
                'code' => 403,
                'status' => 'PERMISSION_DENIED',
                'message' => 'The caller does not have permission.',
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Error "403" - "PERMISSION_DENIED": "The caller does not have permission.".');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testConvertThrowsExceedContextSizeExceptionOnContextOverflow()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(400);
        $httpResponse->method('getContent')->willReturn(json_encode([
            'error' => [
                'code' => 400,
                'status' => 'INVALID_ARGUMENT',
                'message' => 'The input token count (1294145) exceeds the maximum number of tokens allowed (1048576).',
            ],
        ]));

        $this->expectException(ExceedContextSizeException::class);
        $this->expectExceptionMessage('exceeds the maximum number of tokens allowed');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testReturnsMultiPartIfMultipleContentPartsAreGiven()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);
        $httpResponse->method('toArray')->willReturn([
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            [
                                'text' => 'foo',
                            ],
                            [
                                'functionCall' => [
                                    'id' => '1234',
                                    'name' => 'some_tool',
                                    'args' => [],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));
        $this->assertInstanceOf(MultiPartResult::class, $result);
        $this->assertCount(2, $result->getContent());
        $this->assertInstanceOf(ToolCallResult::class, $result->getContent()[1]);
        $toolCall = $result->getContent()[1]->getContent()[0];
        $this->assertInstanceOf(ToolCall::class, $toolCall);
        $this->assertSame('1234', $toolCall->getId());
    }

    public function testConvertExposesFinishReasonAsMetadata()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);
        $httpResponse->method('toArray')->willReturn([
            'candidates' => [
                [
                    'content' => ['parts' => [['text' => 'Truncated']]],
                    'finishReason' => 'MAX_TOKENS',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $finishReason = $result->getMetadata()->get('finish_reason');
        $this->assertInstanceOf(FinishReason::class, $finishReason);
        $this->assertTrue($finishReason->is(FinishReasonCase::LENGTH));
        $this->assertSame('MAX_TOKENS', $finishReason->getRaw());
    }

    public function testConvertNormalizesGeminiSpecificFinishReasonToOther()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);
        $httpResponse->method('toArray')->willReturn([
            'candidates' => [
                [
                    'content' => ['parts' => [['text' => 'Quoted']]],
                    'finishReason' => 'RECITATION',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $finishReason = $result->getMetadata()->get('finish_reason');
        $this->assertTrue($finishReason->is(FinishReasonCase::OTHER));
        $this->assertSame('RECITATION', $finishReason->getRaw());
    }

    public function testConvertsInlineDataToBinaryResult()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);
        $image = Image::fromFile(\dirname(__DIR__, 7).'/fixtures/image.jpg');
        $httpResponse->method('toArray')->willReturn([
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            [
                                'inlineData' => [
                                    'mimeType' => 'image/jpeg',
                                    'data' => $image->asBase64(),
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));
        $this->assertInstanceOf(BinaryResult::class, $result);
        $this->assertSame($image->asBinary(), $result->getContent());
        $this->assertSame('image/jpeg', $result->getMimeType());
        $this->assertSame($image->asDataUrl(), $result->toDataUri());
    }

    public function testConvertsInlineDataWithoutMimeTypeToBinaryResult()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);
        $image = Image::fromFile(\dirname(__DIR__, 7).'/fixtures/image.jpg');
        $httpResponse->method('toArray')->willReturn([
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            [
                                'inlineData' => [
                                    'data' => $image->asBase64(),
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));
        $this->assertInstanceOf(BinaryResult::class, $result);
        $this->assertSame($image->asBinary(), $result->getContent());
        $this->assertNull($result->getMimeType());
    }

    public function testConvertsThoughtPartToThinkingResult()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);
        $httpResponse->method('toArray')->willReturn([
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            ['text' => 'Reasoning step.', 'thought' => true, 'thoughtSignature' => 'sig_abc'],
                            ['text' => 'Final answer.'],
                        ],
                    ],
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();
        $this->assertCount(2, $parts);
        $this->assertInstanceOf(ThinkingResult::class, $parts[0]);
        $this->assertSame('Reasoning step.', $parts[0]->getContent());
        $this->assertSame('sig_abc', $parts[0]->getSignature());
    }

    public function testConvertsSignedTextPartCarriesSignature()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);
        $httpResponse->method('toArray')->willReturn([
            'candidates' => [
                ['content' => ['parts' => [
                    ['text' => 'Signed visible text.', 'thoughtSignature' => 'sig_text'],
                ]]],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertSame('Signed visible text.', $result->getContent());
        $this->assertSame('sig_text', $result->getSignature());
    }

    public function testConvertsSignedFunctionCallCarriesSignature()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);
        $httpResponse->method('toArray')->willReturn([
            'candidates' => [
                ['content' => ['parts' => [
                    ['functionCall' => ['id' => 'id1', 'name' => 'run', 'args' => ['x' => 1]], 'thoughtSignature' => 'sig_call'],
                ]]],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(ToolCallResult::class, $result);
        $toolCalls = $result->getContent();
        $this->assertCount(1, $toolCalls);
        $this->assertSame('sig_call', $toolCalls[0]->getSignature());
    }

    public function testConvertReturnsEmptyTextResultForCandidateWithoutContentParts()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);
        // Gemini occasionally returns a valid completion with a terminal finish reason but no
        // content parts, e.g. an empty message after a tool result.
        $httpResponse->method('toArray')->willReturn([
            'candidates' => [
                [
                    'content' => ['role' => 'model'],
                    'finishReason' => 'STOP',
                ],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertSame('', $result->getContent());
        $this->assertTrue($result->getMetadata()->get('finish_reason')->is(FinishReasonCase::STOP));
    }

    public function testConvertThrowsWhenResponseContainsNoCandidates()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);
        $httpResponse->method('toArray')->willReturn([
            'candidates' => [],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Response does not contain any content.');

        $converter->convert(new RawHttpResult($httpResponse));
    }

    public function testConvertCoercesEmptyStringToolCallArgumentsToNull()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);
        // Gemini emits empty strings for optional object properties it has no value for; empty
        // strings inside list arguments are legitimate values and must be preserved.
        $httpResponse->method('toArray')->willReturn([
            'candidates' => [
                ['content' => ['parts' => [
                    ['functionCall' => ['name' => 'search', 'args' => [
                        'query' => 'Symfony',
                        'departureDate' => '',
                        'nested' => ['since' => ''],
                        'tags' => ['a', '', 'b'],
                    ]]],
                ]]],
            ],
        ]);

        $result = $converter->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(ToolCallResult::class, $result);
        $arguments = $result->getContent()[0]->getArguments();
        $this->assertSame('Symfony', $arguments['query']);
        $this->assertNull($arguments['departureDate']);
        $this->assertNull($arguments['nested']['since']);
        $this->assertSame(['a', '', 'b'], $arguments['tags']);
    }

    public function testStreamConvertsSingleThoughtPartToThinkingDelta()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $rawResult = $this->createMock(RawResultInterface::class);
        $rawResult->method('getObject')->willReturn($httpResponse);
        // A thinking-enabled model streams thought parts, which convertChoice() turns into a
        // ThinkingResult; the stream frames it with ThinkingStart and ThinkingComplete boundaries.
        $rawResult->method('getDataStream')->willReturn((static function (): \Generator {
            yield [
                'candidates' => [
                    ['content' => ['parts' => [
                        ['text' => 'Let me think.', 'thought' => true, 'thoughtSignature' => 'sig_1'],
                    ]]],
                ],
            ];
        })());

        $result = $converter->convert($rawResult, ['stream' => true]);
        $items = iterator_to_array($result->getContent());

        $this->assertCount(3, $items);
        $this->assertInstanceOf(ThinkingStart::class, $items[0]);
        $this->assertInstanceOf(ThinkingDelta::class, $items[1]);
        $this->assertSame('Let me think.', $items[1]->getThinking());
        $this->assertInstanceOf(ThinkingComplete::class, $items[2]);
        $this->assertSame('Let me think.', $items[2]->getThinking());
        $this->assertSame('sig_1', $items[2]->getSignature());
    }

    public function testStreamExpandsMultiPartCandidateIntoDeltas()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $rawResult = $this->createMock(RawResultInterface::class);
        $rawResult->method('getObject')->willReturn($httpResponse);
        // A candidate with several parts (thought + text) is a MultiPartResult; the thought is framed
        // with ThinkingStart / ThinkingComplete and the text follows as a TextDelta.
        $rawResult->method('getDataStream')->willReturn((static function (): \Generator {
            yield [
                'candidates' => [
                    ['content' => ['parts' => [
                        ['text' => 'Reasoning.', 'thought' => true],
                        ['text' => 'Final answer.'],
                    ]]],
                ],
            ];
        })());

        $result = $converter->convert($rawResult, ['stream' => true]);
        $items = iterator_to_array($result->getContent());

        $this->assertCount(4, $items);
        $this->assertInstanceOf(ThinkingStart::class, $items[0]);
        $this->assertInstanceOf(ThinkingDelta::class, $items[1]);
        $this->assertSame('Reasoning.', $items[1]->getThinking());
        $this->assertInstanceOf(ThinkingComplete::class, $items[2]);
        $this->assertSame('Reasoning.', $items[2]->getThinking());
        $this->assertInstanceOf(TextDelta::class, $items[3]);
        $this->assertSame('Final answer.', $items[3]->getText());
    }

    public function testStreamFramesThoughtPartsSplitAcrossChunksWithSingleBoundaryPair()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $rawResult = $this->createMock(RawResultInterface::class);
        $rawResult->method('getObject')->willReturn($httpResponse);
        // Gemini splits a thinking block across several chunks before the answer; the boundary logic
        // must emit a single ThinkingStart, one ThinkingDelta per chunk, and one ThinkingComplete
        // whose accumulated text is the concatenation, then the answer as a TextDelta.
        $rawResult->method('getDataStream')->willReturn((static function (): \Generator {
            yield [
                'candidates' => [
                    ['content' => ['parts' => [
                        ['text' => 'First thought. ', 'thought' => true],
                    ]]],
                ],
            ];
            yield [
                'candidates' => [
                    ['content' => ['parts' => [
                        ['text' => 'Second thought.', 'thought' => true, 'thoughtSignature' => 'sig_final'],
                    ]]],
                ],
            ];
            yield [
                'candidates' => [
                    ['content' => ['parts' => [
                        ['text' => 'The answer.'],
                    ]]],
                ],
            ];
        })());

        $result = $converter->convert($rawResult, ['stream' => true]);
        $items = iterator_to_array($result->getContent());

        $this->assertCount(5, $items);
        $this->assertInstanceOf(ThinkingStart::class, $items[0]);
        $this->assertInstanceOf(ThinkingDelta::class, $items[1]);
        $this->assertSame('First thought. ', $items[1]->getThinking());
        $this->assertInstanceOf(ThinkingDelta::class, $items[2]);
        $this->assertSame('Second thought.', $items[2]->getThinking());
        $this->assertInstanceOf(ThinkingComplete::class, $items[3]);
        $this->assertSame('First thought. Second thought.', $items[3]->getThinking());
        $this->assertSame('sig_final', $items[3]->getSignature());
        $this->assertInstanceOf(TextDelta::class, $items[4]);
        $this->assertSame('The answer.', $items[4]->getText());
    }

    public function testStreamExpandsToolCallWithTextIntoDeltas()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $rawResult = $this->createMock(RawResultInterface::class);
        $rawResult->method('getObject')->willReturn($httpResponse);
        $rawResult->method('getDataStream')->willReturn((static function (): \Generator {
            yield [
                'candidates' => [
                    ['content' => ['parts' => [
                        ['text' => 'Calling tool.'],
                        ['functionCall' => ['name' => 'search', 'args' => ['q' => 'x']]],
                    ]]],
                ],
            ];
        })());

        $result = $converter->convert($rawResult, ['stream' => true]);
        $items = iterator_to_array($result->getContent());

        $this->assertCount(2, $items);
        $this->assertInstanceOf(TextDelta::class, $items[0]);
        $this->assertSame('Calling tool.', $items[0]->getText());
        $this->assertInstanceOf(ToolCallComplete::class, $items[1]);
        $this->assertSame('search', $items[1]->getToolCalls()[0]->getName());
    }

    public function testStreamBatchesParallelToolCallsIntoASingleCompletion()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $rawResult = $this->createMock(RawResultInterface::class);
        $rawResult->method('getObject')->willReturn($httpResponse);
        $rawResult->method('getDataStream')->willReturn((static function (): \Generator {
            yield [
                'candidates' => [
                    ['content' => ['parts' => [
                        ['functionCall' => ['id' => 'call_1', 'name' => 'search', 'args' => ['q' => 'x']]],
                        ['text' => 'and now the weather', 'thought' => true, 'thoughtSignature' => 'sig'],
                        ['functionCall' => ['id' => 'call_2', 'name' => 'weather', 'args' => ['city' => 'Berlin']]],
                    ]]],
                ],
            ];
        })());

        $items = iterator_to_array($converter->convert($rawResult, ['stream' => true])->getContent());

        $this->assertInstanceOf(ToolCallStart::class, $items[0]);
        $this->assertSame('call_1', $items[0]->getId());
        $this->assertInstanceOf(ThinkingStart::class, $items[1]);
        $this->assertInstanceOf(ThinkingDelta::class, $items[2]);
        $this->assertInstanceOf(ThinkingComplete::class, $items[3]);
        $this->assertInstanceOf(ToolCallStart::class, $items[4]);
        $this->assertSame('call_2', $items[4]->getId());

        // Both calls arrive as one batch, instead of one completion per functionCall part
        $this->assertInstanceOf(ToolCallComplete::class, $items[5]);
        $toolCalls = $items[5]->getToolCalls();
        $this->assertCount(2, $toolCalls);
        $this->assertSame('call_1', $toolCalls[0]->getId());
        $this->assertSame('call_2', $toolCalls[1]->getId());
        $this->assertCount(6, $items);
    }

    public function testStreamOmitsToolCallStartForUnidentifiedCalls()
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $rawResult = $this->createMock(RawResultInterface::class);
        $rawResult->method('getObject')->willReturn($httpResponse);
        $rawResult->method('getDataStream')->willReturn((static function (): \Generator {
            yield ['candidates' => [['content' => ['parts' => [['functionCall' => ['name' => 'search', 'args' => []]]]]]]];
        })());

        $items = iterator_to_array($converter->convert($rawResult, ['stream' => true])->getContent());

        $this->assertCount(1, $items);
        $this->assertInstanceOf(ToolCallComplete::class, $items[0]);
        $this->assertSame('', $items[0]->getToolCalls()[0]->getId());
    }

    public function testConvertToolCallWithoutArguments()
    {
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);
        // "args" is optional in a functionCall part.
        $httpResponse->method('toArray')->willReturn([
            'candidates' => [
                ['content' => ['parts' => [['functionCall' => ['id' => 'call_1', 'name' => 'get_time']]]]],
            ],
        ]);

        $result = (new ResultConverter())->convert(new RawHttpResult($httpResponse));

        $this->assertInstanceOf(ToolCallResult::class, $result);
        $this->assertSame('get_time', $result->getContent()[0]->getName());
        $this->assertSame([], $result->getContent()[0]->getArguments());
    }

    public function testStreamToolCallWithoutArguments()
    {
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $rawResult = $this->createStub(RawResultInterface::class);
        $rawResult->method('getObject')->willReturn($httpResponse);
        $rawResult->method('getDataStream')->willReturn((static function (): \Generator {
            yield ['candidates' => [['content' => ['parts' => [['functionCall' => ['id' => 'call_1', 'name' => 'get_time']]]]]]];
        })());

        $items = iterator_to_array((new ResultConverter())->convert($rawResult, ['stream' => true])->getContent());

        $this->assertInstanceOf(ToolCallComplete::class, $items[1]);
        $this->assertSame('get_time', $items[1]->getToolCalls()[0]->getName());
        $this->assertSame([], $items[1]->getToolCalls()[0]->getArguments());
    }

    public function testStreamSkipsCandidatesWithoutContentParts()
    {
        $converter = new ResultConverter();

        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $rawResult = $this->createMock(RawResultInterface::class);
        $rawResult->method('getObject')->willReturn($httpResponse);
        $rawResult->method('getDataStream')->willReturn(
            (static function (): \Generator {
                yield [
                    'candidates' => [
                        [
                            'content' => [
                                'parts' => [
                                    ['text' => 'Hello'],
                                ],
                            ],
                        ],
                    ],
                ];
                yield [
                    'candidates' => [
                        [
                            'finishReason' => 'STOP',
                        ],
                    ],
                ];
                yield [
                    'usageMetadata' => [
                        'promptTokenCount' => 10,
                        'candidatesTokenCount' => 5,
                    ],
                ];
            })(),
        );

        $result = $converter->convert($rawResult, ['stream' => true]);

        $this->assertInstanceOf(StreamResult::class, $result);

        $items = iterator_to_array($result->getContent());
        $this->assertCount(3, $items);
        $this->assertInstanceOf(TextDelta::class, $items[0]);
        $this->assertSame('Hello', $items[0]->getText());

        // The candidate-less usage chunk still reports its token usage.
        $this->assertInstanceOf(TokenUsageInterface::class, $items[1]);
        $this->assertSame(10, $items[1]->getPromptTokens());
        $this->assertSame(5, $items[1]->getCompletionTokens());

        // The content-less candidate is skipped, but still contributes its finish reason.
        $this->assertInstanceOf(MetadataDelta::class, $items[2]);
        $this->assertSame('finish_reason', $items[2]->getKey());
        $this->assertTrue($items[2]->getValue()->is(FinishReasonCase::STOP));
        $this->assertSame('STOP', $items[2]->getValue()->getRaw());
    }

    /**
     * @param array<string, mixed> $chunk
     * @param array<string, mixed> $expectedPayload
     */
    #[DataProvider('streamDeltaProvider')]
    public function testStreamConvertsChoicesToDeltas(array $chunk, string $expectedClass, array $expectedPayload)
    {
        $converter = new ResultConverter();
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $rawResult = $this->createMock(RawResultInterface::class);
        $rawResult->method('getObject')->willReturn($httpResponse);
        $rawResult->method('getDataStream')->willReturn((static function () use ($chunk): \Generator {
            yield $chunk;
        })());

        $result = $converter->convert($rawResult, ['stream' => true]);
        $items = iterator_to_array($result->getContent());

        // An identified tool call is announced at its position and completed at the end of the stream.
        if (ToolCallComplete::class === $expectedClass) {
            $this->assertCount(2, $items);
            $this->assertInstanceOf(ToolCallStart::class, $items[0]);
            $this->assertSame($expectedPayload['id'], $items[0]->getId());
            $this->assertSame($expectedPayload['name'], $items[0]->getName());
            $this->assertInstanceOf(ToolCallComplete::class, $items[1]);
            $this->assertSame($expectedPayload['id'], $items[1]->getToolCalls()[0]->getId());
            $this->assertSame($expectedPayload['name'], $items[1]->getToolCalls()[0]->getName());

            return;
        }

        $this->assertCount(1, $items);
        $this->assertInstanceOf($expectedClass, $items[0]);

        if (TextDelta::class === $expectedClass) {
            $this->assertSame($expectedPayload['text'], $items[0]->getText());

            return;
        }

        if (BinaryDelta::class === $expectedClass) {
            $this->assertSame($expectedPayload['data'], $items[0]->getData());
            $this->assertSame($expectedPayload['mimeType'], $items[0]->getMimeType());

            return;
        }

        if (ChoiceDelta::class === $expectedClass) {
            $this->assertCount(2, $items[0]->getDeltas());
            $this->assertInstanceOf(TextDelta::class, $items[0]->getDeltas()[0]);
            $this->assertInstanceOf(ToolCallComplete::class, $items[0]->getDeltas()[1]);

            return;
        }

        $this->fail(\sprintf('Unexpected expected class "%s".', $expectedClass));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: class-string, 2: array<string, mixed>}>
     */
    public static function streamDeltaProvider(): iterable
    {
        yield 'text' => [[
            'candidates' => [[
                'content' => [
                    'parts' => [['text' => 'Hello']],
                ],
            ]],
        ], TextDelta::class, ['text' => 'Hello']];

        yield 'binary' => [[
            'candidates' => [[
                'content' => [
                    'parts' => [[
                        'inlineData' => [
                            'data' => 'SGVsbG8=',
                            'mimeType' => 'text/plain',
                        ],
                    ]],
                ],
            ]],
        ], BinaryDelta::class, ['data' => 'Hello', 'mimeType' => 'text/plain']];

        yield 'tool call' => [[
            'candidates' => [[
                'content' => [
                    'parts' => [[
                        'functionCall' => [
                            'id' => 'call_1',
                            'name' => 'tool',
                            'args' => [],
                        ],
                    ]],
                ],
            ]],
        ], ToolCallComplete::class, ['id' => 'call_1', 'name' => 'tool']];

        yield 'choice' => [[
            'candidates' => [
                [
                    'content' => [
                        'parts' => [['text' => 'Hello']],
                    ],
                ],
                [
                    'content' => [
                        'parts' => [[
                            'functionCall' => [
                                'id' => 'call_1',
                                'name' => 'tool',
                                'args' => [],
                            ],
                        ]],
                    ],
                ],
            ],
        ], ChoiceDelta::class, []];
    }

    public function testStreamYieldsTokenUsageOnceFromTheLastChunk()
    {
        $items = iterator_to_array($this->createThinkingStreamResult()->getContent(), false);

        $tokenUsages = array_values(array_filter($items, static fn (object $item): bool => $item instanceof TokenUsageInterface));
        $this->assertCount(1, $tokenUsages);
        $this->assertSame(13, $tokenUsages[0]->getPromptTokens());
        $this->assertSame(40, $tokenUsages[0]->getCompletionTokens());
        $this->assertSame(320, $tokenUsages[0]->getThinkingTokens());
        $this->assertSame(373, $tokenUsages[0]->getTotalTokens());
        $this->assertSame('gemini-3.7-flash', $tokenUsages[0]->getModel());

        $this->assertInstanceOf(TokenUsageInterface::class, $items[\count($items) - 2]);
        $this->assertInstanceOf(MetadataDelta::class, $items[\count($items) - 1]);
    }

    public function testStreamReportsTheFinalTokenUsageInTheResultMetadata()
    {
        $result = $this->createThinkingStreamResult();
        $result->addListener(new TokenUsageStreamListener());

        iterator_to_array($result->getContent(), false);

        $tokenUsage = $result->getMetadata()->get('token_usage');
        $this->assertInstanceOf(TokenUsageInterface::class, $tokenUsage);
        $this->assertSame(13, $tokenUsage->getPromptTokens());
        $this->assertSame(40, $tokenUsage->getCompletionTokens());
        $this->assertSame(320, $tokenUsage->getThinkingTokens());
        $this->assertSame(373, $tokenUsage->getTotalTokens());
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

    public function testABatchInvocationIsAnsweredWithTheHandleOfTheBatch()
    {
        $response = (new MockHttpClient(new JsonMockResponse(['name' => 'batches/123', 'metadata' => ['state' => 'BATCH_STATE_PENDING']])))->request('GET', 'https://example.com');

        $result = (new ResultConverter('my-gemini'))->convert(new RawHttpResult($response), ['batch' => true]);

        $this->assertInstanceOf(JobResult::class, $result);
        $handle = $result->getContent();
        $this->assertSame('batches/123', $handle->getId());
        $this->assertSame('my-gemini', $handle->getProvider());
        $this->assertSame(JobClient::KIND, $handle->get('kind'));
    }

    public function testABatchInvocationWithoutABatchNameFails()
    {
        $response = (new MockHttpClient(new JsonMockResponse([])))->request('GET', 'https://example.com');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not contain a batch name');

        (new ResultConverter())->convert(new RawHttpResult($response), ['batch' => true]);
    }

    /**
     * Mirrors a live gemini-3.7-flash stream: every chunk repeats the cumulative usage so far.
     */
    private function createThinkingStreamResult(): StreamResult
    {
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(200);

        $rawResult = $this->createMock(RawResultInterface::class);
        $rawResult->method('getObject')->willReturn($httpResponse);
        $rawResult->method('getDataStream')->willReturn((static function (): \Generator {
            yield [
                'candidates' => [['content' => ['parts' => [['text' => 'Counting.', 'thought' => true]]]]],
                'modelVersion' => 'gemini-3.7-flash',
                'usageMetadata' => ['promptTokenCount' => 13, 'totalTokenCount' => 13],
            ];
            yield [
                'candidates' => [['content' => ['parts' => [['text' => '391 is']]]]],
                'modelVersion' => 'gemini-3.7-flash',
                'usageMetadata' => ['promptTokenCount' => 13, 'candidatesTokenCount' => 8, 'thoughtsTokenCount' => 320, 'totalTokenCount' => 341],
            ];
            yield [
                'candidates' => [['content' => ['parts' => [['text' => ' 17 times 23.']]]]],
                'modelVersion' => 'gemini-3.7-flash',
                'usageMetadata' => ['promptTokenCount' => 13, 'candidatesTokenCount' => 34, 'thoughtsTokenCount' => 320, 'totalTokenCount' => 367],
            ];
            yield [
                'candidates' => [['content' => ['parts' => [['text' => ' It is odd.']]], 'finishReason' => 'STOP']],
                'modelVersion' => 'gemini-3.7-flash',
                'usageMetadata' => ['promptTokenCount' => 13, 'candidatesTokenCount' => 40, 'thoughtsTokenCount' => 320, 'totalTokenCount' => 373],
            ];
        })());

        $result = (new ResultConverter())->convert($rawResult, ['stream' => true]);
        $this->assertInstanceOf(StreamResult::class, $result);

        return $result;
    }
}
