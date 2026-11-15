<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Failover\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Failover\FailoverModelRouter;
use Symfony\AI\Platform\Bridge\Failover\FailoverProvider;
use Symfony\AI\Platform\Bridge\Failover\FailoverRawResult;
use Symfony\AI\Platform\Bridge\Generic\CompletionsModel;
use Symfony\AI\Platform\Bridge\Generic\Factory;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Event\ResultConvertedEvent;
use Symfony\AI\Platform\Event\ResultErrorEvent;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\ContentFilterException;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Exception\ValidationException;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\ModelCatalog\InMemoryModelCatalog;
use Symfony\AI\Platform\ModelRouter\RoutingDecision;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\ProviderInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class FailoverProviderTest extends TestCase
{
    #[DataProvider('provideFailingResponses')]
    public function testFallbackAnswersWhenReadingTheResultFails(MockResponse $response)
    {
        $platform = $this->createPlatform($openAi = new MockHttpClient($response), $anthropic = new MockHttpClient(self::answer()));

        $result = $platform->invoke('astra', $this->createMessages());

        $this->assertSame(1, $openAi->getRequestsCount());
        $this->assertSame(0, $anthropic->getRequestsCount());
        $this->assertSame('Hello', $result->asText());
        $this->assertSame(1, $anthropic->getRequestsCount());
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function provideFailingResponses(): iterable
    {
        yield 'rate limit' => [self::error(429)];
        yield 'server error' => [self::error(502)];
        yield 'transport error' => [new MockResponse('', ['error' => 'Could not resolve host'])];
    }

    public function testRawResultListsTheAttempts()
    {
        $platform = $this->createPlatform(new MockHttpClient(self::error(503)), new MockHttpClient(self::answer()));

        $result = $platform->invoke('astra', $this->createMessages());
        $result->asText();

        $rawResult = $result->getRawResult();
        $this->assertInstanceOf(FailoverRawResult::class, $rawResult);
        $attempts = $rawResult->getAttempts();

        $this->assertCount(2, $attempts);
        $this->assertSame('openai', $attempts[0]->getProvider());
        $this->assertSame('astra', $attempts[0]->getModel());
        $this->assertInstanceOf(ServerException::class, $attempts[0]->getFailure());
        $this->assertSame('anthropic', $attempts[1]->getProvider());
        $this->assertSame('fable', $attempts[1]->getModel());
        $this->assertNull($attempts[1]->getFailure());
    }

    public function testRawResultListsTheAttemptsWhenAllFail()
    {
        $platform = $this->createPlatform(new MockHttpClient(self::error(503)), new MockHttpClient(self::error(429)));

        $result = $platform->invoke('astra', $this->createMessages());

        try {
            $result->asText();
            $this->fail('The failure of the last provider has to be thrown.');
        } catch (RateLimitExceededException $exception) {
        }

        $rawResult = $result->getRawResult();
        $this->assertInstanceOf(FailoverRawResult::class, $rawResult);
        $attempts = $rawResult->getAttempts();

        $this->assertCount(2, $attempts);
        $this->assertInstanceOf(ServerException::class, $attempts[0]->getFailure());
        $this->assertSame($exception, $attempts[1]->getFailure());
    }

    #[DataProvider('provideAnswers')]
    public function testRawResultListsTheAnswerThatEndsTheFailover(\Exception $answer)
    {
        $provider = new FailoverProvider([
            new RoutingDecision(Factory::createProvider('https://openai.test', 'key', new MockHttpClient(self::error(503)))),
            new RoutingDecision(MockPlatformFactory::createProvider(static fn (): string => throw $answer)),
            new RoutingDecision(MockPlatformFactory::createProvider('Not asked')),
        ]);

        $result = $provider->invoke('astra', $this->createMessages());

        try {
            $result->asText();
            $this->fail('The answer has to be thrown.');
        } catch (\Exception $exception) {
            $this->assertSame($answer, $exception);
        }

        $rawResult = $result->getRawResult();
        $this->assertInstanceOf(FailoverRawResult::class, $rawResult);
        $attempts = $rawResult->getAttempts();

        $this->assertCount(2, $attempts);
        $this->assertInstanceOf(ServerException::class, $attempts[0]->getFailure());
        $this->assertSame($answer, $attempts[1]->getFailure());
    }

    public function testRawResultListsAProviderWithAFailingCatalog()
    {
        $failure = new RuntimeException('The catalog is down.');
        $failing = $this->createMock(ProviderInterface::class);
        $failing->method('getName')->willReturn('openai');
        $failing->method('supports')->willThrowException($failure);
        $failing->expects($this->never())->method('invoke');

        $platform = new Platform([$failing, MockPlatformFactory::createProvider('Hello')], new FailoverModelRouter());

        $result = $platform->invoke('astra', 'Hi');
        $this->assertSame('Hello', $result->asText());

        $rawResult = $result->getRawResult();
        $this->assertInstanceOf(FailoverRawResult::class, $rawResult);
        $attempts = $rawResult->getAttempts();

        $this->assertCount(2, $attempts);
        $this->assertSame('openai', $attempts[0]->getProvider());
        $this->assertSame('astra', $attempts[0]->getModel());
        $this->assertSame($failure, $attempts[0]->getFailure());
        $this->assertSame('mock', $attempts[1]->getProvider());
        $this->assertNull($attempts[1]->getFailure());
    }

    public function testFallbackReceivesItsOwnModel()
    {
        $models = [];
        $anthropic = new MockHttpClient(static function (string $method, string $url, array $options) use (&$models): MockResponse {
            $models[] = json_decode($options['body'], true)['model'];

            return self::answer();
        });

        $this->createPlatform(new MockHttpClient(self::error(429)), $anthropic)->invoke('astra', $this->createMessages())->asText();

        $this->assertSame(['fable'], $models);
    }

    public function testFailoverWorksInBothDirections()
    {
        $platform = $this->createPlatform(new MockHttpClient(self::answer()), $anthropic = new MockHttpClient(self::error(503)));

        $this->assertSame('Hello', $platform->invoke('sonnet', $this->createMessages())->asText());
        $this->assertSame(1, $anthropic->getRequestsCount());
    }

    public function testFallbackAnswersWhenTheInvocationFails()
    {
        $failing = MockPlatformFactory::createProvider(static fn (): string => throw new RuntimeException('down'));
        $platform = new Platform([$failing, MockPlatformFactory::createProvider('Hello')], new FailoverModelRouter());

        $this->assertSame('Hello', $platform->invoke('astra', 'Hi')->asText());
    }

    public function testLastFailureIsThrownOnEveryRead()
    {
        $platform = $this->createPlatform(new MockHttpClient(self::error(429)), new MockHttpClient(self::error(401)));
        $result = $platform->invoke('astra', $this->createMessages());

        try {
            $result->asText();
            $this->fail('An exception must be thrown.');
        } catch (AuthenticationException $exception) {
        }

        $this->expectExceptionObject($exception);

        (new DeferredResult($result->getResultConverter(), $result->getRawResult()))->asText();
    }

    public function testFailureIsKeptWithoutAFallbackForTheModel()
    {
        $platform = $this->createPlatform(new MockHttpClient(self::error(429)), $anthropic = new MockHttpClient(self::answer()));

        try {
            $platform->invoke('luna', $this->createMessages())->asText();
            $this->fail('An exception must be thrown.');
        } catch (RateLimitExceededException) {
            $this->assertSame(0, $anthropic->getRequestsCount());
        }
    }

    #[DataProvider('provideAnswers')]
    public function testModelThatAnsweredIsNotReplaced(\Exception $answer)
    {
        $fallback = $this->createMock(ProviderInterface::class);
        $fallback->method('supports')->willReturn(true);
        $fallback->expects($this->never())->method('invoke');

        $platform = new Platform([MockPlatformFactory::createProvider(static fn (): string => throw $answer), $fallback], new FailoverModelRouter());

        $this->expectExceptionObject($answer);

        $platform->invoke('astra', 'Hi')->asText();
    }

    /**
     * @return iterable<string, array{\Exception}>
     */
    public static function provideAnswers(): iterable
    {
        yield 'content filter' => [new ContentFilterException('filtered')];
        yield 'output limit' => [new MaxOutputTokensException('cut')];
        yield 'validation' => [new ValidationException(new ConstraintViolationList())];
    }

    public function testFallbackIsNotAskedWhenTheRequestIsCanceled()
    {
        $platform = $this->createPlatform(new MockHttpClient(self::answer()), $anthropic = new MockHttpClient(self::answer()));

        $result = $platform->invoke('astra', $this->createMessages());
        $response = $result->getRawResult()->getObject();
        $this->assertInstanceOf(ResponseInterface::class, $response);
        $response->cancel();

        try {
            $result->asText();
            $this->fail('An exception must be thrown.');
        } catch (\Exception) {
            $this->assertSame(0, $anthropic->getRequestsCount());
        }
    }

    public function testRawResultIsTheOneOfTheProviderThatAnswered()
    {
        $platform = $this->createPlatform(new MockHttpClient(self::error(429)), new MockHttpClient(self::answer()));

        $result = $platform->invoke('astra', $this->createMessages());
        $rawResult = $result->getRawResult();
        $failed = $rawResult->getObject();
        $result->asText();

        $this->assertNotSame($failed, $rawResult->getObject());
        $this->assertSame('Hello', $rawResult->getData()['choices'][0]['message']['content']);
    }

    public function testStreamOfTheFallbackIsReadAndItsTokenUsageCountedOnce()
    {
        $stream = 'data: {"choices":[{"index":0,"delta":{"role":"assistant","content":"Hel"}}]}'."\n\n"
            .'data: {"choices":[{"index":0,"delta":{"content":"lo"},"finish_reason":"stop"}]}'."\n\n"
            .'data: {"choices":[],"usage":{"prompt_tokens":5,"completion_tokens":2,"total_tokens":7}}'."\n\n"
            ."data: [DONE]\n\n";
        $platform = $this->createPlatform(
            new MockHttpClient(self::error(429)),
            new MockHttpClient(new MockResponse($stream, ['response_headers' => ['content-type: text/event-stream']])),
        );

        $result = $platform->invoke('astra', $this->createMessages(), ['stream' => true]);

        $this->assertSame('Hello', implode('', iterator_to_array($result->asTextStream(), false)));
        $usage = $result->getMetadata()->get('token_usage');
        $this->assertInstanceOf(TokenUsageInterface::class, $usage);
        $this->assertSame(7, $usage->getTotalTokens());
    }

    public function testEventsNameTheProviderOfEachAttempt()
    {
        $events = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ResultErrorEvent::class, static function (ResultErrorEvent $event) use (&$events): void {
            $events[] = ['error', $event->getProvider()?->getName(), $event->getModel()->getName()];
        });
        $dispatcher->addListener(ResultConvertedEvent::class, static function (ResultConvertedEvent $event) use (&$events): void {
            $events[] = ['converted', $event->getProvider()?->getName(), $event->getModel()->getName()];
        });

        $this->createPlatform(new MockHttpClient(self::error(429)), new MockHttpClient(self::answer()), $dispatcher)
            ->invoke('astra', $this->createMessages())->asText();

        $this->assertSame([['error', 'openai', 'astra'], ['converted', 'anthropic', 'fable']], $events);
    }

    public function testProviderIsSkippedAfterFailingOnRead()
    {
        $router = new FailoverModelRouter([], new RateLimiterFactory(['policy' => 'fixed_window', 'id' => 'failover', 'interval' => '1 hour', 'limit' => 1], new InMemoryStorage()));
        $platform = new Platform([
            Factory::createProvider('https://eu.test', 'key', $eu = new MockHttpClient([self::error(503), self::answer()])),
            Factory::createProvider('https://us.test', 'key', $us = new MockHttpClient([self::answer(), self::answer(), self::error(503)])),
        ], $router);

        $platform->invoke('astra', $this->createMessages())->asText();
        $platform->invoke('astra', $this->createMessages())->asText();
        $this->assertSame([1, 2], [$eu->getRequestsCount(), $us->getRequestsCount()]);

        $this->assertSame('Hello', $platform->invoke('astra', $this->createMessages())->asText());
        $this->assertSame([2, 3], [$eu->getRequestsCount(), $us->getRequestsCount()]);
    }

    #[DataProvider('provideResponsesByAvailability')]
    public function testOnlyAnUnavailableProviderIsSkipped(MockResponse $response, int $expectedRequests)
    {
        $router = new FailoverModelRouter([], new RateLimiterFactory(['policy' => 'fixed_window', 'id' => 'failover', 'interval' => '1 hour', 'limit' => 1], new InMemoryStorage()));
        $platform = new Platform([
            Factory::createProvider('https://eu.test', 'key', $eu = new MockHttpClient([$response, self::answer()])),
            Factory::createProvider('https://us.test', 'key', new MockHttpClient([self::answer(), self::answer()])),
        ], $router);

        $platform->invoke('astra', $this->createMessages())->asText();
        $platform->invoke('astra', $this->createMessages())->asText();

        $this->assertSame($expectedRequests, $eu->getRequestsCount());
    }

    /**
     * @return iterable<string, array{MockResponse, int}>
     */
    public static function provideResponsesByAvailability(): iterable
    {
        foreach ([401, 429, 503] as $statusCode) {
            yield 'unavailable: '.$statusCode => [self::error($statusCode), 1];
        }
        yield 'unavailable: transport error' => [new MockResponse('', ['error' => 'Could not resolve host']), 1];

        foreach ([400, 404, 413, 422] as $statusCode) {
            yield 'request: '.$statusCode => [self::error($statusCode), 2];
        }
    }

    public function testFallbackCanReplaceTheOptions()
    {
        $options = [];
        $failing = MockPlatformFactory::createProvider(static fn (): string => throw new RuntimeException('down'));
        $answering = MockPlatformFactory::createProvider(static function ($model, $payload, array $received) use (&$options): string {
            $options = $received;

            return 'Hello';
        });

        $provider = new FailoverProvider([new RoutingDecision($failing), new RoutingDecision($answering, null, [PlatformOptions::PROVIDER_OPTIONS => ['effort' => 'low']])]);

        $this->assertSame('Hello', (new Platform([$provider]))->invoke('astra', 'Hi', [PlatformOptions::PROVIDER_OPTIONS => ['seed' => 1]])->asText());
        $this->assertSame([PlatformOptions::PROVIDER_OPTIONS => ['effort' => 'low']], $options);
    }

    private function createPlatform(HttpClientInterface $openAi, HttpClientInterface $anthropic, ?EventDispatcher $dispatcher = null): Platform
    {
        $model = ['class' => CompletionsModel::class, 'capabilities' => [Capability::INPUT_MESSAGES, Capability::OUTPUT_TEXT, Capability::OUTPUT_STREAMING]];

        return new Platform([
            Factory::createProvider('https://openai.test', 'key', $openAi, new InMemoryModelCatalog(['astra' => $model, 'luna' => $model]), null, $dispatcher, true, true, '/chat/completions', '/embeddings', 'openai'),
            Factory::createProvider('https://anthropic.test', 'key', $anthropic, new InMemoryModelCatalog(['fable' => $model, 'sonnet' => $model]), null, $dispatcher, true, true, '/chat/completions', '/embeddings', 'anthropic'),
        ], new FailoverModelRouter(['astra' => ['fable'], 'sonnet' => ['luna']]));
    }

    private function createMessages(): MessageBag
    {
        return new MessageBag(Message::ofUser('Hi'));
    }

    private static function answer(): JsonMockResponse
    {
        return new JsonMockResponse(['choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'Hello'], 'finish_reason' => 'stop']]]);
    }

    private static function error(int $statusCode): JsonMockResponse
    {
        return new JsonMockResponse(['error' => ['message' => 'failed']], ['http_code' => $statusCode]);
    }
}
