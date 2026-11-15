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
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Exception\MissingResultException;
use Symfony\AI\Agent\Exception\RuntimeException as AgentRuntimeException;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\ExecutionStatus;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result as ResultUpdate;
use Symfony\AI\Agent\MockAgent;
use Symfony\AI\Agent\Speech\SpeechConfiguration;
use Symfony\AI\Agent\SpeechAgent;
use Symfony\AI\Agent\Tests\Fixtures\SuspendingConverter;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\PlainConverter;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class SpeechAgentTest extends TestCase
{
    public function testCallDelegatesToInnerAgent()
    {
        $expectedResult = new TextResult('hello');

        $innerAgent = $this->createMock(AgentInterface::class);
        $innerAgent->expects($this->once())
            ->method('call')
            ->willReturn($this->execution($expectedResult));

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->never())->method('invoke');

        $agent = new SpeechAgent($innerAgent, new SpeechConfiguration(), $platform, $platform);

        $result = $agent->call(new MessageBag(Message::ofUser('Hello')))->getResult();

        $this->assertSame($expectedResult, $result);
    }

    public function testCallTranscribesAudioInput()
    {
        $sttResult = new DeferredResult(new PlainConverter(new TextResult('transcribed text')), new InMemoryRawResult());

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturn($sttResult);

        $innerAgent = $this->createMock(AgentInterface::class);
        $innerAgent->expects($this->once())
            ->method('call')
            ->with($this->callback(static function (MessageBag $messages): bool {
                $latestUser = $messages->latestAs(Role::User);

                return [new Text('transcribed text')] == $latestUser->getContent();
            }))
            ->willReturn($this->execution(new TextResult('response')));

        $configuration = new SpeechConfiguration(null, [], 'whisper-1');

        $messageBag = new MessageBag(
            Message::ofUser(Audio::fromFile(\dirname(__DIR__).'/../../fixtures/audio.mp3')),
        );

        $agent = new SpeechAgent($innerAgent, $configuration, $platform, $platform);
        $result = $agent->call($messageBag);

        $this->assertSame('response', $result->getContent());
    }

    public function testCallSkipsTranscriptionWhenNoAudio()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->never())->method('invoke');

        $innerAgent = $this->createMock(AgentInterface::class);
        $innerAgent->expects($this->once())
            ->method('call')
            ->willReturn($this->execution(new TextResult('response')));

        $configuration = new SpeechConfiguration(null, [], 'whisper-1');

        $agent = new SpeechAgent($innerAgent, $configuration, $platform, $platform);
        $result = $agent->call(new MessageBag(Message::ofUser('Hello text')));

        $this->assertSame('response', $result->getContent());
        $this->assertSame([], $result->getModels());
    }

    public function testCallSkipsTranscriptionWhenNoUserMessage()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->never())->method('invoke');

        $innerAgent = $this->createMock(AgentInterface::class);
        $innerAgent->expects($this->once())
            ->method('call')
            ->willReturn($this->execution(new TextResult('response')));

        $configuration = new SpeechConfiguration(null, [], 'whisper-1');

        $agent = new SpeechAgent($innerAgent, $configuration, $platform, $platform);
        $result = $agent->call(new MessageBag());

        $this->assertSame('response', $result->getContent());
    }

    public function testCallAttachesSpeechMetadataWhenTtsConfigured()
    {
        $ttsResult = new DeferredResult(new PlainConverter(new BinaryResult('audio-binary')), new InMemoryRawResult());

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturn($ttsResult);

        $innerAgent = $this->createMock(AgentInterface::class);
        $innerAgent->expects($this->once())
            ->method('call')
            ->willReturn($this->execution(new TextResult('hello')));

        $configuration = new SpeechConfiguration('eleven_multilingual_v2');

        $agent = new SpeechAgent($innerAgent, $configuration, $platform, $platform);
        $result = $agent->call(new MessageBag(Message::ofUser('Say hello')))->getResult();

        $this->assertInstanceOf(BinaryResult::class, $result);
        $this->assertSame('audio-binary', $result->getContent());
        $this->assertSame('hello', $result->getMetadata()->get('text'));
    }

    public function testGetMessagesKeepTheSpokenAnswerAsText()
    {
        $ttsResult = new DeferredResult(new PlainConverter(new BinaryResult('audio-binary')), new InMemoryRawResult());
        $platform = $this->createMock(PlatformInterface::class);
        $platform->method('invoke')->willReturn($ttsResult);

        $agent = new SpeechAgent(new MockAgent(['Say hello' => 'hello']), new SpeechConfiguration('tts-1'), $platform, $platform);
        $execution = $agent->call(new MessageBag(Message::ofUser('Say hello')));

        $this->assertInstanceOf(BinaryResult::class, $execution->getResult());
        $answer = $execution->getMessages()->getMessages()[1];
        $this->assertInstanceOf(AssistantMessage::class, $answer);
        $this->assertSame('hello', $answer->asText());
    }

    public function testCallSpeaksOnlyTextPartsOfMultiPartResult()
    {
        $ttsResult = new DeferredResult(new PlainConverter(new BinaryResult('audio-binary')), new InMemoryRawResult());

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())
            ->method('invoke')
            ->with('tts-1', 'hello', [])
            ->willReturn($ttsResult);

        $innerAgent = $this->createMock(AgentInterface::class);
        $innerAgent->expects($this->once())
            ->method('call')
            ->willReturn($this->execution(new MultiPartResult([new ThinkingResult('reasoning'), new TextResult('hello')])));

        $agent = new SpeechAgent($innerAgent, new SpeechConfiguration('tts-1'), $platform, $platform);
        $result = $agent->call(new MessageBag(Message::ofUser('Say hello')))->getResult();

        $this->assertInstanceOf(BinaryResult::class, $result);
        $this->assertSame('hello', $result->getMetadata()->get('text'));
    }

    public function testCallNestsTheProviderOptionsOfTextToSpeech()
    {
        $ttsResult = new DeferredResult(new PlainConverter(new BinaryResult('audio-binary')), new InMemoryRawResult());

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())
            ->method('invoke')
            ->with('tts-1', 'hello', [
                PlatformOptions::TEMPERATURE => 0.2,
                PlatformOptions::PROVIDER_OPTIONS => ['voice' => 'alloy'],
            ])
            ->willReturn($ttsResult);

        $configuration = new SpeechConfiguration('tts-1', ['voice' => 'alloy', 'temperature' => 0.2]);
        $agent = new SpeechAgent(new MockAgent(['Say hello' => 'hello']), $configuration, $platform, $platform);

        $this->assertInstanceOf(BinaryResult::class, $agent->call(new MessageBag(Message::ofUser('Say hello')))->getResult());
    }

    public function testCallNestsTheProviderOptionsOfSpeechToText()
    {
        $sttResult = new DeferredResult(new PlainConverter(new TextResult('transcribed text')), new InMemoryRawResult());

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())
            ->method('invoke')
            ->with('whisper-1', $this->isInstanceOf(Audio::class), [
                PlatformOptions::TEMPERATURE => 0.2,
                PlatformOptions::PROVIDER_OPTIONS => ['prompt' => 'Symfony', 'task' => 'transcription'],
            ])
            ->willReturn($sttResult);

        $innerAgent = $this->createMock(AgentInterface::class);
        $innerAgent->expects($this->once())->method('call')->willReturn($this->execution(new TextResult('response')));

        $configuration = new SpeechConfiguration(null, [], 'whisper-1', ['prompt' => 'Symfony', 'temperature' => 0.2, 'task' => 'transcription']);
        $agent = new SpeechAgent($innerAgent, $configuration, $platform, $platform);
        $result = $agent->call(new MessageBag(Message::ofUser(Audio::fromFile(\dirname(__DIR__).'/../../fixtures/audio.mp3'))), [PlatformOptions::TEMPERATURE => 0.5])->getResult();

        $this->assertInstanceOf(TextResult::class, $result);
    }

    public function testCallReturnsPlainResultWhenTtsNotConfigured()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->never())->method('invoke');

        $innerAgent = $this->createMock(AgentInterface::class);
        $innerAgent->expects($this->once())
            ->method('call')
            ->willReturn($this->execution(new TextResult('hello')));

        $agent = new SpeechAgent($innerAgent, new SpeechConfiguration(), $platform, $platform);
        $result = $agent->call(new MessageBag(Message::ofUser('Say hello')))->getResult();

        $this->assertInstanceOf(TextResult::class, $result);
    }

    public function testSuspendedToolCallsAreNotSpoken()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->never())->method('invoke');

        $innerAgent = $this->createStub(AgentInterface::class);
        $innerAgent->method('call')->willReturn($this->execution(new ToolCallResult([(new ToolCall('id1', 'delete'))->suspend()])));

        $execution = (new SpeechAgent($innerAgent, new SpeechConfiguration('tts-1'), $platform, $platform))->call(new MessageBag(Message::ofUser('Delete my notes')));

        $this->assertInstanceOf(ToolCallResult::class, $execution->getResult());
        $this->assertTrue($execution->isSuspended());
        $this->assertSame('delete', $execution->getPendingToolCalls()[0]->getName());
    }

    public function testCallHandlesBothSttAndTts()
    {
        $sttResult = new DeferredResult(new PlainConverter(new TextResult('transcribed text')), new InMemoryRawResult());
        $ttsResult = new DeferredResult(new PlainConverter(new BinaryResult('audio-binary')), new InMemoryRawResult());

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))
            ->method('invoke')
            ->willReturnOnConsecutiveCalls($sttResult, $ttsResult);

        $innerAgent = $this->createMock(AgentInterface::class);
        $innerAgent->expects($this->once())
            ->method('call')
            ->willReturn(new Execution(static function (): \Generator {
                yield new Progress(Progress::STAGE_MODEL_REQUEST, '', 'gpt-4o');
                yield new ResultUpdate(new TextResult('LLM response'));
            }));

        $configuration = new SpeechConfiguration(
            'eleven_multilingual_v2',
            [],
            'whisper-1',
        );

        $messageBag = new MessageBag(
            Message::ofUser(Audio::fromFile(\dirname(__DIR__).'/../../fixtures/audio.mp3')),
        );

        $agent = new SpeechAgent($innerAgent, $configuration, $platform, $platform);
        $execution = $agent->call($messageBag);
        $this->assertSame([], $execution->getModels());

        $result = $execution->getResult();

        $this->assertInstanceOf(BinaryResult::class, $result);
        $this->assertSame('audio-binary', $result->getContent());
        $this->assertSame('LLM response', $result->getMetadata()->get('text'));
        $this->assertSame(['whisper-1', 'gpt-4o', 'eleven_multilingual_v2'], $execution->getModels());
    }

    public function testExceptionIsThrownWhenTtsFails()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())
            ->method('invoke')
            ->willThrowException(new RuntimeException('TTS service unavailable.'));

        $innerAgent = $this->createMock(AgentInterface::class);
        $innerAgent->expects($this->once())
            ->method('call')
            ->willReturn($this->execution(new TextResult('hello')));

        $configuration = new SpeechConfiguration('eleven_multilingual_v2');

        $agent = new SpeechAgent($innerAgent, $configuration, $platform, $platform);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('TTS service unavailable.');
        $this->expectExceptionCode(0);
        $agent->call(new MessageBag(Message::ofUser('Say hello')))->getResult();
    }

    public function testCallWithMultipleMessagesWorksCorrectly()
    {
        $sttResult = new DeferredResult(new PlainConverter(new TextResult('what is the weather?')), new InMemoryRawResult());
        $ttsResult = new DeferredResult(new PlainConverter(new BinaryResult('audio-response')), new InMemoryRawResult());

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))
            ->method('invoke')
            ->willReturnOnConsecutiveCalls($sttResult, $ttsResult);

        $innerAgent = $this->createMock(AgentInterface::class);
        $innerAgent->expects($this->once())
            ->method('call')
            ->with($this->callback(static function (MessageBag $messages): bool {
                // Should have 3 messages: old user text, assistant, new transcribed text
                if (3 !== \count($messages)) {
                    return false;
                }

                $latestUser = $messages->latestAs(Role::User);

                return [new Text('what is the weather?')] == $latestUser->getContent();
            }))
            ->willReturn($this->execution(new TextResult('It is sunny')));

        $configuration = new SpeechConfiguration(
            'tts-1',
            [],
            'whisper-1',
        );

        $messageBag = new MessageBag(
            Message::ofUser('Hello'),
            Message::ofAssistant('Hi there!'),
            Message::ofUser(Audio::fromFile(\dirname(__DIR__).'/../../fixtures/audio.mp3')),
        );

        $agent = new SpeechAgent($innerAgent, $configuration, $platform, $platform);
        $result = $agent->call($messageBag)->getResult();

        $this->assertInstanceOf(BinaryResult::class, $result);
        $this->assertSame('audio-response', $result->getContent());
        $this->assertSame('It is sunny', $result->getMetadata()->get('text'));
    }

    public function testGetNameDelegatesToInnerAgent()
    {
        $innerAgent = $this->createMock(AgentInterface::class);
        $innerAgent->expects($this->once())
            ->method('getName')
            ->willReturn('my-agent');

        $platform = $this->createMock(PlatformInterface::class);

        $agent = new SpeechAgent($innerAgent, new SpeechConfiguration(), $platform, $platform);

        $this->assertSame('my-agent', $agent->getName());
    }

    public function testAMissingResultOfTheInnerAgentIsReportedWithItsErrorCode()
    {
        $innerAgent = $this->createStub(AgentInterface::class);
        $innerAgent->method('getName')->willReturn('inner');
        $innerAgent->method('call')->willReturn(new Execution(static function (): \Generator {
            yield from [];
        }));

        $execution = (new SpeechAgent($innerAgent, new SpeechConfiguration()))->call(new MessageBag(Message::ofUser('Hello')));

        try {
            $execution->getResult();
            $this->fail('The execution should have thrown.');
        } catch (MissingResultException $exception) {
            $this->assertSame('The agent "inner" finished without producing a result.', $exception->getMessage());
        }

        $this->assertSame('finished_without_result', $execution->getErrorCode());
    }

    public function testCancelPropagatesToTheDelegatedAgentExecution()
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->expects($this->once())->method('cancel');

        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturn(new DeferredResult(new SuspendingConverter(), new RawHttpResult($response)));

        $agent = new SpeechAgent(new Agent($platform, 'gpt-4'), new SpeechConfiguration());
        $execution = $agent->call(new MessageBag(Message::ofUser('Hello')));

        $fiber = new \Fiber(static fn (): ResultInterface => $execution->getResult());
        $fiber->start();

        $execution->cancel();

        $this->expectException(AgentRuntimeException::class);
        $this->expectExceptionMessage('The agent execution was canceled.');

        $fiber->resume();
    }

    public function testCancelDuringSpeechToTextDoesNotCallInnerAgent()
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->expects($this->once())->method('cancel');

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturn(new DeferredResult(new SuspendingConverter(), new RawHttpResult($response)));

        $innerAgent = $this->createMock(AgentInterface::class);
        $innerAgent->expects($this->never())->method('call');

        $agent = new SpeechAgent($innerAgent, new SpeechConfiguration(null, [], 'whisper-1'), $platform);
        $execution = $agent->call(new MessageBag(Message::ofUser(Audio::fromFile(\dirname(__DIR__).'/../../fixtures/audio.mp3'))));

        $execution->onProgress(static function (Progress $progress) use ($execution): void {
            if (Progress::STAGE_MODEL_REQUEST === $progress->getStage()) {
                $execution->cancel();
            }
        });

        iterator_to_array($execution);
        $this->assertSame(['whisper-1'], $execution->getModels());
    }

    public function testTranscriptIsReportedBeforeTheInnerAgentIsCalled()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter(new TextResult('What is the weather?')), new InMemoryRawResult()));

        $innerAgent = $this->createMock(AgentInterface::class);
        $innerAgent->expects($this->never())->method('call');

        $agent = new SpeechAgent($innerAgent, new SpeechConfiguration(null, [], 'whisper-1'), $platform);
        $execution = $agent->call(new MessageBag(Message::ofUser(Audio::fromFile(\dirname(__DIR__).'/../../fixtures/audio.mp3'))));

        $transcript = null;
        $execution->onProgress(static function (Progress $progress) use ($execution, &$transcript): void {
            if ('transcription' === $progress->getStage()) {
                $transcript = $progress->getPayload();
                $execution->cancel();
            }
        });
        iterator_to_array($execution);

        $this->assertSame('What is the weather?', $transcript);
        $this->assertSame(['whisper-1'], $execution->getModels());
    }

    public function testCancelDuringTextToSpeechEndsWithoutResult()
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->expects($this->once())->method('cancel');

        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturn(new DeferredResult(new SuspendingConverter(), new RawHttpResult($response)));

        $agent = new SpeechAgent(new MockAgent(['Hello' => 'Hi there!']), new SpeechConfiguration('tts-1'), null, $platform);
        $execution = $agent->call('Hello');
        $execution->onProgress(static function (Progress $progress) use ($execution): void {
            if (Progress::STAGE_MODEL_REQUEST === $progress->getStage()) {
                $execution->cancel();
            }
        });

        foreach ($execution as $update) {
            $this->assertNotInstanceOf(ResultUpdate::class, $update);
        }

        $this->assertSame(ExecutionStatus::Cancelled, $execution->getStatus());
        $this->assertSame(['tts-1'], $execution->getModels());
    }

    public function testMessageInjectedDuringSpeechToTextReachesTheInnerAgentAndIsRefusedDuringTextToSpeech()
    {
        $speechPlatform = $this->createStub(PlatformInterface::class);
        $speechPlatform->method('invoke')->willReturnCallback(static fn (string $model): DeferredResult => new DeferredResult(
            new PlainConverter('whisper-1' === $model ? new TextResult('What is the weather?') : new BinaryResult('audio')),
            new InMemoryRawResult(),
        ));

        $received = [];
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(static function (string $model, MessageBag $messages) use (&$received): DeferredResult {
            foreach ($messages->getMessages() as $message) {
                $received[] = $message->getContent();
            }

            return new DeferredResult(new PlainConverter(new TextResult('It is sunny')), new InMemoryRawResult());
        });

        $agent = new SpeechAgent(new Agent($platform, 'gpt-4o'), new SpeechConfiguration('tts-1', [], 'whisper-1'), $speechPlatform, $speechPlatform);
        $execution = $agent->call(new MessageBag(Message::ofUser(Audio::fromFile(\dirname(__DIR__).'/../../fixtures/audio.mp3'))));

        $accepted = [];
        $execution->onProgress(static function (Progress $progress) use ($execution, &$accepted): void {
            if (\in_array($progress->getPayload(), ['whisper-1', 'tts-1'], true)) {
                $accepted[$progress->getPayload()] = $execution->inject('In Berlin.');
            }
        });
        $execution->getResult();

        $this->assertSame(['whisper-1' => true, 'tts-1' => false], $accepted);
        $this->assertEquals([[new Text('What is the weather?')], [new Text('In Berlin.')]], $received);
        $this->assertSame([], $execution->getPendingMessages());
    }

    public function testCallForwardsProgressUpdatesFromInnerAgent()
    {
        $innerAgent = $this->createMock(AgentInterface::class);
        $innerAgent->expects($this->once())
            ->method('call')
            ->willReturn(new Execution(static function (): \Generator {
                yield new Progress('model_request', 'Invoking model.');
                yield new Progress('delta', 'Received a streamed delta.');
                yield new ResultUpdate(new TextResult('hello'));
            }));

        $agent = new SpeechAgent($innerAgent, new SpeechConfiguration());

        $updates = iterator_to_array($agent->call(new MessageBag(Message::ofUser('Hello'))));

        $this->assertCount(3, $updates);
        $this->assertInstanceOf(Progress::class, $updates[0]);
        $this->assertSame('model_request', $updates[0]->getStage());
        $this->assertInstanceOf(Progress::class, $updates[1]);
        $this->assertSame('delta', $updates[1]->getStage());
        $this->assertInstanceOf(ResultUpdate::class, $updates[2]);
        $this->assertSame('hello', $updates[2]->getResult()->getContent());
    }

    private function execution(ResultInterface $result): Execution
    {
        return new Execution(static function () use ($result): \Generator {
            yield new ResultUpdate($result);
        });
    }
}
