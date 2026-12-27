<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Test\Recording;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Anthropic\Factory as AnthropicFactory;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\DocumentUrl;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlainConverter;
use Symfony\AI\Platform\ProviderInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\AI\Platform\Test\MockPlatformFactory as MockFactory;
use Symfony\AI\Platform\Test\Recording\Cassette;
use Symfony\AI\Platform\Test\Recording\RecordingProvider;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class RecordingProviderTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/ai-recording-provider-'.bin2hex(random_bytes(6)).'.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function testRecordsResultToCassette()
    {
        $provider = new RecordingProvider(
            MockFactory::createProvider('hello'),
            new Cassette($this->path),
            true,
        );

        $result = $provider->invoke('any-model', 'q');

        $this->assertSame('hello', $result->asText());
        $this->assertFileExists($this->path);
    }

    public function testReplaysWithoutInvokingInnerProvider()
    {
        $recorder = new RecordingProvider(MockFactory::createProvider('hello'), new Cassette($this->path), true);
        $recorder->invoke('any-model', 'q');

        $replay = new RecordingProvider($this->throwingProvider(), new Cassette($this->path), false);

        $this->assertSame('hello', $replay->invoke('any-model', 'q')->asText());
    }

    public function testRecordsAutomaticallyWhenCassetteMissing()
    {
        $provider = new RecordingProvider(MockFactory::createProvider('hello'), new Cassette($this->path));

        $this->assertSame('hello', $provider->invoke('any-model', 'q')->asText());
        $this->assertFileExists($this->path);
    }

    public function testReplaysAutomaticallyWhenCassetteExists()
    {
        $recorder = new RecordingProvider(MockFactory::createProvider('hello'), new Cassette($this->path));
        $recorder->invoke('any-model', 'q');

        $replay = new RecordingProvider($this->throwingProvider(), new Cassette($this->path));

        $this->assertSame('hello', $replay->invoke('any-model', 'q')->asText());
    }

    public function testReplaysObjectResult()
    {
        $this->record(MockFactory::createProvider(static fn (): ObjectResult => new ObjectResult((object) ['answer' => 42])));

        $object = $this->replay()->invoke('any-model', 'q')->asObject();

        $this->assertIsObject($object);
        $this->assertSame(42, $object->answer);
    }

    public function testReplaysVectorResult()
    {
        $this->record(MockFactory::createProvider(static fn (): VectorResult => new VectorResult([new Vector([0.1, 0.2, 0.3])])));

        $vectors = $this->replay()->invoke('any-model', 'q')->asVectors();

        $this->assertSame([0.1, 0.2, 0.3], $vectors[0]->getData());
    }

    public function testReplaysToolCallResult()
    {
        $this->record(MockFactory::createProvider(static fn (): ToolCallResult => new ToolCallResult([
            new ToolCall('id-1', 'get_weather', ['location' => 'Paris']),
        ])));

        $toolCalls = $this->replay()->invoke('any-model', 'q')->asToolCalls();

        $this->assertSame('get_weather', $toolCalls[0]->getName());
        $this->assertSame(['location' => 'Paris'], $toolCalls[0]->getArguments());
    }

    public function testReplaysTextStreamResult()
    {
        $this->record(MockFactory::createProvider(static fn (): StreamResult => new StreamResult((static function (): \Generator {
            yield new TextDelta('Hel');
            yield new TextDelta('lo');
        })())));

        $text = '';
        foreach ($this->replay()->invoke('any-model', 'q')->asTextStream() as $delta) {
            $text .= (string) $delta;
        }

        $this->assertSame('Hello', $text);
    }

    public function testRecordRunsRealBridgeConverterThenReplayServesItOffline()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'content' => [['type' => 'text', 'text' => 'Recorded by Anthropic']],
        ]));

        $recorder = new RecordingProvider(
            AnthropicFactory::createProvider('test-key', $httpClient),
            new Cassette($this->path),
            true,
        );

        $messages = new MessageBag(Message::ofUser('Hello'));

        $this->assertSame('Recorded by Anthropic', $recorder->invoke('claude-3-7-sonnet-20250219', $messages)->asText());

        $replay = new RecordingProvider($this->throwingProvider(), new Cassette($this->path), false);

        $this->assertSame('Recorded by Anthropic', $replay->invoke('claude-3-7-sonnet-20250219', new MessageBag(Message::ofUser('Hello')))->asText());
    }

    public function testReplayedResultExposesRecordedTokenUsage()
    {
        $this->record(MockFactory::createProvider(static function (): TextResult {
            $result = new TextResult('hello');
            $result->getMetadata()->add('token_usage', new TokenUsage(12, 34, null, null, null, null, null, null, null, null, 46));

            return $result;
        }));

        $result = $this->replay()->invoke('any-model', 'q');

        $this->assertSame('hello', $result->asText());

        $usage = $result->getMetadata()->get('token_usage');

        $this->assertInstanceOf(TokenUsage::class, $usage);
        $this->assertSame(12, $usage->getPromptTokens());
        $this->assertSame(34, $usage->getCompletionTokens());
        $this->assertSame(46, $usage->getTotalTokens());
    }

    public function testReplayedStreamExposesRecordedTokenUsage()
    {
        // No listener is wired here on purpose: DeferredResult attaches the token usage stream
        // listener itself, which is what promotes the delta to result metadata at record time.
        $this->record(MockFactory::createProvider(static fn (): StreamResult => new StreamResult((static function (): \Generator {
            yield new TextDelta('Hel');
            yield new TokenUsage(4, 2, null, null, null, null, null, null, null, null, 6);
            yield new TextDelta('lo');
        })())));

        $result = $this->replay()->invoke('any-model', 'q');

        $text = '';
        foreach ($result->asTextStream() as $delta) {
            $text .= (string) $delta;
        }

        $usage = $result->getMetadata()->get('token_usage');

        $this->assertSame('Hello', $text);
        $this->assertInstanceOf(TokenUsage::class, $usage);
        $this->assertSame(6, $usage->getTotalTokens());
    }

    public function testReplayedResultPreservesFloatMetadataThroughTheCassetteFile()
    {
        $this->record(MockFactory::createProvider(static function (): TextResult {
            $result = new TextResult('hello');
            $result->getMetadata()->add('usage', ['seconds' => 2.0, 'ratio' => 1.5, 'score' => 0.0]);

            return $result;
        }));

        $result = $this->replay()->invoke('any-model', 'q');

        $this->assertSame('hello', $result->asText());
        $this->assertSame(['seconds' => 2.0, 'ratio' => 1.5, 'score' => 0.0], $result->getMetadata()->get('usage'));
    }

    public function testReplayThrowsOnSignatureMiss()
    {
        $recorder = new RecordingProvider(MockFactory::createProvider('hello'), new Cassette($this->path), true);
        $recorder->invoke('any-model', 'q');

        $replay = new RecordingProvider($this->throwingProvider(), new Cassette($this->path), false);

        $this->expectException(RuntimeException::class);
        $replay->invoke('any-model', 'different-input');
    }

    public function testDefaultSignatureReflectsMessageBagContent()
    {
        $inner = $this->stubProvider(static fn (string|Model $model, array|string|object $input): TextResult => new TextResult(
            $input instanceof MessageBag ? 'answer:'.($input->getUserMessage()?->asText() ?? '') : 'other',
        ));

        $recorder = new RecordingProvider($inner, new Cassette($this->path), true);
        $recorder->invoke('any-model', new MessageBag(Message::ofUser('first')));
        $recorder->invoke('any-model', new MessageBag(Message::ofUser('second')));

        $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertNotSame($data['interactions'][0]['signature'], $data['interactions'][1]['signature']);

        $replay = new RecordingProvider($this->throwingProvider(), new Cassette($this->path), false);
        $this->assertSame('answer:second', $replay->invoke('any-model', new MessageBag(Message::ofUser('second')))->asText());
        $this->assertSame('answer:first', $replay->invoke('any-model', new MessageBag(Message::ofUser('first')))->asText());
    }

    public function testReplayThrowsWhenMessageBagPromptChanges()
    {
        $recorder = new RecordingProvider(MockFactory::createProvider('hello'), new Cassette($this->path), true);
        $recorder->invoke('any-model', new MessageBag(Message::ofUser('original prompt')));

        $replay = new RecordingProvider($this->throwingProvider(), new Cassette($this->path), false);

        $this->expectException(RuntimeException::class);
        $replay->invoke('any-model', new MessageBag(Message::ofUser('changed prompt')));
    }

    public function testDefaultSignatureIgnoresVolatileMessageBagIdsAndMetadata()
    {
        $recordedBag = new MessageBag(
            Message::forSystem('You are helpful.'),
            Message::ofUser('Hello'),
        );
        $recordedBag->getMetadata()->add('trace_id', 'run-1');
        $recordedBag->getMessages()[1]->getMetadata()->add('timestamp', 1000);

        $recorder = new RecordingProvider(MockFactory::createProvider('hello'), new Cassette($this->path), true);
        $recorder->invoke('any-model', $recordedBag);

        $replayedBag = new MessageBag(
            Message::forSystem('You are helpful.'),
            Message::ofUser('Hello'),
        );
        $replayedBag->getMetadata()->add('trace_id', 'run-2');
        $replayedBag->getMessages()[1]->getMetadata()->add('timestamp', 2000);

        $replay = new RecordingProvider($this->throwingProvider(), new Cassette($this->path), false);
        $this->assertSame('hello', $replay->invoke('any-model', $replayedBag)->asText());
    }

    public function testDefaultSignatureIgnoresTheToolRound()
    {
        $toolCall = new ToolCall('id1', 'clock');
        $recorder = new RecordingProvider(MockFactory::createProvider('hello'), new Cassette($this->path), true);
        $recorder->invoke('any-model', new MessageBag(Message::ofUser('Time?'), (new AssistantMessage($toolCall))->withToolRound(1)));

        $replay = new RecordingProvider($this->throwingProvider(), new Cassette($this->path), false);
        $this->assertSame('hello', $replay->invoke('any-model', new MessageBag(Message::ofUser('Time?'), new AssistantMessage($toolCall)))->asText());
    }

    public function testDefaultSignatureDistinguishesContentAndNestedMessageBags()
    {
        $inner = $this->stubProvider(static fn (): TextResult => new TextResult('ok'));
        $recorder = new RecordingProvider($inner, new Cassette($this->path), true);
        $recorder->invoke('any-model', new DocumentUrl('https://example.com/a.pdf'));
        $recorder->invoke('any-model', new DocumentUrl('https://example.com/b.pdf'));
        $recorder->invoke('any-model', new Image('bytes-a', 'image/png'));
        $recorder->invoke('any-model', new Image('bytes-b', 'image/png'));
        $recorder->invoke('any-model', ['first' => new MessageBag(Message::ofUser('a'))]);
        $recorder->invoke('any-model', ['first' => new MessageBag(Message::ofUser('b'))]);

        $data = json_decode((string) file_get_contents($this->path), true, flags: \JSON_THROW_ON_ERROR);
        $signatures = array_column($data['interactions'], 'signature');

        $this->assertCount(6, array_unique($signatures));

        $replay = new RecordingProvider($this->throwingProvider(), new Cassette($this->path), false);
        $this->assertSame('ok', $replay->invoke('any-model', new DocumentUrl('https://example.com/b.pdf'))->asText());
        $this->assertSame('ok', $replay->invoke('any-model', new Image('bytes-a', 'image/png'))->asText());
        $this->assertSame('ok', $replay->invoke('any-model', ['first' => new MessageBag(Message::ofUser('b'))])->asText());
    }

    public function testDefaultSignatureDistinguishesToolsInOptions()
    {
        $toolA = new Tool(new ExecutionReference(\stdClass::class, 'a'), 'weather', 'Get weather');
        $toolB = new Tool(new ExecutionReference(\stdClass::class, 'b'), 'time', 'Get time');

        $recorder = new RecordingProvider(MockFactory::createProvider('ok'), new Cassette($this->path), true);
        $recorder->invoke('any-model', new MessageBag(Message::ofUser('hi')), ['tools' => [$toolA]]);

        $replay = new RecordingProvider($this->throwingProvider(), new Cassette($this->path), false);
        $this->assertSame('ok', $replay->invoke('any-model', new MessageBag(Message::ofUser('hi')), ['tools' => [
            new Tool(new ExecutionReference(\stdClass::class, 'a'), 'weather', 'Get weather'),
        ]])->asText());

        $this->expectException(RuntimeException::class);
        $replay->invoke('any-model', new MessageBag(Message::ofUser('hi')), ['tools' => [$toolB]]);
    }

    public function testCustomSignatureMatchesDespiteVaryingInput()
    {
        $signature = static fn (string|Model $model, array|string|object $input, array $options): string => 'fixed';

        $recorder = new RecordingProvider(MockFactory::createProvider('hello'), new Cassette($this->path), true, $signature);
        $recorder->invoke('any-model', 'question asked at 2026-01-01');

        $replay = new RecordingProvider($this->throwingProvider(), new Cassette($this->path), false, $signature);

        $this->assertSame('hello', $replay->invoke('any-model', 'question asked at 2026-08-16')->asText());
    }

    public function testDelegatesMetadataMethods()
    {
        $inner = MockFactory::createProvider('hello', new FallbackModelCatalog(), null, null, 'inner');
        $provider = new RecordingProvider($inner, new Cassette($this->path), false);

        $this->assertSame('inner', $provider->getName());
        $this->assertTrue($provider->supports('any-model'));
        $this->assertSame($inner->getModelCatalog(), $provider->getModelCatalog());
    }

    private function record(ProviderInterface $inner): void
    {
        $provider = new RecordingProvider($inner, new Cassette($this->path), true);
        $provider->invoke('any-model', 'q');
    }

    private function replay(): RecordingProvider
    {
        return new RecordingProvider($this->throwingProvider(), new Cassette($this->path), false);
    }

    /**
     * @param \Closure(string|Model, array<mixed>|string|object, array<string, mixed>): ResultInterface $handler
     */
    private function stubProvider(\Closure $handler): ProviderInterface
    {
        return new class($handler) implements ProviderInterface {
            /**
             * @param \Closure(string|Model, array<mixed>|string|object, array<string, mixed>): ResultInterface $handler
             */
            public function __construct(
                private readonly \Closure $handler,
            ) {
            }

            public function getName(): string
            {
                return 'stub';
            }

            public function supports(string|Model $model): bool
            {
                return true;
            }

            public function getModelCatalog(): ModelCatalogInterface
            {
                throw new RuntimeException('Not used.');
            }

            public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
            {
                $result = ($this->handler)($model, $input, $options);

                return new DeferredResult(new PlainConverter($result), new InMemoryRawResult(), $options);
            }
        };
    }

    private function throwingProvider(): ProviderInterface
    {
        return new class implements ProviderInterface {
            public function getName(): string
            {
                return 'throwing';
            }

            public function supports(string|Model $model): bool
            {
                return true;
            }

            public function getModelCatalog(): ModelCatalogInterface
            {
                throw new RuntimeException('Inner provider must not be touched on replay.');
            }

            public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
            {
                throw new RuntimeException('Inner provider must not be invoked on replay.');
            }
        };
    }
}
