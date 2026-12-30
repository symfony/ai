<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\Execution;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Exception\CancellationException;
use Symfony\AI\Agent\Exception\LogicException;
use Symfony\AI\Agent\Exception\MissingResultException;
use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Execution\ExecutionStatus;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result as ResultUpdate;
use Symfony\AI\Agent\MockAgent;
use Symfony\AI\Agent\Toolbox\Exception\InvalidToolCallArgumentsException;
use Symfony\AI\Agent\Toolbox\Exception\ToolErrorException;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;
use Symfony\AI\Platform\Exception\ErrorCodeAwareInterface;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\UnexpectedResultTypeException;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\PartialObjectDelta;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;

final class ExecutionTest extends TestCase
{
    public function testExecutionIsAnExecutionInterface()
    {
        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new TextResult('Done'));
        });

        $this->assertInstanceOf(ExecutionInterface::class, $execution);
    }

    public function testMockAgentReturnsAnExecutionInterface()
    {
        $agent = new MockAgent(['Hello' => 'Hi']);

        $this->assertInstanceOf(ExecutionInterface::class, $agent->call('Hello'));
    }

    public function testGetResultReturnsTheFinalResult()
    {
        $result = new TextResult('Done');

        $execution = new Execution(static function () use ($result): \Generator {
            yield new Progress('model_request', 'Invoking model.');
            yield new ResultUpdate($result);
        });

        $this->assertSame($result, $execution->getResult());
    }

    public function testGetModelsDoesNotConsumeTheExecution()
    {
        $execution = new Execution(static function (): \Generator {
            yield new Progress(Progress::STAGE_MODEL_REQUEST, '', 'first-model');
            yield new ResultUpdate(new TextResult('Done'));
        });

        $this->assertSame([], $execution->getModels());
        $this->assertSame(ExecutionStatus::Pending, $execution->getStatus());
    }

    public function testGetModelsTracksRequestsAsTheExecutionIsConsumed()
    {
        $model = new class('other-model') extends Model {};
        $execution = new Execution(static function () use ($model): \Generator {
            yield new Progress(Progress::STAGE_MODEL_REQUEST, '', 'first-model');
            yield new Progress(Progress::STAGE_TOOL_CALL, '', 'not-a-model');
            yield new Progress(Progress::STAGE_MODEL_REQUEST, '', $model);
            yield new Progress(Progress::STAGE_MODEL_REQUEST, '', 'first-model');
            yield new Progress(Progress::STAGE_MODEL_REQUEST);
            yield new ResultUpdate(new TextResult('Done'));
        });

        $modelsAtRequest = [];
        foreach ($execution as $update) {
            if ($update instanceof Progress && Progress::STAGE_MODEL_REQUEST === $update->getStage()) {
                $modelsAtRequest[] = $execution->getModels();
            }
        }

        $this->assertSame('Done', $execution->asText());
        $this->assertSame([
            ['first-model'],
            ['first-model', $model],
            ['first-model', $model, 'first-model'],
            ['first-model', $model, 'first-model'],
        ], $modelsAtRequest);
        $this->assertSame(['first-model', $model, 'first-model'], $execution->getModels());
    }

    public function testGetMessagesReturnsTheMessagesOfTheResult()
    {
        $messages = new MessageBag(Message::ofUser('Hi'), Message::ofAssistant('Done'));

        $execution = new Execution(static function () use ($messages): \Generator {
            yield new ResultUpdate(new TextResult('Done'), static fn (): MessageBag => $messages);
        });

        $this->assertSame($messages, $execution->getMessages());
    }

    public function testGetMessagesThrowsWhenTheAgentDoesNotProvideThem()
    {
        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new TextResult('Done'));
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The agent did not provide the messages of its execution.');

        $execution->getMessages();
    }

    public function testItIsIterable()
    {
        $execution = new Execution(static function (): \Generator {
            yield new Progress('model_request', 'Invoking model.');
            yield new ResultUpdate(new TextResult('Done'));
        });

        $updates = iterator_to_array($execution, false);

        $this->assertCount(2, $updates);
        $this->assertInstanceOf(Progress::class, $updates[0]);
        $this->assertInstanceOf(ResultUpdate::class, $updates[1]);
    }

    public function testItInvokesTheRegisteredCallbacksWhileResolving()
    {
        $execution = new Execution(static function (): \Generator {
            yield new Progress('model_request', 'Invoking model.');
            yield new Progress('tool_call', 'Executing tool "clock".');
            yield new ResultUpdate(new TextResult('Done'));
        });

        $stages = [];
        $results = [];

        $execution
            ->onProgress(static function (Progress $progress) use (&$stages): void {
                $stages[] = $progress->getStage();
            })
            ->onResult(static function (ResultUpdate $update) use (&$results): void {
                $results[] = $update->getResult()->getContent();
            })
            ->getResult();

        $this->assertSame(['model_request', 'tool_call'], $stages);
        $this->assertSame(['Done'], $results);
    }

    public function testItInvokesTheRegisteredCallbacksHoweverItIsConsumed()
    {
        $factory = static function (): \Generator {
            yield new Progress('delta', 'Received a streamed delta.', new TextDelta('Hello'));
            yield new ResultUpdate(new TextResult('Hello'));
        };

        foreach (['iterate', 'stream'] as $mode) {
            $stages = [];
            $results = [];

            $execution = (new Execution($factory, true))
                ->onProgress(static function (Progress $progress) use (&$stages): void {
                    $stages[] = $progress->getStage();
                })
                ->onResult(static function (ResultUpdate $update) use (&$results): void {
                    $results[] = $update->getResult()->getContent();
                });

            iterator_to_array('iterate' === $mode ? $execution : $execution->asStream(), false);

            $this->assertSame(['delta'], $stages, $mode);
            $this->assertSame(['Hello'], $results, $mode);
        }
    }

    public function testItIsLazyAndOnlyRunsTheAgentWhenConsumed()
    {
        $state = new \ArrayObject(['runs' => 0]);

        $execution = new Execution(static function () use ($state): \Generator {
            ++$state['runs'];

            yield new ResultUpdate(new TextResult('Done'));
        });

        $this->assertSame(0, $state['runs']);

        $execution->getResult();

        $this->assertSame(1, $state['runs']);
    }

    public function testGetResultIsIdempotentAndDoesNotRerunTheAgent()
    {
        $result = new TextResult('Done');
        $state = new \ArrayObject(['runs' => 0]);

        $execution = new Execution(static function () use ($result, $state): \Generator {
            ++$state['runs'];

            yield new ResultUpdate($result);
        });

        $this->assertSame($result, $execution->getResult());
        $this->assertSame($result, $execution->getResult());
        $this->assertSame(1, $state['runs']);
    }

    public function testItThrowsWhenIteratedAfterBeingConsumed()
    {
        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new TextResult('Done'));
        });

        $execution->getResult();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The execution was already consumed. Call the agent again for a new execution.');

        iterator_to_array($execution);
    }

    public function testItCanBeCanceledBeforeConsumption()
    {
        $runs = 0;
        $execution = new Execution(static function () use (&$runs): \Generator {
            ++$runs;

            yield new ResultUpdate(new TextResult('Done'));
        });

        $execution->cancel();
        $execution->cancel();

        $this->assertSame([], iterator_to_array($execution, false));
        $this->assertSame(0, $runs);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The agent execution was canceled.');

        $execution->getResult();
    }

    public function testCancellationWithoutReason()
    {
        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new TextResult('Done'));
        });

        $execution->cancel();

        $exception = $this->catchCancellation($execution);
        $this->assertSame('The agent execution was canceled.', $exception->getMessage());
        $this->assertFalse($exception->hasReason());
        $this->assertNull($exception->getReason());
    }

    public function testCancellationReasonBeforeConsumption()
    {
        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new TextResult('Done'));
        });

        $execution->cancel('User pressed stop.');
        $this->assertSame(ExecutionStatus::Cancelled, $execution->getStatus());

        $exception = $this->catchCancellation($execution);
        $this->assertSame('The agent execution was canceled.', $exception->getMessage());
        $this->assertTrue($exception->hasReason());
        $this->assertSame('User pressed stop.', $exception->getReason());
    }

    public function testRepeatedCancellationPreservesTheFirstReason()
    {
        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new TextResult('Done'));
        });

        $execution->cancel('First reason');
        $execution->cancel('Second reason');

        $this->assertSame('First reason', $this->catchCancellation($execution)->getReason());
    }

    public function testCancellationReasonDuringStreaming()
    {
        $execution = new Execution(static function (): \Generator {
            yield new Progress('delta', 'Received a streamed delta.', new TextDelta('First'));
            yield new Progress('delta', 'Received a streamed delta.', new TextDelta('Second'));
            yield new ResultUpdate(new TextResult('FirstSecond'));
        }, true);

        $deltas = [];
        foreach ($execution->asTextStream() as $delta) {
            $deltas[] = $delta->getText();
            $execution->cancel('Time budget reached');
        }

        $this->assertSame(['First'], $deltas);
        $this->assertSame('Time budget reached', $this->catchCancellation($execution)->getReason());
    }

    public function testCancellationStopsAnActiveStreamWithoutProducingAResult()
    {
        $execution = new Execution(static function (): \Generator {
            yield new Progress('delta', 'Received a streamed delta.', new TextDelta('First'));
            yield new Progress('delta', 'Received a streamed delta.', new TextDelta('Second'));
            yield new ResultUpdate(new TextResult('FirstSecond'));
        }, true);

        $deltas = [];
        foreach ($execution->asStream() as $delta) {
            $this->assertInstanceOf(TextDelta::class, $delta);
            $deltas[] = $delta->getText();
            $execution->cancel();
        }

        $this->assertSame(['First'], $deltas);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The agent execution was canceled.');

        $execution->getResult();
    }

    public function testCancelAfterCompletionKeepsTheResult()
    {
        $result = new TextResult('Done');
        $execution = new Execution(static function () use ($result): \Generator {
            yield new ResultUpdate($result);
        });

        $this->assertSame($result, $execution->getResult());

        $execution->cancel();
        $execution->cancel();

        $this->assertSame($result, $execution->getResult());
    }

    public function testItActsAsTheResultItProduces()
    {
        $execution = new Execution(static function (): \Generator {
            yield new Progress('model_request', 'Invoking model.');
            yield new ResultUpdate(new TextResult('Hello world'));
        });

        $this->assertInstanceOf(ResultInterface::class, $execution);
        $this->assertSame('Hello world', $execution->getContent());
    }

    public function testStreamedGetContentYieldsTheDeltas()
    {
        $execution = new Execution(static function (): \Generator {
            yield new Progress('delta', 'Received a streamed delta.', new TextDelta('Hello '));
            yield new Progress('delta', 'Received a streamed delta.', new TextDelta('world'));
            yield new ResultUpdate(new TextResult('Hello world'));
        }, true);

        $text = '';
        foreach ($execution->getContent() as $delta) {
            $text .= $delta->getText();
        }

        $this->assertSame('Hello world', $text);
    }

    public function testItThrowsWhenNoResultIsProduced()
    {
        $execution = new Execution(static function (): \Generator {
            yield new Progress('model_request', 'Invoking model.');
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The agent execution finished without producing a result.');

        $execution->getResult();
    }

    public function testAsTextNarrowsToTheTextResult()
    {
        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new TextResult('Done'));
        });

        $this->assertSame('Done', $execution->asText());
    }

    public function testAsTextNarrowsAMultiPartResultToItsSingleTextPart()
    {
        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new MultiPartResult([
                new ObjectResult(new \stdClass()),
                new TextResult('Done'),
            ]));
        });

        $this->assertSame('Done', $execution->asText());
    }

    public function testAsObjectNarrowsToTheObjectResult()
    {
        $object = new \stdClass();

        $execution = new Execution(static function () use ($object): \Generator {
            yield new ResultUpdate(new ObjectResult($object));
        });

        $this->assertSame($object, $execution->asObject());
    }

    public function testAsBinaryAndAsDataUriNarrowToTheBinaryResult()
    {
        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new BinaryResult('audio-bytes', 'audio/mpeg'));
        });

        $this->assertSame('audio-bytes', $execution->asBinary());
        $this->assertSame('data:audio/mpeg;base64,'.base64_encode('audio-bytes'), $execution->asDataUri());
    }

    public function testAsFileWritesTheBinaryResult()
    {
        $path = tempnam(sys_get_temp_dir(), 'execution');

        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new BinaryResult('audio-bytes', 'audio/mpeg'));
        });

        try {
            $execution->asFile($path);

            $this->assertStringEqualsFile($path, 'audio-bytes');
        } finally {
            @unlink($path);
        }
    }

    public function testTypedAccessorsThrowOnAnUnexpectedResultType()
    {
        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new TextResult('Done'));
        });

        $this->expectException(UnexpectedResultTypeException::class);

        $execution->asObject();
    }

    public function testTypedAccessorsDriveTheExecutionOnce()
    {
        $runs = 0;

        $execution = new Execution(static function () use (&$runs): \Generator {
            ++$runs;

            yield new ResultUpdate(new TextResult('Done'));
        });

        $execution->asText();
        $execution->asText();

        $this->assertSame(1, $runs);
    }

    public function testAsStreamYieldsTheDeltasOfAStreamedExecution()
    {
        $execution = new Execution(static function (): \Generator {
            yield new Progress('model_request', 'Invoking model.');
            yield new Progress('delta', 'Received a streamed delta.', new TextDelta('Hello '));
            yield new Progress('delta', 'Received a streamed delta.', new TextDelta('world!'));
            yield new ResultUpdate(new TextResult('Hello world!'));
        }, true);

        $deltas = iterator_to_array($execution->asStream(), false);

        $this->assertCount(2, $deltas);
        $this->assertInstanceOf(TextDelta::class, $deltas[0]);
        $this->assertInstanceOf(TextDelta::class, $deltas[1]);
        $this->assertSame('Hello ', $deltas[0]->getText());
        $this->assertSame('world!', $deltas[1]->getText());
    }

    public function testAsTextStreamAndAsStreamedObjectFilterTheDeltas()
    {
        $object = new \stdClass();

        $execution = new Execution(static function () use ($object): \Generator {
            yield new Progress('delta', 'Received a streamed delta.', new TextDelta('{'));
            yield new Progress('delta', 'Received a streamed delta.', new PartialObjectDelta($object, '{'));
            yield new ResultUpdate(new TextResult('{'));
        }, true);

        $this->assertSame([$object], iterator_to_array($execution->asStreamedObject(), false));

        $execution = new Execution(static function () use ($object): \Generator {
            yield new Progress('delta', 'Received a streamed delta.', new TextDelta('{'));
            yield new Progress('delta', 'Received a streamed delta.', new PartialObjectDelta($object, '{'));
            yield new ResultUpdate(new TextResult('{'));
        }, true);

        $texts = iterator_to_array($execution->asTextStream(), false);

        $this->assertCount(1, $texts);
        $this->assertSame('{', $texts[0]->getText());
    }

    public function testAsObjectOnAStreamedExecutionReturnsTheFinalObject()
    {
        $object = new \stdClass();

        // mirrors a streamed structured output run: partial objects as deltas, the final object as result
        $execution = new Execution(static function () use ($object): \Generator {
            yield new Progress('delta', 'Received a streamed delta.', new TextDelta('{'));
            yield new Progress('delta', 'Received a streamed delta.', new PartialObjectDelta(new \stdClass(), '{'));
            yield new ResultUpdate(new ObjectResult($object));
        }, true);

        $this->assertSame($object, $execution->asObject());
    }

    public function testIsStreamed()
    {
        $factory = static fn (): \Generator => yield new ResultUpdate(new TextResult('Hello'));

        $this->assertFalse((new Execution($factory))->isStreamed());
        $this->assertTrue((new Execution($factory, true))->isStreamed());
    }

    public function testGetIdIsStableAcrossCalls()
    {
        $execution = new Execution(static fn (): \Generator => yield new ResultUpdate(new TextResult('Hello')));

        $this->assertSame($execution->getId(), $execution->getId());
        $execution->getResult();
        $this->assertTrue($execution->getId()->equals($execution->getId()));
    }

    public function testGetIdDiffersBetweenExecutions()
    {
        $factory = static fn (): \Generator => yield new ResultUpdate(new TextResult('Hello'));

        $this->assertFalse((new Execution($factory))->getId()->equals((new Execution($factory))->getId()));
    }

    public function testStatusIsPendingBeforeConsumption()
    {
        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new TextResult('Done'));
        });

        $this->assertSame(ExecutionStatus::Pending, $execution->getStatus());
        $this->assertSame([], $execution->getPendingToolCalls());
        $this->assertNull($execution->getError());
    }

    public function testStatusIsCompletedAfterTheResultWasRead()
    {
        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new TextResult('Done'));
        });

        $execution->getResult();

        $this->assertSame(ExecutionStatus::Completed, $execution->getStatus());
        $this->assertFalse($execution->isSuspended());
    }

    public function testStatusIsCancelledAfterCancel()
    {
        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new TextResult('Done'));
        });

        $execution->cancel();

        $this->assertSame(ExecutionStatus::Cancelled, $execution->getStatus());
    }

    public function testStatusIsFailedAfterTheFactoryThrows()
    {
        $execution = new Execution(static function (): \Generator {
            yield from [];

            throw new RuntimeException('Boom');
        });

        try {
            $execution->getResult();
            $this->fail('The execution should have thrown.');
        } catch (RuntimeException) {
        }

        $this->assertSame(ExecutionStatus::Failed, $execution->getStatus());
        $this->assertSame('Boom', $execution->getError());
        $this->assertSame([], $execution->getPendingToolCalls());
    }

    public function testErrorCodeIsNullWhenNotFailed()
    {
        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new TextResult('Done'));
        });

        $this->assertNull($execution->getErrorCode());

        $execution->getResult();

        $this->assertNull($execution->getErrorCode());
    }

    public function testErrorCodeComesFromAnErrorCodeAwareException()
    {
        $execution = new Execution(static function (): \Generator {
            yield from [];

            throw new CodedException('Quota exceeded');
        });

        try {
            $execution->getResult();
            $this->fail('The execution should have thrown.');
        } catch (RuntimeException) {
        }

        $this->assertSame('quota_exceeded', $execution->getErrorCode());
        $this->assertSame('Quota exceeded', $execution->getError());
    }

    public function testErrorCodeComesFromAPlatformException()
    {
        $execution = new Execution(static function (): \Generator {
            yield from [];

            throw new RateLimitExceededException(30);
        });

        $thrown = null;
        try {
            $execution->getResult();
        } catch (\Throwable $exception) {
            $thrown = $exception;
        }

        $this->assertInstanceOf(RateLimitExceededException::class, $thrown);
        $this->assertSame('rate_limit_exceeded', $execution->getErrorCode());
    }

    public function testErrorCodeIsNullForAPlainException()
    {
        $execution = new Execution(static function (): \Generator {
            yield from [];

            throw new RuntimeException('Boom');
        });

        try {
            $execution->getResult();
            $this->fail('The execution should have thrown.');
        } catch (RuntimeException) {
        }

        $this->assertNull($execution->getErrorCode());
        $this->assertSame('Boom', $execution->getError());
    }

    #[DataProvider('provideToolExceptions')]
    public function testErrorCodeOfAToolExceptionWithoutItsOwnCode(ToolExecutionExceptionInterface $exception)
    {
        $execution = new Execution(static function () use ($exception): \Generator {
            yield from [];

            throw $exception;
        });

        try {
            $execution->getResult();
            $this->fail('The execution should have thrown.');
        } catch (ToolExecutionExceptionInterface) {
        }

        $this->assertSame('tool_execution_failed', $execution->getErrorCode());
    }

    /**
     * @return iterable<string, array{ToolExecutionExceptionInterface}>
     */
    public static function provideToolExceptions(): iterable
    {
        yield 'tool error' => [new ToolErrorException('No such file.')];
        yield 'invalid arguments' => [new InvalidToolCallArgumentsException()];
    }

    public function testErrorCodeOfAToolExceptionWithItsOwnCodeIsKept()
    {
        $execution = new Execution(static function (): \Generator {
            yield from [];

            throw new CodedToolException('Quota exceeded');
        });

        try {
            $execution->getResult();
            $this->fail('The execution should have thrown.');
        } catch (ToolExecutionExceptionInterface) {
        }

        $this->assertSame('quota_exceeded', $execution->getErrorCode());
    }

    public function testStatusIsWaitingForInputWithPendingToolCalls()
    {
        $toolCall = new ToolCall('call_1', 'weather', []);
        $messages = new MessageBag(Message::ofUser('Weather?'), Message::ofAssistant(new ToolCallResult([$toolCall])));

        $execution = new Execution(static function () use ($toolCall, $messages): \Generator {
            yield new ResultUpdate(new ToolCallResult([$toolCall]), static fn (): MessageBag => $messages);
        });

        $execution->getResult();

        $this->assertSame(ExecutionStatus::WaitingForInput, $execution->getStatus());
        $this->assertTrue($execution->isSuspended());
        $this->assertCount(1, $execution->getPendingToolCalls());
    }

    public function testReadingTheAnswerOfASuspendedExecutionNamesTheSuspendedToolCalls()
    {
        $toolCall = (new ToolCall('call_1', 'delete_file', []))->suspend();

        $execution = new Execution(static function () use ($toolCall): \Generator {
            yield new ResultUpdate(new ToolCallResult([$toolCall]));
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The execution waits for a decision on the tool calls "delete_file"; approve, reject or fulfill them and call the agent again for its answer.');

        $execution->asObject();
    }

    public function testReadingTheAnswerOfUnansweredToolCallsKeepsTheTypeError()
    {
        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new ToolCallResult([new ToolCall('call_1', 'weather', [])]));
        });

        $this->expectException(UnexpectedResultTypeException::class);

        $execution->asText();
    }

    public function testTextNextToSuspendedToolCallsCanStillBeRead()
    {
        $toolCall = (new ToolCall('call_1', 'delete_file', []))->suspend();

        $execution = new Execution(static function () use ($toolCall): \Generator {
            yield new ResultUpdate(new MultiPartResult([new TextResult('Let me check.'), new ToolCallResult([$toolCall])]));
        });

        $this->assertSame('Let me check.', $execution->asText());
        $this->assertTrue($execution->isSuspended());
    }

    public function testStatusIsWaitingForInputWithToolCallsInAMultiPartResult()
    {
        $toolCall = new ToolCall('call_1', 'weather', []);

        $execution = new Execution(static function () use ($toolCall): \Generator {
            yield new ResultUpdate(new MultiPartResult([new TextResult('Let me check.'), new ToolCallResult([$toolCall])]));
        });

        $execution->getResult();

        $this->assertSame(ExecutionStatus::WaitingForInput, $execution->getStatus());
        $this->assertSame([$toolCall], $execution->getPendingToolCalls());
    }

    public function testPendingToolCallsOfAToolCallResultWithKeys()
    {
        $toolCall = new ToolCall('call_1', 'weather', []);

        $execution = new Execution(static function () use ($toolCall): \Generator {
            yield new ResultUpdate(new ToolCallResult(['call_1' => $toolCall]));
        });

        $execution->getResult();

        $this->assertSame(ExecutionStatus::WaitingForInput, $execution->getStatus());
        $this->assertSame([$toolCall], $execution->getPendingToolCalls());
    }

    public function testStatusDoesNotBuildTheMessages()
    {
        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new TextResult('Done'), static fn (): MessageBag => throw new RuntimeException('Messages built.'));
        });

        $execution->getResult();

        $this->assertSame(ExecutionStatus::Completed, $execution->getStatus());
        $this->assertSame([], $execution->getPendingToolCalls());
    }

    public function testStatusIsFailedWhenTheFactoryFinishesWithoutResult()
    {
        $execution = new Execution(static function (): \Generator {
            yield new Progress('model_request', 'Invoking model.');
        });

        try {
            $execution->getResult();
            $this->fail('The execution should have thrown.');
        } catch (MissingResultException) {
        }

        $this->assertSame(ExecutionStatus::Failed, $execution->getStatus());
        $this->assertSame('The agent execution finished without producing a result.', $execution->getError());
        $this->assertSame('finished_without_result', $execution->getErrorCode());
    }

    public function testStatusIsFailedWhenTheIterationStopsBeforeTheResult()
    {
        $execution = new Execution(static function (): \Generator {
            yield new Progress('model_request', 'Invoking model.');
            yield new ResultUpdate(new TextResult('Done'));
        });

        foreach ($execution as $update) {
            break;
        }

        $this->assertSame(ExecutionStatus::Failed, $execution->getStatus());
    }

    public function testAsStreamThrowsWhenTheExecutionIsNotStreamed()
    {
        $execution = new Execution(static function (): \Generator {
            yield new ResultUpdate(new TextResult('Done'));
        });

        $this->expectException(LogicException::class);

        $execution->asStream()->current();
    }

    private function catchCancellation(Execution $execution): CancellationException
    {
        try {
            $execution->getResult();
        } catch (CancellationException $exception) {
            return $exception;
        }

        $this->fail('Expected the execution to be canceled.');
    }
}

final class CodedException extends RuntimeException implements ErrorCodeAwareInterface
{
    public function getErrorCode(): string
    {
        return 'quota_exceeded';
    }
}

final class CodedToolException extends RuntimeException implements ErrorCodeAwareInterface, ToolExecutionExceptionInterface
{
    public function getErrorCode(): string
    {
        return 'quota_exceeded';
    }

    public function getToolCallResult(): string
    {
        return $this->getMessage();
    }
}
