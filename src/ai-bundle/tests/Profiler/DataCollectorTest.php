<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\AiBundle\Tests\Profiler;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result as ResultUpdate;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Agent\MessageStore\TraceableMessageStore;
use Symfony\AI\Agent\MockAgent;
use Symfony\AI\Agent\Toolbox\Tool\Subagent;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolFactory\MemoryToolFactory;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Agent\Toolbox\TraceableToolbox;
use Symfony\AI\Agent\TraceableAgent;
use Symfony\AI\AiBundle\Exception\RuntimeException;
use Symfony\AI\AiBundle\Profiler\DataCollector;
use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Platform\Bridge\OpenAi\ModelCatalog;
use Symfony\AI\Platform\CallerStack;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Job\JobHandle;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Metadata\Metadata;
use Symfony\AI\Platform\PlainConverter;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\ChoiceResult;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\JobResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\AI\Platform\TraceablePlatform;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Platform\Vector\Vector as PlatformVector;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\InMemory\Store;
use Symfony\AI\Store\TraceableStore;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\EventSourceHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\Uuid;

class DataCollectorTest extends TestCase
{
    public function testCollectsDataForNonStreamingResponse()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);
        $messageBag = new MessageBag(Message::ofUser(new Text('Hello')));
        $result = new TextResult('Assistant response');

        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($result), $this->createStub(RawResultInterface::class)));

        $result = $traceablePlatform->invoke('gpt-4o', $messageBag, ['stream' => false]);
        $this->assertSame('Assistant response', $result->asText());

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], [], []);
        $dataCollector->lateCollect();

        $this->assertCount(1, $dataCollector->getPlatformCalls());
        $this->assertSame('Assistant response', $dataCollector->getPlatformCalls()[0]['result']);
        $this->assertSame('text', $dataCollector->getPlatformCalls()[0]['result_type']);
    }

    public function testCollectsDataForStreamingResponse()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);
        $messageBag = new MessageBag(Message::ofUser(new Text('Hello')));
        $result = new StreamResult(
            (static function () {
                yield new TextDelta('Assistant ');
                yield new TextDelta('response');
            })(),
        );

        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($result), $this->createStub(RawResultInterface::class)));

        $result = $traceablePlatform->invoke('gpt-4o', $messageBag, ['stream' => true]);
        $text = implode('', array_map(static fn ($chunk) => $chunk instanceof TextDelta ? $chunk->getText() : '', iterator_to_array($result->asStream())));
        $this->assertSame('Assistant response', $text);

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], [], []);
        $dataCollector->lateCollect();

        $this->assertCount(1, $dataCollector->getPlatformCalls());
        $this->assertSame('Assistant response', $dataCollector->getPlatformCalls()[0]['result']);
        $this->assertSame('text', $dataCollector->getPlatformCalls()[0]['result_type']);
    }

    public function testCollectsDataForUnconsumedStreamingResponse()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);
        $messageBag = new MessageBag(Message::ofUser(new Text('Hello')));
        $result = new StreamResult(
            (static function () {
                yield new TextDelta('Assistant ');
                yield new TextDelta('response');
            })(),
        );

        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($result), $this->createStub(RawResultInterface::class)));

        // Invoke but do NOT consume the stream
        $traceablePlatform->invoke('gpt-4o', $messageBag, ['stream' => true]);

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], [], []);
        $dataCollector->lateCollect();

        $this->assertCount(1, $dataCollector->getPlatformCalls());
        $this->assertNull($dataCollector->getPlatformCalls()[0]['result']);
        $this->assertSame('text', $dataCollector->getPlatformCalls()[0]['result_type']);
    }

    public function testStreamSpanningServiceResetIsNotCollectedForNextRequest()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);
        $messageBag = new MessageBag(Message::ofUser(new Text('Hello')));
        $result = new StreamResult(
            (static function () {
                yield new TextDelta('Assistant ');
                yield new TextDelta('response');
            })(),
        );

        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($result), $this->createStub(RawResultInterface::class)));

        $stream = $traceablePlatform->invoke('gpt-4o', $messageBag, ['stream' => true])->asStream();
        $stream->current();

        // The services resetter runs between two units of work of a long-running process
        $traceablePlatform->reset();

        $text = '';
        foreach ($stream as $chunk) {
            $text .= $chunk instanceof TextDelta ? $chunk->getText() : '';
        }
        $this->assertSame('Assistant response', $text);

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], [], []);
        $dataCollector->lateCollect();

        $this->assertCount(0, $dataCollector->getPlatformCalls());
    }

    public function testCollectsDataForToolCallResult()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);
        $messageBag = new MessageBag(Message::ofUser(new Text('Call a tool')));
        $toolCall = new ToolCall('call_123', 'my_tool', ['arg' => 'value']);
        $toolCallResult = new ToolCallResult([$toolCall]);

        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($toolCallResult), $this->createStub(RawResultInterface::class)));

        $result = $traceablePlatform->invoke('gpt-4o', $messageBag, ['stream' => false]);
        $this->assertSame([$toolCall], $result->asToolCalls());

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], [], []);
        $dataCollector->lateCollect();

        $this->assertCount(1, $dataCollector->getPlatformCalls());
        $this->assertSame('tool_calls', $dataCollector->getPlatformCalls()[0]['result_type']);
    }

    public function testCollectsDataForVectorResult()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);
        $vector = new PlatformVector([0.1, 0.2, 0.3]);
        $vectorResult = new VectorResult([$vector]);

        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($vectorResult), $this->createStub(RawResultInterface::class)));

        $result = $traceablePlatform->invoke('text-embedding-3-small', 'Hello world');
        $this->assertSame([$vector], $result->asVectors());

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], [], []);
        $dataCollector->lateCollect();

        $this->assertCount(1, $dataCollector->getPlatformCalls());
        $this->assertSame('vectors', $dataCollector->getPlatformCalls()[0]['result_type']);
    }

    /**
     * A job has not produced anything yet, so there is nothing to render as a result - what the
     * profiler can show is the handle needed to follow the job up.
     */
    public function testCollectsDataForJobResult()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);
        $jobResult = new JobResult(new JobHandle('task-1', ['mime_type' => 'video/mp4'], 'minimax'));

        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($jobResult), $this->createStub(RawResultInterface::class)));

        $traceablePlatform->invoke('MiniMax-Hailuo-02', 'A cat playing the piano');

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], [], []);
        $dataCollector->lateCollect();

        $call = $dataCollector->getPlatformCalls()[0];

        $this->assertSame('job', $call['result_type']);
        $this->assertSame('task-1', $call['result']['id']);
        $this->assertSame('minimax', $call['result']['provider']);
    }

    public function testRecordsErrorWhenResultConversionFails()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);
        $messageBag = new MessageBag(Message::ofUser(new Text('Hello')));
        $exception = new RateLimitExceededException();

        $failingConverter = $this->createMock(ResultConverterInterface::class);
        $failingConverter->method('convert')->willThrowException($exception);
        $failingConverter->method('getTokenUsageExtractor')->willReturn(null);

        $platform->method('invoke')->willReturn(
            new DeferredResult($failingConverter, $this->createStub(RawResultInterface::class))
        );

        $deferred = $traceablePlatform->invoke('gpt-4o', $messageBag, ['stream' => false]);

        try {
            $deferred->getResult();
            $this->fail('Expected RateLimitExceededException to be thrown.');
        } catch (RateLimitExceededException) {
        }

        // lateCollect() must not re-throw, otherwise it would replace the user's response with a 500.
        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], [], []);
        $dataCollector->lateCollect();

        $calls = $dataCollector->getPlatformCalls();
        $this->assertCount(1, $calls);
        $this->assertSame('error', $calls[0]['result_type']);
        $this->assertNull($calls[0]['result']);
        $this->assertInstanceOf(Metadata::class, $calls[0]['metadata']);
        $this->assertArrayHasKey('error', $calls[0]);
        $this->assertSame(RateLimitExceededException::class, $calls[0]['error']['class']);
        $this->assertSame('Rate limit exceeded.', $calls[0]['error']['message']);
    }

    public function testRecordsCallsThatFailBeforeThereIsAResult()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(function (string $model): DeferredResult {
            if ('unknown' === $model) {
                throw new ModelNotFoundException('Model "unknown" not found.');
            }

            return new DeferredResult(new PlainConverter(new TextResult('Hi')), $this->createStub(RawResultInterface::class));
        });
        $traceablePlatform = new TraceablePlatform($platform);

        try {
            $traceablePlatform->invoke('unknown', 'Hello');
            $this->fail('Expected ModelNotFoundException to be thrown.');
        } catch (ModelNotFoundException) {
        }
        $traceablePlatform->invoke('gpt-4o', 'Hello');

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], [], []);
        $dataCollector->lateCollect();
        $dataCollector = unserialize(serialize($dataCollector));

        $calls = $dataCollector->getPlatformCalls();
        $this->assertSame(['unknown', 'gpt-4o'], array_column($calls, 'model'));
        $this->assertSame(['error', 'text'], array_column($calls, 'result_type'));
        $this->assertNull($calls[0]['result']);
        $this->assertSame([], $calls[0]['tool_calls']);
        $this->assertSame(['class' => ModelNotFoundException::class, 'message' => 'Model "unknown" not found.'], $calls[0]['error']);
        $this->assertArrayNotHasKey('exception', $calls[0]);
    }

    public function testAFailedCallThatCannotBeSerializedDoesNotBreakTheProfile()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willThrowException(new ModelNotFoundException('Model "unknown" not found.'));
        $traceablePlatform = new TraceablePlatform($platform);

        try {
            $traceablePlatform->invoke('unknown', new \SplFileInfo(__FILE__), ['callback' => static fn () => null, 'temperature' => 0.5]);
            $this->fail('Expected ModelNotFoundException to be thrown.');
        } catch (ModelNotFoundException) {
        }

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], [], []);
        $dataCollector->lateCollect();
        $dataCollector = unserialize(serialize($dataCollector));

        $calls = $dataCollector->getPlatformCalls();
        $this->assertSame(\SplFileInfo::class, $calls[0]['input']);
        $this->assertSame(['callback' => \Closure::class, 'temperature' => 0.5], $calls[0]['options']);
        $this->assertSame(ModelNotFoundException::class, $calls[0]['error']['class']);
    }

    public function testCollectsDataForObjectResult()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);
        $messageBag = new MessageBag(Message::ofUser(new Text('Return structured data')));
        $data = (object) ['key' => 'value', 'number' => 42];
        $objectResult = new ObjectResult($data);

        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($objectResult), $this->createStub(RawResultInterface::class)));

        $result = $traceablePlatform->invoke('gpt-4o', $messageBag, ['stream' => false]);
        $this->assertSame($data, $result->asObject());

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], [], []);
        $dataCollector->lateCollect();

        $this->assertCount(1, $dataCollector->getPlatformCalls());
        $this->assertSame('text', $dataCollector->getPlatformCalls()[0]['result_type']);
    }

    #[DataProvider('provideReasoningContent')]
    public function testSerializesStructuredResponseWithReasoning(?string $summary, ?string $encryptedContent)
    {
        $response = [
            'id' => 'resp_1',
            'status' => 'completed',
            'model' => 'gpt-5-mini',
            'output' => [
                [
                    'type' => 'reasoning',
                    'id' => 'rs_1',
                    'summary' => null === $summary ? [] : [['type' => 'summary_text', 'text' => $summary]],
                    'encrypted_content' => $encryptedContent,
                ],
                [
                    'type' => 'message',
                    'id' => 'msg_1',
                    'role' => 'assistant',
                    'content' => [['type' => 'output_text', 'text' => '{"answer":"7 hours."}', 'annotations' => []]],
                ],
            ],
        ];
        $httpClient = new MockHttpClient(new MockResponse(json_encode($response, \JSON_THROW_ON_ERROR)));
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new PlatformSubscriber());
        $platform = new TraceablePlatform(Factory::createPlatform('sk-placeholder', $httpClient, new ModelCatalog(), null, null, $dispatcher));

        $result = $platform->invoke('gpt-5-mini', new MessageBag(Message::ofUser('What are the planned hours?')), ['response_format' => ['type' => 'json_object']]);
        $this->assertInstanceOf(MultiPartResult::class, $result->getResult());

        $collector = new DataCollector([$platform], [], [], [], [], []);
        $collector->lateCollect();

        $restored = unserialize(serialize($collector));
        $this->assertInstanceOf(DataCollector::class, $restored);
        $calls = $restored->getPlatformCalls();
        $this->assertCount(1, $calls);
        $this->assertSame([$summary, ['answer' => '7 hours.']], $calls[0]['result']);
        $this->assertSame('text', $calls[0]['result_type']);
        $this->assertInstanceOf(ObjectResult::class, $result->getResult()->getContent()[1]);
        $this->assertSame($result->getRawResult(), $result->getResult()->getContent()[1]->getRawResult());
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function provideReasoningContent(): iterable
    {
        yield 'summary' => ['Calculating the planned hours.', null];
        yield 'encrypted content with empty summary' => [null, 'mock-encrypted-reasoning'];
    }

    public function testSerializesNestedResults()
    {
        $data = (object) ['answer' => '7 hours.'];
        $httpClient = new EventSourceHttpClient(new MockHttpClient(new MockResponse('{}')));
        $rawResult = new RawHttpResult($httpClient->request('POST', 'https://example.com'));
        $objectResult = new ObjectResult($data);
        $objectResult->setRawResult($rawResult);
        $result = new ChoiceResult([
            new MultiPartResult([new ThinkingResult('Calculating.'), $objectResult]),
            new TextResult('Another answer.'),
        ]);
        $platform = $this->createMock(PlatformInterface::class);
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($result), $rawResult));
        $traceablePlatform = new TraceablePlatform($platform);
        $traceablePlatform->invoke('test-model', 'What are the planned hours?');

        $collector = new DataCollector([$traceablePlatform], [], [], [], [], []);
        $collector->lateCollect();

        $restored = unserialize(serialize($collector));
        $this->assertInstanceOf(DataCollector::class, $restored);
        $calls = $restored->getPlatformCalls();
        $this->assertSame('text', $calls[0]['result_type']);
        $this->assertEquals([['Calculating.', $data], 'Another answer.'], $calls[0]['result']);
        $this->assertSame($data, $objectResult->getContent());
        $this->assertSame($rawResult, $objectResult->getRawResult());
    }

    public function testPropagatesMetadataForStreamingResponse()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);
        $messageBag = new MessageBag(Message::ofUser(new Text('Hello')));

        $originalStream = new StreamResult(
            (static function () {
                yield new TextDelta('foo');
                yield new TextDelta('bar');
            })(),
        );
        $originalStream->getMetadata()->add('request_id', 'req-123');

        $platform->method('invoke')->willReturn(
            new DeferredResult(new PlainConverter($originalStream), $this->createStub(RawResultInterface::class))
        );

        $deferred = $traceablePlatform->invoke('gpt-4o', $messageBag, ['stream' => true]);

        $this->assertSame('foobar', implode('', iterator_to_array($deferred->asStream())));

        $this->assertTrue($deferred->getResult()->getMetadata()->has('request_id'));
        $this->assertSame('req-123', $deferred->getResult()->getMetadata()->get('request_id'));
    }

    public function testCollectsDataForMessageStore()
    {
        $traceableMessageStore = new TraceableMessageStore(new InMemoryMessageStore(), new MonotonicClock());
        $traceableMessageStore->save(new MessageBag(
            Message::ofUser('Hello World'),
        ));

        $dataCollector = new DataCollector([], [], [], [$traceableMessageStore], [], []);
        $dataCollector->lateCollect();

        $calls = $dataCollector->getMessages();

        $this->assertArrayHasKey('bag', $calls[0]);
        $this->assertArrayHasKey('saved_at', $calls[0]);
        $this->assertInstanceOf(MessageBag::class, $calls[0]['bag']);
        $this->assertCount(1, $calls[0]['bag']);
        $this->assertInstanceOf(\DateTimeImmutable::class, $calls[0]['saved_at']);
    }

    public function testGetNameReturnsShortName()
    {
        $dataCollector = new DataCollector([], [], [], [], [], []);

        $name = $dataCollector->getName();

        $this->assertSame('ai', $name);
        // Verify it's a short name, not a class name
        $this->assertStringNotContainsString('\\', $name);
        $this->assertStringNotContainsString('DataCollector', $name);
    }

    public function testLateCollectWithRewindableGeneratorAsToolboxes()
    {
        $generator = (static function (): \Generator {
            yield from [];
        })();

        $dataCollector = new DataCollector([], $generator, [], [], [], []);
        $dataCollector->lateCollect();

        $this->assertSame([], $dataCollector->getTools());
        $this->assertSame([], $dataCollector->getToolCalls());
    }

    public function testItCollectDataFromAgent()
    {
        $clock = new MockClock('2020-01-01 10:00:00');

        $traceableAgent = new TraceableAgent(new MockAgent([
            'Hello there' => 'General Kenobi',
        ]), $clock);

        $messageBag = new MessageBag(
            Message::ofUser('Hello there'),
        );

        $traceableAgent->call($messageBag);

        $dataCollector = new DataCollector([], [], [], [], [$traceableAgent], []);
        $dataCollector->lateCollect();

        $this->assertCount(1, $dataCollector->getAgents());
        $this->assertCount(1, $traceableAgent->getCalls());
        $this->assertEquals([
            'input' => $messageBag,
            'options' => [],
            'called_at' => $clock->now(),
            'agent' => '0',
        ], $dataCollector->getAgents()[0]);
    }

    public function testCollectsDataForStores()
    {
        $traceableStore = new TraceableStore(new Store());
        $traceableStore->add(new VectorDocument(Uuid::v7()->toRfc4122(), new Vector([0.1, 0.2, 0.3])));

        $dataCollector = new DataCollector([], [], [], [], [], [$traceableStore]);
        $dataCollector->lateCollect();

        $this->assertCount(1, $dataCollector->getStores());
    }

    public function testDeduplicatesToolsBasedOnNameAndExecutionReference()
    {
        $tool1 = new Tool(
            new ExecutionReference('App\Tool\FirstTool', 'first'),
            'first_tool',
            'Does Something'
        );

        $tool2 = new Tool(
            new ExecutionReference('App\Tool\FirstTool', 'first'),
            'first_tool',
            'Does Something'
        );

        $tool3 = new Tool(
            new ExecutionReference('App\Tool\SecondTool', 'second'),
            'second_tool',
            'Does Something Else'
        );

        $toolbox1 = $this->createStub(ToolboxInterface::class);
        $toolbox1->method('getTools')->willReturn([$tool1, $tool3]);

        $toolbox2 = $this->createStub(ToolboxInterface::class);
        $toolbox2->method('getTools')->willReturn([$tool2, $tool3]);

        $traceableToolbox1 = new TraceableToolbox($toolbox1);
        $traceableToolbox2 = new TraceableToolbox($toolbox2);

        $dataCollector = new DataCollector([], [], [$traceableToolbox1, $traceableToolbox2], [], [], []);
        $dataCollector->lateCollect();

        $tools = $dataCollector->getTools();

        $this->assertCount(2, $tools);
        $this->assertSame('first_tool', $tools[0]->getName());
        $this->assertSame('second_tool', $tools[1]->getName());
    }

    public function testDoesNotDeduplicateToolsWithSameExecutionReferenceButDifferentNames()
    {
        $tool1 = new Tool(
            new ExecutionReference(Subagent::class, '__invoke'),
            'research_agent',
            'Research Agent'
        );

        $tool2 = new Tool(
            new ExecutionReference(Subagent::class, '__invoke'),
            'writer_agent',
            'Writer Agent'
        );

        $toolbox1 = $this->createStub(ToolboxInterface::class);
        $toolbox1->method('getTools')->willReturn([$tool1]);

        $toolbox2 = $this->createStub(ToolboxInterface::class);
        $toolbox2->method('getTools')->willReturn([$tool2]);

        $traceableToolbox1 = new TraceableToolbox($toolbox1);
        $traceableToolbox2 = new TraceableToolbox($toolbox2);

        $dataCollector = new DataCollector([], [], [$traceableToolbox1, $traceableToolbox2], [], [], []);
        $dataCollector->lateCollect();

        $tools = $dataCollector->getTools();

        $this->assertCount(2, $tools);
        $this->assertSame('research_agent', $tools[0]->getName());
        $this->assertSame('writer_agent', $tools[1]->getName());
    }

    public function testItCollectsConfiguredInstancesWithTheirServiceIds()
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([]);

        $dataCollector = new DataCollector(
            ['ai.platform.openai' => new TraceablePlatform($this->createStub(PlatformInterface::class))],
            ['ai.toolbox.default' => new TraceableToolbox($toolbox)],
            [],
            ['ai.message_store.default' => new TraceableMessageStore(new InMemoryMessageStore(), new MockClock())],
            ['ai.agent.blog' => new TraceableAgent(new MockAgent()), 'ai.agent.movies' => new TraceableAgent(new MockAgent())],
            ['ai.store.memory.main' => new TraceableStore(new Store())],
        );
        $dataCollector->lateCollect();

        $this->assertSame(['ai.platform.openai'], $dataCollector->getConfiguredPlatforms());
        $this->assertSame(['ai.toolbox.default'], $dataCollector->getConfiguredToolboxes());
        $this->assertSame(['ai.message_store.default'], $dataCollector->getConfiguredMessageStores());
        $this->assertSame(['ai.agent.blog', 'ai.agent.movies'], $dataCollector->getConfiguredAgents());
        $this->assertSame(['ai.store.memory.main'], $dataCollector->getConfiguredStores());
    }

    public function testConfiguredInstancesAreEmptyBeforeCollecting()
    {
        $dataCollector = new DataCollector([new TraceablePlatform($this->createStub(PlatformInterface::class))], [], [], [], [], []);

        $this->assertSame([], $dataCollector->getConfiguredPlatforms());
        $this->assertFalse($dataCollector->hasCalls());
    }

    public function testItHasNoCallsWithoutAnyTracedCall()
    {
        $dataCollector = new DataCollector([new TraceablePlatform($this->createStub(PlatformInterface::class))], [], [], [], [], [new TraceableStore(new Store())]);
        $dataCollector->lateCollect();

        $this->assertFalse($dataCollector->hasCalls());
    }

    public function testItHasCallsWithoutPlatformCall()
    {
        $traceableStore = new TraceableStore(new Store());
        $traceableStore->add(new VectorDocument(Uuid::v7()->toRfc4122(), new Vector([0.1, 0.2, 0.3])));

        $dataCollector = new DataCollector([new TraceablePlatform($this->createStub(PlatformInterface::class))], [], [], [], [], [$traceableStore]);
        $dataCollector->lateCollect();

        $this->assertTrue($dataCollector->hasCalls());
        $this->assertSame([], $dataCollector->getPlatformCalls());
    }

    public function testCollectsDataForPlayableBinaryResult()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter(new BinaryResult('audio-bytes', 'audio/mpeg')), $this->createStub(RawResultInterface::class)));

        $traceablePlatform->invoke('tts-1', 'Hello', ['voice' => 'coral'])->getResult();

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], [], []);
        $dataCollector->lateCollect();

        $call = $dataCollector->getPlatformCalls()[0];
        $this->assertSame('binary', $call['result_type']);
        $this->assertSame([
            'mime_type' => 'audio/mpeg',
            'size' => 11,
            'data_uri' => 'data:audio/mpeg;base64,'.base64_encode('audio-bytes'),
        ], $call['result']);
    }

    public function testDoesNotKeepDataOfNonPlayableBinaryResult()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter(new BinaryResult('%PDF-1.7', 'application/pdf')), $this->createStub(RawResultInterface::class)));

        $traceablePlatform->invoke('pdf-model', 'Render')->getResult();

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], [], []);
        $dataCollector->lateCollect();

        $this->assertSame([
            'mime_type' => 'application/pdf',
            'size' => 8,
            'data_uri' => null,
        ], $dataCollector->getPlatformCalls()[0]['result']);
    }

    public function testLinksToolResultsToThePlatformCallRequestingThem()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);
        $weatherCall = new ToolCall('call_1', 'weather', ['city' => 'Berlin']);
        $calendarCall = new ToolCall('call_2', 'calendar', ['day' => 'today']);
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter(new ToolCallResult([$weatherCall, $calendarCall])), $this->createStub(RawResultInterface::class)));

        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturnCallback(static fn (ToolCall $toolCall): ToolResult => new ToolResult($toolCall, 'result of '.$toolCall->getName()));
        $traceableToolbox = new TraceableToolbox($toolbox);

        $traceablePlatform->invoke('gpt-4o', new MessageBag(Message::ofUser('Weather?')))->getResult();
        $weatherResult = $traceableToolbox->execute($weatherCall);
        $unrelatedResult = $traceableToolbox->execute(new ToolCall('call_3', 'clock'));

        $dataCollector = new DataCollector([$traceablePlatform], [$traceableToolbox], [], [], [], []);
        $dataCollector->lateCollect();

        $this->assertSame([0 => $weatherResult], $dataCollector->getPlatformCalls()[0]['tool_results']);
        $this->assertSame([$weatherResult, $unrelatedResult], $dataCollector->getToolCalls());
    }

    public function testCountsMessagesAlreadySentWithAnEarlierPlatformCall()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $traceablePlatform = new TraceablePlatform($platform);
        $platform->method('invoke')->willReturnCallback(fn (): DeferredResult => new DeferredResult(new PlainConverter(new TextResult('Answer')), $this->createStub(RawResultInterface::class)));

        $firstRound = new MessageBag(Message::forSystem('You are helpful.'), Message::ofUser('Weather?'));
        $secondRound = $firstRound->with(Message::ofAssistant('Let me check.'))->with(Message::ofUser('In Berlin.'));
        $otherConversation = new MessageBag(Message::forSystem('You are helpful.'), Message::ofUser('Time?'));

        $traceablePlatform->invoke('gpt-4o', $firstRound);
        $traceablePlatform->invoke('gpt-4o', $secondRound);
        $traceablePlatform->invoke('gpt-4o', $otherConversation);
        $traceablePlatform->invoke('tts-1', 'Answer');

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], [], []);
        $dataCollector->lateCollect();

        $this->assertSame([0, 2, 0, 0], array_column($dataCollector->getPlatformCalls(), 'known_messages'));
    }

    public function testAttributesPlatformCallsToTheAgentCallsTheyWereMadeIn()
    {
        $callerStack = new CallerStack();
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(fn (): DeferredResult => new DeferredResult(new PlainConverter(new TextResult('Answer')), $this->createStub(RawResultInterface::class)));
        $traceablePlatform = new TraceablePlatform($platform, null, $callerStack);

        $conference = $this->createStub(AgentInterface::class);
        $conference->method('getName')->willReturn('conference');
        $conference->method('call')->willReturnCallback(static fn (): Execution => new Execution(static function () use ($traceablePlatform): \Generator {
            yield new ResultUpdate($traceablePlatform->invoke('gpt-4o', 'Doctrine?')->getResult());
        }));
        $traceableConference = new TraceableAgent($conference, new MonotonicClock(), null, $callerStack);

        $default = $this->createStub(AgentInterface::class);
        $default->method('getName')->willReturn('default');
        $default->method('call')->willReturnCallback(static fn (): Execution => new Execution(static function () use ($traceablePlatform, $traceableConference): \Generator {
            $traceablePlatform->invoke('gpt-4o', 'Which talks?')->getResult();
            $traceableConference->call('Doctrine?')->getContent();

            yield new ResultUpdate($traceablePlatform->invoke('gpt-4o', 'Summarize')->getResult());
        }));
        $traceableDefault = new TraceableAgent($default, new MonotonicClock(), null, $callerStack);

        $traceablePlatform->invoke('whisper-1', 'audio')->getResult();
        $traceableDefault->call('Which talks?')->getContent();

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], ['ai.agent.default' => $traceableDefault, 'ai.agent.conference' => $traceableConference], []);
        $dataCollector->lateCollect();

        $default = ['agent' => 'ai.agent.default', 'run' => 1];
        $conference = ['agent' => 'ai.agent.conference', 'run' => 2];
        $this->assertSame([[], [$default], [$default, $conference], [$default]], array_column($dataCollector->getPlatformCalls(), 'callers'));
        $this->assertSame(['ai.agent.default', 'ai.agent.conference'], array_column($dataCollector->getAgents(), 'agent'));
    }

    public function testTellsAgentsWithTheSameNameApart()
    {
        $callerStack = new CallerStack();
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(fn (): DeferredResult => new DeferredResult(new PlainConverter(new TextResult('Answer')), $this->createStub(RawResultInterface::class)));
        $traceablePlatform = new TraceablePlatform($platform, null, $callerStack);

        $agents = [];
        foreach (['app.first', 'app.second', 'untraced'] as $id) {
            $agents[$id] = new TraceableAgent($this->createAgent('agent', static function () use ($traceablePlatform, $id): \Generator {
                yield new ResultUpdate($traceablePlatform->invoke($id, 'Hello')->getResult());
            }), new MonotonicClock(), null, $callerStack);
            $agents[$id]->call('Hello')->getContent();
        }
        unset($agents['untraced']);

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], $agents, []);
        $dataCollector->lateCollect();

        $this->assertSame([
            [['agent' => 'app.first', 'run' => 1]],
            [['agent' => 'app.second', 'run' => 2]],
            [['agent' => 'agent', 'run' => null]],
        ], array_column($dataCollector->getPlatformCalls(), 'callers'));
    }

    public function testKeepsTheNameOfAnAgentThatIsNotTraced()
    {
        $callerStack = new CallerStack();
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter(new TextResult('Answer')), $this->createStub(RawResultInterface::class)));
        $traceablePlatform = new TraceablePlatform($platform, null, $callerStack);

        $callerStack->within(['agent' => 'untraced', 'call' => 0], static fn (): DeferredResult => $traceablePlatform->invoke('gpt-4o', 'Hello'));

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], [], []);
        $dataCollector->lateCollect();

        $this->assertSame([['agent' => 'untraced', 'run' => null]], $dataCollector->getPlatformCalls()[0]['callers']);
    }

    public function testCollectsWhatTheAgentsUse()
    {
        $dependencies = [
            'agents' => ['ai.agent.main' => ['platforms' => ['ai.platform.openai'], 'tools' => ['clock' => null], 'stores' => []]],
            'toolboxes' => ['ai.toolbox.main' => ['clock' => null]],
            'unassigned_tools' => ['weather'],
        ];

        $dataCollector = new DataCollector([], [], [], [], [], [], $dependencies);
        $this->assertSame([], $dataCollector->getDependencies());

        $dataCollector->lateCollect();

        $this->assertSame($dependencies, $dataCollector->getDependencies());
    }

    public function testRecordsThePlatformOfEachCall()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter(new TextResult('Answer')), $this->createStub(RawResultInterface::class)));
        $openAi = new TraceablePlatform($platform);
        $anthropic = new TraceablePlatform($platform);
        $openAi->invoke('gpt-4o', 'Hello');
        $anthropic->invoke('claude-sonnet', 'Hello');

        $dataCollector = new DataCollector(['ai.platform.openai' => $openAi, 'ai.platform.anthropic' => $anthropic], [], [], [], [], []);
        $dataCollector->lateCollect();

        $this->assertSame(['ai.platform.openai', 'ai.platform.anthropic'], array_column($dataCollector->getPlatformCalls(), 'platform'));
    }

    public function testTimelineKeepsTheCallsOfInterleavedAgentCallsTogether()
    {
        $callerStack = new CallerStack();
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(fn (): DeferredResult => new DeferredResult(new PlainConverter(new TextResult('Answer')), $this->createStub(RawResultInterface::class)));
        $traceablePlatform = new TraceablePlatform($platform, null, $callerStack);

        $subagent = new TraceableAgent($this->createAgent('sub', static function () use ($traceablePlatform): \Generator {
            $traceablePlatform->invoke('sub', 'Help')->getResult();

            yield new ResultUpdate(new TextResult('Helped'));
        }), new MonotonicClock(), null, $callerStack);
        $agentRun = static fn (string $name, ?TraceableAgent $subagent = null): \Closure => static function () use ($traceablePlatform, $name, $subagent): \Generator {
            $traceablePlatform->invoke($name.'-1', $name)->getResult();
            yield new Progress('first');
            $subagent?->call('Help')->getContent();
            yield new Progress('second');
            $traceablePlatform->invoke($name.'-2', $name)->getResult();

            yield new ResultUpdate(new TextResult($name));
        };
        $one = new TraceableAgent($this->createAgent('one', $agentRun('one', $subagent)), new MonotonicClock(), null, $callerStack);
        $two = new TraceableAgent($this->createAgent('two', $agentRun('two')), new MonotonicClock(), null, $callerStack);

        // Streamed executions read alternately interleave the platform calls of both agent calls
        $first = $one->call('One')->getIterator();
        $second = $two->call('Two')->getIterator();
        $this->assertInstanceOf(\Generator::class, $first);
        $this->assertInstanceOf(\Generator::class, $second);
        $first->current();
        $second->current();
        while ($first->valid() || $second->valid()) {
            $first->next();
            $second->next();
        }

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], ['ai.agent.one' => $one, 'ai.agent.two' => $two, 'ai.agent.sub' => $subagent], []);
        $dataCollector->lateCollect();

        $this->assertSame(['one-1', 'two-1', 'sub', 'one-2', 'two-2'], array_column($dataCollector->getPlatformCalls(), 'model'));
        $this->assertSame([
            ['type' => 'agent', 'agent' => 0, 'depth' => 0, 'last' => false, 'next_depth' => 1, 'guides' => []],
            ['type' => 'call', 'call' => 0, 'depth' => 1, 'last' => false, 'next_depth' => 2, 'guides' => []],
            ['type' => 'agent', 'agent' => 2, 'depth' => 2, 'last' => true, 'next_depth' => 3, 'guides' => [1]],
            ['type' => 'call', 'call' => 2, 'depth' => 3, 'last' => true, 'next_depth' => 1, 'guides' => [1]],
            ['type' => 'call', 'call' => 3, 'depth' => 1, 'last' => true, 'next_depth' => 0, 'guides' => []],
            ['type' => 'agent', 'agent' => 1, 'depth' => 0, 'last' => true, 'next_depth' => 1, 'guides' => []],
            ['type' => 'call', 'call' => 1, 'depth' => 1, 'last' => false, 'next_depth' => 1, 'guides' => []],
            ['type' => 'call', 'call' => 4, 'depth' => 1, 'last' => true, 'next_depth' => 0, 'guides' => []],
        ], $dataCollector->getTimeline());
    }

    public function testTimelineListsToolCallsAfterThePlatformCallRequestingThemAndTheRestAtTheEnd()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter(new ToolCallResult([new ToolCall('call_1', 'clock')])), $this->createStub(RawResultInterface::class)));
        $traceablePlatform = new TraceablePlatform($platform);
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturnCallback(static fn (ToolCall $toolCall): ToolResult => new ToolResult($toolCall, 'done'));
        $traceableToolbox = new TraceableToolbox($toolbox);
        $traceableAgent = new TraceableAgent($this->createAgent('idle', static function (): \Generator {
            yield new ResultUpdate(new TextResult('Nothing to do'));
        }));

        $traceablePlatform->invoke('gpt-4o', 'What time is it?')->getResult();
        $traceableToolbox->execute(new ToolCall('call_1', 'clock'));
        $traceableToolbox->execute(new ToolCall('call_2', 'weather'));
        $traceableAgent->call('Hello')->getContent();

        $dataCollector = new DataCollector([$traceablePlatform], [$traceableToolbox], [], [], [$traceableAgent], []);
        $dataCollector->lateCollect();

        $this->assertSame([
            ['call', 0, null, null],
            ['tool', 0, 0, null],
            ['agent', null, null, null],
            ['tool', null, null, 1],
        ], array_map(static fn (array $item): array => [$item['type'], $item['call'] ?? null, $item['tool'] ?? null, $item['result'] ?? null], $dataCollector->getTimeline()));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTimelineLinksToolCallsThatAreNotTheWholeResult(bool $stream)
    {
        $toolCall = new ToolCall('call_1', 'clock');
        $results = $stream ? [
            new StreamResult((static function () use ($toolCall): \Generator {
                yield new TextDelta('Let me look.');
                yield new ToolCallComplete([$toolCall]);
            })()),
            new StreamResult((static function (): \Generator {
                yield new TextDelta('Noon');
            })()),
        ] : [
            new MultiPartResult([new TextResult('Let me look.'), new ToolCallResult([$toolCall])]),
            new TextResult('Noon'),
        ];

        $this->assertSame([
            'agent ai.agent.main',
            '  call main',
            '  tool clock: tick 1',
            '  call main',
        ], $this->runAgentAndDescribeTimeline($results, ['stream' => $stream]));
    }

    public function testTimelineKeepsToolCallsWithTheSameIdApart()
    {
        $this->assertSame([
            'agent ai.agent.main',
            '  call main',
            '  tool clock: tick 1',
            '  tool clock: tick 2',
            '  call main',
            '  tool clock: tick 3',
            '  call main',
        ], $this->runAgentAndDescribeTimeline([
            new ToolCallResult([new ToolCall('', 'clock'), new ToolCall('', 'clock')]),
            new ToolCallResult([new ToolCall('', 'clock')]),
            new TextResult('Noon'),
        ]));
    }

    public function testTimelineNestsEachSubagentUnderTheToolCallItRanIn()
    {
        $this->assertSame([
            'agent ai.agent.main',
            '  call main',
            '  tool weather: Sunny',
            '    agent ai.agent.weather',
            '      call weather',
            '  tool calendar: Free',
            '    agent ai.agent.calendar',
            '      call calendar',
            '  call main',
        ], $this->runAgentAndDescribeTimeline([
            new ToolCallResult([new ToolCall('1', 'weather', ['message' => 'Rain?']), new ToolCall('2', 'calendar', ['message' => 'Busy?'])]),
            new TextResult('Go out'),
        ]));
    }

    public function testTimelineShowsRequestedToolCallsThatWereNotExecuted()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter(new ToolCallResult([new ToolCall('', 'clock'), new ToolCall('', 'weather')])), $this->createStub(RawResultInterface::class)));
        $traceablePlatform = new TraceablePlatform($platform);
        $traceablePlatform->invoke('main', 'Hello')->getResult();

        $dataCollector = new DataCollector([$traceablePlatform], [], [], [], [], []);
        $dataCollector->lateCollect();

        $this->assertSame(['call main', 'tool clock: not executed', 'tool weather: not executed'], $this->describeTimeline($dataCollector));
    }

    public function testTimelineListsToolCallsExecutedOutsideOfAnyAgent()
    {
        $callerStack = new CallerStack();
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter(new TextResult('Answer')), $this->createStub(RawResultInterface::class)));
        $traceablePlatform = new TraceablePlatform($platform, null, $callerStack);
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturnCallback(static fn (ToolCall $toolCall): ToolResult => new ToolResult(
            $toolCall,
            'translate' === $toolCall->getName() ? $traceablePlatform->invoke('translator', 'Hallo')->asText() : 'done',
        ));
        $traceableToolbox = new TraceableToolbox($toolbox, null, $callerStack);

        $clockCall = new ToolCall('', 'clock');
        $traceableToolbox->execute($clockCall);
        $traceableToolbox->execute(new ToolCall('', 'translate'));
        $traceableToolbox->execute($clockCall);

        $dataCollector = new DataCollector([$traceablePlatform], [$traceableToolbox], [], [], [], []);
        $dataCollector->lateCollect();

        $this->assertSame(['tool translate: Answer', '  call translator', 'tool clock: done', 'tool clock: done'], $this->describeTimeline($dataCollector));
    }

    public function testTimelineShowsFailedToolCalls()
    {
        $callerStack = new CallerStack();
        $requested = new ToolCall('', 'clock');
        $retried = new ToolCall('', 'weather');
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(fn (string $model): DeferredResult => new DeferredResult(
            new PlainConverter('main' === $model ? new ToolCallResult([$requested, $retried]) : new TextResult('Answer')),
            $this->createStub(RawResultInterface::class),
        ));
        $traceablePlatform = new TraceablePlatform($platform, null, $callerStack);
        $attempts = 0;
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturnCallback(static function (ToolCall $toolCall) use ($traceablePlatform, &$attempts): ToolResult {
            if ('weather' === $toolCall->getName() && 2 === ++$attempts) {
                return new ToolResult($toolCall, 'Sunny');
            }
            if ('translate' === $toolCall->getName()) {
                $traceablePlatform->invoke('translator', 'Hallo')->asText();
            }

            throw new RuntimeException($toolCall->getName().' is broken');
        });
        $traceableToolbox = new TraceableToolbox($toolbox, null, $callerStack);

        $traceablePlatform->invoke('main', 'Hello')->getResult();
        foreach ([$requested, $retried, $retried, new ToolCall('', 'translate'), new ToolCall('', 'calendar')] as $toolCall) {
            try {
                $traceableToolbox->execute($toolCall);
            } catch (RuntimeException) {
            }
        }

        $dataCollector = new DataCollector([$traceablePlatform], [$traceableToolbox], [], [], [], []);
        $dataCollector->lateCollect();
        $dataCollector = unserialize(serialize($dataCollector));
        $this->assertInstanceOf(DataCollector::class, $dataCollector);

        $this->assertSame([
            'call main',
            'tool clock: clock is broken',
            'tool weather: Sunny',
            'tool translate: translate is broken',
            '  call translator',
            'tool calendar: calendar is broken',
        ], $this->describeTimeline($dataCollector));
        $this->assertCount(1, $dataCollector->getToolCalls());
    }

    /**
     * Runs a main agent with a clock and two subagents as tools.
     *
     * @param list<ResultInterface> $results
     * @param array<string, mixed>  $options
     *
     * @return list<string>
     */
    private function runAgentAndDescribeTimeline(array $results, array $options = []): array
    {
        $queue = ['main' => $results, 'weather' => [new TextResult('Sunny')], 'calendar' => [new TextResult('Free')]];
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(function (string $model) use (&$queue): DeferredResult {
            $result = array_shift($queue[$model]);
            $this->assertInstanceOf(ResultInterface::class, $result);

            return new DeferredResult(new PlainConverter($result), $this->createStub(RawResultInterface::class));
        });

        $callerStack = new CallerStack();
        $traceablePlatform = new TraceablePlatform($platform, null, $callerStack);
        $weather = new TraceableAgent(new Agent($traceablePlatform, 'weather', [], [], 'weather'), new MonotonicClock(), null, $callerStack);
        $calendar = new TraceableAgent(new Agent($traceablePlatform, 'calendar', [], [], 'calendar'), new MonotonicClock(), null, $callerStack);

        $clock = new class {
            private int $ticks = 0;

            public function __invoke(): string
            {
                return 'tick '.++$this->ticks;
            }
        };
        $weatherTool = new Subagent($weather);
        $calendarTool = new Subagent($calendar);
        $toolFactory = (new MemoryToolFactory())
            ->addTool($clock, 'clock', 'Tells the time')
            ->addTool($weatherTool, 'weather', 'Knows the weather')
            ->addTool($calendarTool, 'calendar', 'Knows the calendar');
        $toolbox = new TraceableToolbox(new Toolbox([$clock, $weatherTool, $calendarTool], $toolFactory), null, $callerStack);
        $main = new TraceableAgent(new Agent($traceablePlatform, 'main', [], [], 'main', $toolbox), new MonotonicClock(), null, $callerStack);

        $content = $main->call('Hello', $options)->getContent();
        if ($content instanceof \Traversable) {
            iterator_to_array($content, false);
        }

        $dataCollector = new DataCollector([$traceablePlatform], [$toolbox], [], [], ['ai.agent.main' => $main, 'ai.agent.weather' => $weather, 'ai.agent.calendar' => $calendar], []);
        $dataCollector->lateCollect();

        // The profiler reads the collector back from its storage
        $dataCollector = unserialize(serialize($dataCollector));
        $this->assertInstanceOf(DataCollector::class, $dataCollector);

        return $this->describeTimeline($dataCollector);
    }

    /**
     * @return list<string>
     */
    private function describeTimeline(DataCollector $dataCollector): array
    {
        $platformCalls = $dataCollector->getPlatformCalls();

        return array_map(static function (array $item) use ($dataCollector, $platformCalls): string {
            if ('tool' === $item['type']) {
                if (isset($item['failure'])) {
                    $failure = $dataCollector->getToolFailures()[$item['failure']];

                    return str_repeat('  ', $item['depth']).'tool '.$failure['tool_call']->getName().': '.$failure['message'];
                }

                $result = isset($item['result']) ? $dataCollector->getToolCalls()[$item['result']] : $platformCalls[$item['call']]['tool_results'][$item['tool']] ?? null;
                $toolCall = isset($item['result']) ? $result->getToolCall() : $platformCalls[$item['call']]['tool_calls'][$item['tool']];
                $label = $toolCall->getName().': '.($result?->getResult() ?? $platformCalls[$item['call'] ?? null]['tool_failures'][$item['tool']]['message'] ?? 'not executed');
            } else {
                $label = 'agent' === $item['type'] ? $dataCollector->getAgents()[$item['agent']]['agent'] : $platformCalls[$item['call']]['model'];
            }

            return str_repeat('  ', $item['depth']).$item['type'].' '.$label;
        }, $dataCollector->getTimeline());
    }

    /**
     * @param \Closure(): \Generator<int, \Symfony\AI\Agent\Execution\UpdateInterface, mixed, void> $run
     */
    private function createAgent(string $name, \Closure $run): AgentInterface
    {
        $agent = $this->createStub(AgentInterface::class);
        $agent->method('getName')->willReturn($name);
        $agent->method('call')->willReturnCallback(static fn (): Execution => new Execution($run));

        return $agent;
    }
}
