<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\AgentAwareInterface;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Agent\Exception\MaxIterationsExceededException;
use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Execution\ExecutionStatus;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessor\ModelOverrideInputProcessor;
use Symfony\AI\Agent\InputProcessor\SystemPromptInputProcessor;
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Agent\Output;
use Symfony\AI\Agent\OutputProcessorInterface;
use Symfony\AI\Agent\Tests\Fixtures\MessageBagCapturingProcessor;
use Symfony\AI\Agent\Tests\Fixtures\Tool\ToolCustomException;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRoundExecuted;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRoundStarting;
use Symfony\AI\Agent\Toolbox\Event\ToolResultConverted;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;
use Symfony\AI\Agent\Toolbox\SequentialToolExecutor;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolExecution;
use Symfony\AI\Agent\Toolbox\ToolExecutorInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\Platform\Exception\InvalidArgumentException as PlatformInvalidArgumentException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlainConverter;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class AgentTest extends TestCase
{
    public function testConstructorInitializesWithDefaults()
    {
        $platform = $this->createMock(PlatformInterface::class);

        $agent = new Agent($platform, 'gpt-4o');

        $this->assertInstanceOf(AgentInterface::class, $agent);
    }

    public function testConstructorInitializesWithProcessors()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $inputProcessor = $this->createMock(InputProcessorInterface::class);
        $outputProcessor = $this->createMock(OutputProcessorInterface::class);

        $agent = new Agent($platform, 'gpt-4o', [$inputProcessor], [$outputProcessor]);

        $this->assertInstanceOf(AgentInterface::class, $agent);
    }

    public function testAgentExposesHisModel()
    {
        $platform = $this->createMock(PlatformInterface::class);

        $agent = new Agent($platform, 'gpt-4o');

        $this->assertSame('gpt-4o', $agent->getModel());
    }

    public function testCallInvokesPlatformWithModelInstance()
    {
        $model = new class('gpt-4o') extends Model {};
        $messages = new MessageBag(Message::ofUser('Hello'));
        $result = new TextResult('Hi');
        $response = new DeferredResult(new PlainConverter($result), $this->createStub(RawResultInterface::class), []);

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())
            ->method('invoke')
            ->with($model, $messages, [])
            ->willReturn($response);

        $agent = new Agent($platform, $model);

        $requestedModels = [];
        $execution = $agent->call($messages)->onProgress(static function (Progress $progress) use (&$requestedModels): void {
            if (Progress::STAGE_MODEL_REQUEST === $progress->getStage()) {
                $requestedModels[] = $progress->getPayload();
            }
        });

        $this->assertSame($model, $agent->getModel());
        $this->assertSame($result, $execution->getResult());
        $this->assertSame([$model], $requestedModels);
        $this->assertSame([$model], $execution->getModels());
    }

    public function testCallWithModelInstanceOptionReachesPlatformAndOutput()
    {
        $model = new class('gpt-4o') extends Model {};
        $messages = new MessageBag(Message::ofUser('Hello'));
        $response = new DeferredResult(new PlainConverter(new TextResult('Hi')), $this->createStub(RawResultInterface::class), []);

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())
            ->method('invoke')
            ->with($model, $messages, [])
            ->willReturn($response);

        $outputProcessor = new class implements OutputProcessorInterface {
            public ?Output $output = null;

            public function processOutput(Output $output): void
            {
                $this->output = $output;
            }
        };

        $agent = new Agent($platform, 'gpt-4o-mini', [new ModelOverrideInputProcessor()], [$outputProcessor]);
        $execution = $agent->call($messages, ['model' => $model]);
        $execution->getResult();

        $this->assertSame($model, $outputProcessor->output?->getModel());
        $this->assertSame([$model], $execution->getModels());
        $this->assertSame('gpt-4o-mini', $agent->getModel());
    }

    public function testCallNormalizesStringInputIntoUserMessage()
    {
        $processor = new MessageBagCapturingProcessor();

        $agent = new Agent(MockPlatformFactory::createPlatform('Hi'), 'gpt-4o', [$processor]);
        $agent->call('Hello there')->getResult();

        $this->assertInstanceOf(MessageBag::class, $processor->messageBag);
        $messages = $processor->messageBag->getMessages();
        $this->assertCount(1, $messages);
        $this->assertInstanceOf(UserMessage::class, $messages[0]);
        $this->assertSame('Hello there', $messages[0]->asText());
    }

    public function testCallNormalizesUserMessageIntoMessageBag()
    {
        $processor = new MessageBagCapturingProcessor();
        $userMessage = Message::ofUser('Hello there');

        $agent = new Agent(MockPlatformFactory::createPlatform('Hi'), 'gpt-4o', [$processor]);
        $agent->call($userMessage)->getResult();

        $this->assertInstanceOf(MessageBag::class, $processor->messageBag);
        $this->assertSame([$userMessage], $processor->messageBag->getMessages());
    }

    public function testCallKeepsAGivenMessageBagAsIs()
    {
        $processor = new MessageBagCapturingProcessor();
        $messageBag = new MessageBag(Message::ofUser('Hello there'));

        $agent = new Agent(MockPlatformFactory::createPlatform('Hi'), 'gpt-4o', [$processor]);
        $agent->call($messageBag)->getResult();

        $this->assertSame($messageBag, $processor->messageBag);
    }

    public function testSetsAgentOnAgentAwareProcessors()
    {
        $agentAwareProcessor = new class implements InputProcessorInterface, AgentAwareInterface {
            public ?AgentInterface $agent = null;

            public function processInput(Input $input): void
            {
            }

            public function setAgent(AgentInterface $agent): void
            {
                $this->agent = $agent;
            }
        };

        $agent = new Agent(MockPlatformFactory::createPlatform('Hi'), 'gpt-4o', [$agentAwareProcessor]);
        $agent->call(new MessageBag())->getResult();

        $this->assertSame($agent, $agentAwareProcessor->agent);
    }

    public function testConstructorThrowsExceptionForInvalidInputProcessor()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Input processor "stdClass" must implement "%s".', InputProcessorInterface::class));

        /** @phpstan-ignore-next-line argument.type */
        $agent = new Agent(MockPlatformFactory::createPlatform('Hi'), 'gpt-4o', [new \stdClass()]);
        $agent->call(new MessageBag())->getResult();
    }

    public function testConstructorThrowsExceptionForInvalidOutputProcessor()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Output processor "stdClass" must implement "%s".', OutputProcessorInterface::class));

        /** @phpstan-ignore-next-line argument.type */
        $agent = new Agent(MockPlatformFactory::createPlatform('Hi'), 'gpt-4o', [], [new \stdClass()]);
        $agent->call(new MessageBag())->getResult();
    }

    public function testCallProcessesInputThroughProcessors()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $modelName = 'gpt-4o';
        $messages = new MessageBag(new UserMessage(new Text('Hello')));
        $result = $this->createMock(ResultInterface::class);

        $inputProcessor = $this->createMock(InputProcessorInterface::class);
        $inputProcessor->expects($this->once())
            ->method('processInput')
            ->with($this->isInstanceOf(Input::class));

        $rawResult = $this->createMock(RawResultInterface::class);
        $response = new DeferredResult(new PlainConverter($result), $rawResult, []);

        $platform->expects($this->once())
            ->method('invoke')
            ->with($modelName, $messages, [])
            ->willReturn($response);

        $agent = new Agent($platform, $modelName, [$inputProcessor]);
        $actualResult = $agent->call($messages)->getResult();

        $this->assertSame($result, $actualResult);
    }

    public function testCallProcessesOutputThroughProcessors()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $modelName = 'gpt-4o';
        $messages = new MessageBag(new UserMessage(new Text('Hello')));
        $result = $this->createMock(ResultInterface::class);

        $outputProcessor = $this->createMock(OutputProcessorInterface::class);
        $outputProcessor->expects($this->once())
            ->method('processOutput')
            ->with($this->isInstanceOf(Output::class));

        $rawResult = $this->createMock(RawResultInterface::class);
        $response = new DeferredResult(new PlainConverter($result), $rawResult, []);

        $platform->expects($this->once())
            ->method('invoke')
            ->with($modelName, $messages, [])
            ->willReturn($response);

        $agent = new Agent($platform, $modelName, [], [$outputProcessor]);
        $actualResult = $agent->call($messages)->getResult();

        $this->assertSame($result, $actualResult);
    }

    public function testCallAllowsAudioInputWithSupport()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $messages = new MessageBag(new UserMessage(new Audio('audio-data', 'audio/mp3')));
        $result = $this->createMock(ResultInterface::class);

        $rawResult = $this->createMock(RawResultInterface::class);
        $response = new DeferredResult(new PlainConverter($result), $rawResult, []);

        $platform->expects($this->once())
            ->method('invoke')
            ->with('gpt-4', $messages, [])
            ->willReturn($response);

        $agent = new Agent($platform, 'gpt-4');
        $actualResult = $agent->call($messages)->getResult();

        $this->assertSame($result, $actualResult);
    }

    public function testCallAllowsImageInputWithSupport()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $messages = new MessageBag(new UserMessage(new Image('image-data', 'image/png')));
        $result = $this->createMock(ResultInterface::class);

        $rawResult = $this->createMock(RawResultInterface::class);
        $response = new DeferredResult(new PlainConverter($result), $rawResult, []);

        $platform->expects($this->once())
            ->method('invoke')
            ->with('gpt-4', $messages, [])
            ->willReturn($response);

        $agent = new Agent($platform, 'gpt-4');
        $actualResult = $agent->call($messages)->getResult();

        $this->assertSame($result, $actualResult);
    }

    public function testCallPassesOptionsToInvoke()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $messages = new MessageBag(new UserMessage(new Text('Hello')));
        $options = ['temperature' => 0.7, 'max_tokens' => 100];
        $result = $this->createMock(ResultInterface::class);

        $rawResult = $this->createMock(RawResultInterface::class);
        $response = new DeferredResult(new PlainConverter($result), $rawResult, []);

        $platform->expects($this->once())
            ->method('invoke')
            ->with('gpt-4', $messages, $options)
            ->willReturn($response);

        $agent = new Agent($platform, 'gpt-4');
        $actualResult = $agent->call($messages, $options)->getResult();

        $this->assertSame($result, $actualResult);
    }

    public function testCancelStopsTheActiveStreamAndCancelsItsHttpResponse()
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->expects($this->once())->method('cancel');

        $stream = new StreamResult((static function (): \Generator {
            yield new TextDelta('First');
            yield new TextDelta('Second');
        })());

        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter($stream),
            new RawHttpResult($response),
            ['stream' => true],
        ));

        $execution = (new Agent($platform, 'gpt-4'))->call('Hello', ['stream' => true]);
        $deltas = [];

        foreach ($execution->asStream() as $delta) {
            $this->assertInstanceOf(TextDelta::class, $delta);
            $deltas[] = $delta->getText();
            $execution->cancel();
            $execution->cancel();
        }

        $execution->cancel();

        $this->assertSame(['First'], $deltas);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The agent execution was canceled.');

        $execution->getResult();
    }

    public function testConstructorAcceptsTraversableProcessors()
    {
        $platform = $this->createMock(PlatformInterface::class);

        $inputProcessor = $this->createMock(InputProcessorInterface::class);
        $outputProcessor = $this->createMock(OutputProcessorInterface::class);

        $inputProcessors = new \ArrayIterator([$inputProcessor]);
        $outputProcessors = new \ArrayIterator([$outputProcessor]);

        $agent = new Agent($platform, 'gpt-4', $inputProcessors, $outputProcessors);

        $this->assertInstanceOf(AgentInterface::class, $agent);
    }

    public function testMaxToolCallsCapsTheToolCallingLoop()
    {
        $toolCall = new ToolCall('id1', 'tool1', ['arg1' => 'value1']);
        $toolbox = $this->createMock(ToolboxInterface::class);
        $toolbox
            ->method('getTools')
            ->willReturn([new Tool(new ExecutionReference('ClassTool1', 'method1'), 'tool1', 'description1', null)]);
        $toolbox
            ->method('execute')
            ->willReturn(new ToolResult($toolCall, 'Test response'));

        $invocations = 0;
        $platform = MockPlatformFactory::createPlatform(static function () use (&$invocations, $toolCall): ResultInterface {
            if (++$invocations > 10) {
                throw new \LogicException('The tool calling loop was not capped by max tool calls.');
            }

            return new ToolCallResult([$toolCall]);
        });

        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', $toolbox, null, 3);

        $this->expectException(MaxIterationsExceededException::class);
        $this->expectExceptionMessage('Maximum number of tool calling iterations (3) exceeded.');

        $agent->call(new MessageBag(), [])->getResult();
    }

    public function testAHitIterationLimitIsReportedWithItsErrorCode()
    {
        $toolCall = new ToolCall('id1', 'tool1', []);
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturn(new ToolResult($toolCall, 'Test response'));
        $platform = MockPlatformFactory::createPlatform(static fn (): ResultInterface => new ToolCallResult([$toolCall]));
        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', $toolbox, null, 2);

        $execution = $agent->call(new MessageBag(Message::ofUser('Hi')));

        try {
            $execution->getResult();
            $this->fail('The run should hit the iteration limit.');
        } catch (RuntimeException) {
        }

        $this->assertSame(ExecutionStatus::Failed, $execution->getStatus());
        $this->assertSame('max_iterations_exceeded', $execution->getErrorCode());
    }

    public function testAFailingToolIsReportedWithItsErrorCode()
    {
        $toolCall = new ToolCall('id1', 'tool_custom_exception', []);
        $platform = MockPlatformFactory::createPlatform(static fn (): ResultInterface => new ToolCallResult([$toolCall]));
        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', new Toolbox([new ToolCustomException()]));

        $execution = $agent->call(new MessageBag(Message::ofUser('Hi')));

        try {
            $execution->getResult();
            $this->fail('The tool should have failed the run.');
        } catch (ToolExecutionExceptionInterface) {
        }

        $this->assertSame('tool_execution_failed', $execution->getErrorCode());
    }

    public function testConvertsToolResultsWithTheGivenConverter()
    {
        $toolCall = new ToolCall('id1', 'tool1');
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([new Tool(new ExecutionReference('ClassTool1', 'method1'), 'tool1', 'description1', null)]);
        $toolbox->method('execute')->willReturn(new ToolResult($toolCall, ['raw' => 'result']));

        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturn('converted result');

        $toolMessages = [];
        $platform = MockPlatformFactory::createPlatform(static function ($model, array $input) use (&$toolMessages, $toolCall): ResultInterface|string {
            $toolMessages = array_values(array_filter($input['messages'], static fn (array $message): bool => 'tool' === $message['role']));

            return [] === $toolMessages ? new ToolCallResult([$toolCall]) : 'Final answer';
        });

        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', $toolbox, null, 50, false, null, new ToolResultConverter($serializer));
        $agent->call(new MessageBag(), [])->getResult();

        $this->assertCount(1, $toolMessages);
        $this->assertSame('converted result', $toolMessages[0]['content']);
    }

    public function testGetMessagesAppendsTheRunToTheGivenMessages()
    {
        $toolCall = new ToolCall('id1', 'tool1', ['arg1' => 'value1']);
        $toolbox = $this->createMock(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([new Tool(new ExecutionReference('ClassTool1', 'method1'), 'tool1', 'description1', null)]);
        $toolbox->method('execute')->willReturn(new ToolResult($toolCall, 'Sunny'));

        $toolCallResult = new ToolCallResult([$toolCall]);
        $toolCallResult->getMetadata()->add('finish_reason', 'tool_calls');
        $toolCallResult->getMetadata()->add('token_usage', new TokenUsage(10));
        $textResult = new TextResult('It is sunny.');
        $textResult->getMetadata()->add('finish_reason', 'stop');
        $textResult->getMetadata()->add('token_usage', new TokenUsage(20));
        $results = [$toolCallResult, $textResult];
        $platform = MockPlatformFactory::createPlatform(static function () use (&$results): ResultInterface {
            return array_shift($results);
        });

        $agent = new Agent($platform, 'gpt-4', [new SystemPromptInputProcessor('You are a weather bot.')], [], 'agent', $toolbox);
        $input = new MessageBag(Message::ofUser('How is the weather?'));

        $execution = $agent->call($input);
        $messages = $execution->getMessages();

        $this->assertCount(1, $input);
        $this->assertTrue($input->getId()->equals($messages->getId()));
        $this->assertNull($messages->getSystemMessage());
        $this->assertSame([UserMessage::class, AssistantMessage::class, ToolCallMessage::class, AssistantMessage::class], array_map(get_class(...), $messages->getMessages()));
        $this->assertSame($input->getMessages()[0], $messages->getMessages()[0]);
        $answer = $messages->getMessages()[3];
        $this->assertInstanceOf(AssistantMessage::class, $answer);
        $this->assertSame('It is sunny.', $answer->asText());

        $this->assertSame('tool_calls', $messages->getMessages()[1]->getMetadata()->get('finish_reason'));
        $this->assertSame(10, $messages->getMessages()[1]->getMetadata()->get('token_usage')->getPromptTokens());
        $this->assertSame('stop', $messages->getMessages()[3]->getMetadata()->get('finish_reason'));
        $this->assertSame(20, $messages->getMessages()[3]->getMetadata()->get('token_usage')->getPromptTokens());
        $this->assertSame(30, $execution->getMetadata()->get('token_usage')->getPromptTokens());
    }

    public function testGetMessagesMapsStructuredOutputToTheAnsweredJson()
    {
        $agent = new Agent(MockPlatformFactory::createPlatform(static fn (): ResultInterface => new ObjectResult(['city' => 'Berlin'], '{"city":"Berlin"}')), 'gpt-4');

        $execution = $agent->call('Where?');

        $this->assertSame(['city' => 'Berlin'], $execution->getContent());
        $answer = $execution->getMessages()->getMessages()[1];
        $this->assertInstanceOf(AssistantMessage::class, $answer);
        $this->assertSame('{"city":"Berlin"}', $answer->asText());
    }

    public function testGetMessagesMapsTheStreamedAnswer()
    {
        $platform = MockPlatformFactory::createPlatform(static fn (): ResultInterface => new StreamResult((static function (): \Generator {
            yield new TextDelta('Hello ');
            yield new TextDelta('World');
        })()));
        $agent = new Agent($platform, 'gpt-4');

        $execution = $agent->call('Hi', ['stream' => true]);
        iterator_to_array($execution->asStream(), false);

        $answer = $execution->getMessages()->getMessages()[1];

        $this->assertInstanceOf(AssistantMessage::class, $answer);

        $this->assertSame('Hello World', $answer->asText());
    }

    public function testGetMessagesEndsWithTheResultOfTheOutputProcessors()
    {
        $result = new TextResult('original');
        $result->getMetadata()->add('finish_reason', 'stop');
        $outputProcessor = new class implements OutputProcessorInterface {
            public function processOutput(Output $output): void
            {
                $output->setResult(new TextResult('processed'));
            }
        };
        $agent = new Agent(MockPlatformFactory::createPlatform(static fn (): ResultInterface => $result), 'gpt-4', [], [$outputProcessor]);

        $answer = $agent->call('Hi')->getMessages()->getMessages()[1];

        $this->assertInstanceOf(AssistantMessage::class, $answer);
        $this->assertSame('processed', $answer->asText());
        $this->assertSame('stop', $answer->getMetadata()->get('finish_reason'));
    }

    public function testGetMessagesDoesNotMapTheResultReplacedByTheOutputProcessors()
    {
        $outputProcessor = new class implements OutputProcessorInterface {
            public function processOutput(Output $output): void
            {
                $output->setResult(new TextResult('processed'));
            }
        };
        $agent = new Agent(MockPlatformFactory::createPlatform(static fn (): ResultInterface => new ObjectResult(new \stdClass())), 'gpt-4', [], [$outputProcessor]);

        $answer = $agent->call('Hi')->getMessages()->getMessages()[1];

        $this->assertInstanceOf(AssistantMessage::class, $answer);
        $this->assertSame('processed', $answer->asText());
    }

    public function testResultWithoutAssistantMessageOnlyFailsWhenReadingTheMessages()
    {
        $result = new ObjectResult(new \stdClass());
        $execution = (new Agent(MockPlatformFactory::createPlatform(static fn (): ResultInterface => $result), 'gpt-4'))->call('Hi');

        $this->assertSame($result, $execution->getResult());

        $this->expectException(PlatformInvalidArgumentException::class);

        $execution->getMessages();
    }

    public function testGetNameReturnsDefaultName()
    {
        $platform = $this->createMock(PlatformInterface::class);

        $agent = new Agent($platform, 'gpt-4');

        $this->assertSame('agent', $agent->getName());
    }

    public function testGetNameReturnsProvidedName()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $name = 'test';

        $agent = new Agent($platform, 'gpt-4', [], [], $name);

        $this->assertSame($name, $agent->getName());
    }

    public function testApprovedToolCallResumesTheStoredConversation()
    {
        $listed = new ToolCall('id1', 'tool1');
        $deleted = new ToolCall('id2', 'tool2', ['path' => 'notes.txt']);
        $toolbox = $this->createMock(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(static fn (ToolCall $toolCall): ToolResult => new ToolResult($toolCall, $toolCall->getName().' done'));

        $results = [new ToolCallResult([$listed, $deleted]), new TextResult('Deleted notes.txt.')];
        $platform = MockPlatformFactory::createPlatform(static function () use (&$results): ResultInterface {
            return array_shift($results);
        });

        $store = new InMemoryMessageStore();
        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', $toolbox, null, 50, false, $this->suspending('tool2'), new ToolResultConverter(), $store);

        $execution = $agent->call(new MessageBag(Message::ofUser('List the files, then delete notes.txt')));
        $execution->getResult();

        $this->assertTrue($execution->isSuspended());
        $pending = $execution->getPendingToolCalls();
        $this->assertCount(1, $pending);
        $this->assertTrue($pending[0]->isSuspended());

        $resumed = $agent->call($execution->getMessages()->withToolCall($pending[0]->approve()));

        $this->assertSame('Deleted notes.txt.', $resumed->getContent());

        $stored = $store->load($execution->getMessages()->getId())->getMessages();
        $this->assertCount(5, $stored);
        $this->assertInstanceOf(AssistantMessage::class, $stored[1]);
        $this->assertSame(ToolCallState::Started, $stored[1]->getToolCalls()[1]->getState());
        $this->assertInstanceOf(ToolCallMessage::class, $stored[3]);
        $this->assertSame('tool2 done', $stored[3]->asText());
    }

    public function testExecutedToolCallIsStartedInTheMessagesWithoutAMessageStore()
    {
        $toolCall = (new ToolCall('id1', 'tool1'))->suspend()->approve();
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturn(new ToolResult($toolCall, 'Done'));

        $agent = new Agent(MockPlatformFactory::createPlatform('Deleted notes.txt.'), 'gpt-4', [], [], 'agent', $toolbox);

        $execution = $agent->call(new MessageBag(Message::ofUser('Delete notes.txt'), new AssistantMessage($toolCall)));
        $execution->getResult();

        $messages = $execution->getMessages()->getMessages();
        $this->assertInstanceOf(AssistantMessage::class, $messages[1]);
        $this->assertInstanceOf(ToolCallMessage::class, $messages[2]);
        $this->assertTrue($messages[1]->getToolCalls()[0]->isStarted());
        $this->assertSame($messages[1]->getToolCalls()[0]->getStartToken(), $messages[2]->getToolCall()->getStartToken());
    }

    public function testApprovedToolCallOfAnInputProcessorIsExecutedWithoutAMessageStore()
    {
        $approved = (new ToolCall('id1', 'tool1'))->suspend()->approve();
        $answered = (new ToolCall('id1', 'tool1'))->suspend()->approve()->start();
        $toolbox = $this->createMock(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->expects($this->once())->method('execute')->willReturn(new ToolResult($approved, 'Done'));

        $agent = new Agent(MockPlatformFactory::createPlatform('Deleted notes.txt.'), 'gpt-4', [$this->addingToolCall($approved)], [], 'agent', $toolbox);

        $input = new MessageBag(new AssistantMessage($answered), Message::ofToolCall($answered, 'Done'), Message::ofUser('Delete notes.txt'));
        $execution = $agent->call($input);

        $this->assertSame('Deleted notes.txt.', $execution->getContent());
        $this->assertSame($input->getMessages(), \array_slice($execution->getMessages()->getMessages(), 0, 3));
    }

    public function testApprovedToolCallOfAnInputProcessorIsNotExecutedWithAMessageStore()
    {
        $toolbox = $this->createMock(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->expects($this->never())->method('execute');

        $agent = new Agent(MockPlatformFactory::createPlatform('Deleted notes.txt.'), 'gpt-4', [$this->addingToolCall((new ToolCall('id1', 'tool1'))->suspend()->approve())], [], 'agent', $toolbox, null, 50, false, null, new ToolResultConverter(), new InMemoryMessageStore());

        $this->expectException(PlatformInvalidArgumentException::class);
        $this->expectExceptionMessage('No assistant message has a tool call with id "id1".');

        $agent->call('Delete notes.txt')->getResult();
    }

    public function testToolCallEventsCarryTheNameOfTheAgent()
    {
        $toolCall = new ToolCall('id1', 'tool1');
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturn(new ToolResult($toolCall, 'Done'));

        $agentNames = [];
        $eventDispatcher = new EventDispatcher();
        foreach ([ToolCallRoundStarting::class, ToolCallRequested::class, ToolResultConverted::class, ToolCallRoundExecuted::class] as $eventName) {
            $eventDispatcher->addListener($eventName, static function (ToolCallRoundStarting|ToolCallRequested|ToolResultConverted|ToolCallRoundExecuted $event) use (&$agentNames): void {
                $agentNames[$event::class] = $event->getAgentName();
            });
        }

        $results = [new ToolCallResult([$toolCall]), new TextResult('Done')];
        $platform = MockPlatformFactory::createPlatform(static function () use (&$results): ResultInterface {
            return array_shift($results);
        });

        (new Agent($platform, 'gpt-4', [], [], 'assistant', $toolbox, null, 50, false, $eventDispatcher))->call('Hello')->getResult();

        $this->assertSame([
            ToolCallRoundStarting::class => 'assistant',
            ToolCallRequested::class => 'assistant',
            ToolResultConverted::class => 'assistant',
            ToolCallRoundExecuted::class => 'assistant',
        ], $agentNames);
    }

    public function testReplayedApprovalDoesNotExecuteTheToolCallAgain()
    {
        $toolbox = $this->createMock(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(static fn (ToolCall $toolCall): ToolResult => new ToolResult($toolCall, $toolCall->getName().' done'));

        $results = [
            new ToolCallResult([new ToolCall('id1', 'tool1'), new ToolCall('id2', 'tool2', ['path' => 'notes.txt'])]),
            new TextResult('Deleted notes.txt.'),
            new TextResult('Already done.'),
        ];
        $platform = MockPlatformFactory::createPlatform(static function () use (&$results): ResultInterface {
            return array_shift($results);
        });

        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', $toolbox, null, 50, false, $this->suspending('tool2'), new ToolResultConverter(), new InMemoryMessageStore());

        $execution = $agent->call(new MessageBag(Message::ofUser('List the files, then delete notes.txt')));
        $execution->getResult();

        $approved = $execution->getMessages()->withToolCall($execution->getPendingToolCalls()[0]->approve());

        $agent->call($approved)->getResult();
        $agent->call($approved)->getResult();
    }

    public function testStartedToolCallFailingBeforeItsResultIsNotExecutedAgain()
    {
        $executions = 0;
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturnCallback(static function (ToolCall $toolCall) use (&$executions): ToolResult {
            if ('tool2' === $toolCall->getName() && 1 === ++$executions) {
                throw new \RuntimeException('Refunded, but the worker died.');
            }

            return new ToolResult($toolCall, $toolCall->getName().' done');
        });

        $results = [
            new ToolCallResult([new ToolCall('id1', 'tool1'), new ToolCall('id2', 'tool2', ['order' => 'A1'])]),
            new TextResult('I checked, the refund went out.'),
        ];
        $platform = MockPlatformFactory::createPlatform(static function () use (&$results): ResultInterface {
            return array_shift($results);
        });

        $store = new InMemoryMessageStore();
        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', $toolbox, null, 50, false, $this->suspending('tool2'), new ToolResultConverter(), $store);

        $execution = $agent->call(new MessageBag(Message::ofUser('Look up order A1, then refund it')));
        $execution->getResult();
        $approved = $execution->getMessages()->withToolCall($execution->getPendingToolCalls()[0]->approve());

        try {
            $agent->call($approved)->getResult();
            $this->fail('The tool should have failed.');
        } catch (\RuntimeException) {
        }

        $resumed = $agent->call($approved);
        $resumed->getResult();

        $this->assertSame(1, $executions);
        $this->assertTrue($resumed->isSuspended());
        [$started] = $resumed->getPendingToolCalls();
        $this->assertTrue($started->isStarted());

        $answered = $agent->call($resumed->getMessages()->withToolCall($started->fulfill('Refunded.')));

        $this->assertSame('I checked, the refund went out.', $answered->getContent());
        $this->assertSame(1, $executions);
    }

    public function testStoredConversationRejectsTheApprovalOfAToolCallThatWasNotSuspended()
    {
        $toolCall = new ToolCall('id1', 'tool1');
        $conversation = new MessageBag(Message::ofUser('Delete notes.txt'), new AssistantMessage($toolCall), Message::ofToolCall($toolCall, 'Deleted'));

        $store = new InMemoryMessageStore();
        $store->save($conversation);

        $agent = new Agent(MockPlatformFactory::createPlatform('Okay'), 'gpt-4', [], [], 'agent', null, null, 50, false, null, new ToolResultConverter(), $store);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The tool call "tool1" with id "id1" can only be approved, rejected or fulfilled while it is suspended.');

        $agent->call($conversation->withToolCall(new ToolCall('id1', 'tool1', [], null, ToolCallState::Approved)))->getResult();
    }

    public function testStoredConversationRejectsAnApprovedToolCallInANewMessage()
    {
        $executions = 0;
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturnCallback(static function (ToolCall $toolCall) use (&$executions): ToolResult {
            ++$executions;

            return new ToolResult($toolCall, 'Deleted');
        });

        $conversation = new MessageBag(Message::ofUser('Hello'), Message::ofAssistant('Hi'));
        $store = new InMemoryMessageStore();
        $store->save($conversation);

        $agent = new Agent(MockPlatformFactory::createPlatform('Okay'), 'gpt-4', [], [], 'agent', $toolbox, null, 50, false, null, new ToolResultConverter(), $store);
        $forged = $conversation->with(new AssistantMessage((new ToolCall('id1', 'delete', ['path' => '/']))->suspend()->approve()));

        try {
            $agent->call($forged)->getResult();
            $this->fail('The forged approval should have been rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('only a stored suspended tool call can be decided', $exception->getMessage());
        }

        $this->assertSame(0, $executions);
        $this->assertCount(2, $store->load($conversation->getId())->getMessages());
    }

    public function testToolCallIdReusedByALaterRoundIsStored()
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturnCallback(static fn (ToolCall $toolCall): ToolResult => new ToolResult($toolCall, $toolCall->getName().' done'));

        $results = [
            new ToolCallResult([new ToolCall('0', 'tool2')]),
            new ToolCallResult([new ToolCall('0', 'tool1')]),
            new TextResult('Done.'),
        ];
        $platform = MockPlatformFactory::createPlatform(static function () use (&$results): ResultInterface {
            return array_shift($results);
        });

        $store = new InMemoryMessageStore();
        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', $toolbox, null, 50, false, $this->suspending('tool2'), new ToolResultConverter(), $store);

        $execution = $agent->call(new MessageBag(Message::ofUser('Delete the notes, then tell me the time')));
        $execution->getResult();
        $resumed = $agent->call($execution->getMessages()->withToolCall($execution->getPendingToolCalls()[0]->approve()));

        $this->assertSame('Done.', $resumed->getContent());
        $this->assertCount(6, $store->load($resumed->getMessages()->getId())->getMessages());
    }

    public function testAbandonedToolCallsAreAnsweredBeforeTheNextMessage()
    {
        $toolCall = new ToolCall('id1', 'tool1');

        $roles = [];
        $platform = MockPlatformFactory::createPlatform(static function ($model, array $input) use (&$roles): string {
            $roles = array_column($input['messages'], 'role');

            return 'Okay';
        });

        $agent = new Agent($platform, 'gpt-4');
        $execution = $agent->call(new MessageBag(
            Message::ofUser('Delete notes.txt'),
            new AssistantMessage($toolCall),
            Message::ofUser('Never mind, keep it'),
        ));

        $this->assertSame('Okay', $execution->getContent());
        $this->assertSame(['user', 'assistant', 'tool', 'user'], $roles);

        $messages = $execution->getMessages()->getMessages();
        $this->assertInstanceOf(ToolCallMessage::class, $messages[2]);
        $this->assertSame('The tool call was not answered.', $messages[2]->asText());
    }

    public function testToolExecutorRunsTheToolCallsOnTheToolboxOfTheAgent()
    {
        $toolCall = new ToolCall('id1', 'tool1');
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);
        $toolbox->method('execute')->willReturnCallback(static fn (ToolCall $toolCall): ToolResult => new ToolResult($toolCall, 'Done'));
        $executor = new class implements ToolExecutorInterface {
            /** @var ToolResult[] */
            public array $results = [];

            public function execute(array $executions): \Generator
            {
                yield from [];

                return $this->results = array_map(static fn (ToolExecution $execution): ToolResult => $execution->execute(), $executions);
            }
        };

        $results = [new ToolCallResult([$toolCall]), new TextResult('Answer')];
        $platform = MockPlatformFactory::createPlatform(static function () use (&$results): ResultInterface {
            return array_shift($results);
        });

        $this->assertSame('Answer', (new Agent($platform, 'gpt-4', [], [], 'assistant', $toolbox, $executor))->call('Hello')->getContent());
        $this->assertCount(1, $executor->results);
        $this->assertSame($toolCall, $executor->results[0]->getToolCall());
        $this->assertSame('Done', $executor->results[0]->getResult());
    }

    public function testInstructionsAreAddedBeforeTheInputProcessorsRun()
    {
        $capturing = new MessageBagCapturingProcessor();
        $agent = new Agent(MockPlatformFactory::createPlatform('Hello'), 'gpt-4', [$capturing], [], 'agent', null, null, 50, false, null, new ToolResultConverter(), null, 'You are a helpful assistant.');

        $agent->call('Hi')->getContent();

        $this->assertSame('You are a helpful assistant.', $capturing->messageBag?->getSystemMessage()?->getContent());
    }

    public function testSystemMessageOfTheInputReplacesTheInstructions()
    {
        $capturing = new MessageBagCapturingProcessor();
        $agent = new Agent(MockPlatformFactory::createPlatform('Hello'), 'gpt-4', [$capturing], [], 'agent', null, null, 50, false, null, new ToolResultConverter(), null, 'You are a helpful assistant.');

        $agent->call(new MessageBag(Message::forSystem('Answer in French.'), Message::ofUser('Hi')))->getContent();

        $this->assertSame('Answer in French.', $capturing->messageBag?->getSystemMessage()?->getContent());
    }

    public function testInstructionsCannotBeCombinedWithASystemPromptInputProcessor()
    {
        $agent = new Agent(MockPlatformFactory::createPlatform('Hello'), 'gpt-4', [new SystemPromptInputProcessor('Processor')], [], 'assistant', null, null, 50, false, null, new ToolResultConverter(), null, 'Argument');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The agent "assistant" has instructions, so its');

        $agent->call('Hi')->getContent();
    }

    public function testGetInstructions()
    {
        $platform = MockPlatformFactory::createPlatform('Hello');

        $this->assertNull((new Agent($platform, 'gpt-4'))->getInstructions());
        $this->assertSame('Argument', (new Agent($platform, 'gpt-4', [], [], 'agent', null, null, 50, false, null, new ToolResultConverter(), null, 'Argument'))->getInstructions());
        $this->assertSame('Processor', (new Agent($platform, 'gpt-4', [new SystemPromptInputProcessor('Processor')]))->getInstructions());
    }

    public function testToolExecutorRequiresAToolbox()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The agent "assistant" has a tool executor, but no toolbox.');

        new Agent(MockPlatformFactory::createPlatform('Hello'), 'gpt-4', [], [], 'assistant', null, new SequentialToolExecutor());
    }

    private function addingToolCall(ToolCall $toolCall): InputProcessorInterface
    {
        return new class($toolCall) implements InputProcessorInterface {
            public function __construct(
                private readonly ToolCall $toolCall,
            ) {
            }

            public function processInput(Input $input): void
            {
                $input->setMessageBag($input->getMessageBag()->with(new AssistantMessage($this->toolCall)));
            }
        };
    }

    private function suspending(string $toolName): EventDispatcher
    {
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(ToolCallRequested::class, static function (ToolCallRequested $event) use ($toolName): void {
            if ($toolName === $event->getToolCall()->getName()) {
                $event->suspend();
            }
        });

        return $eventDispatcher;
    }
}
