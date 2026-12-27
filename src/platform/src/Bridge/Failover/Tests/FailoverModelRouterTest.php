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
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Bridge\Failover\FailoverModelRouter;
use Symfony\AI\Platform\Exception\BadRequestException;
use Symfony\AI\Platform\Exception\ExceedContextSizeException;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlainConverter;
use Symfony\AI\Platform\ProviderInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class FailoverModelRouterTest extends TestCase
{
    /**
     * @var list<array{string, string|Model}>
     */
    private array $attempts = [];

    public function testAsksOtherProvidersOfTheRequestedModel()
    {
        $this->invoke(new FailoverModelRouter(), 'gpt-6-astra', [$this->createProvider('eu', ['gpt-6-astra']), $this->createProvider('us', ['gpt-6-astra'])]);

        $this->assertSame([['eu', 'gpt-6-astra'], ['us', 'gpt-6-astra']], $this->attempts);
    }

    public function testAsksForTheFallbackModelsInOrder()
    {
        $providers = [
            $this->createProvider('openai', ['gpt-6-astra', 'gpt-6-luna']),
            $this->createProvider('azure', ['gpt-6-astra']),
            $this->createProvider('anthropic', ['claude-fable-5-1', 'claude-sonnet-5-5']),
            $this->createProvider('ollama', ['qwen3']),
        ];
        $router = new FailoverModelRouter([
            'gpt-6-astra' => ['claude-fable-5-1', 'gpt-6-luna', 'qwen3'],
            'claude-sonnet-5-5' => ['gpt-6-luna'],
        ]);

        $this->invoke($router, 'gpt-6-astra', $providers);
        $this->assertSame([
            ['openai', 'gpt-6-astra'],
            ['azure', 'gpt-6-astra'],
            ['anthropic', 'claude-fable-5-1'],
            ['openai', 'gpt-6-luna'],
            ['ollama', 'qwen3'],
        ], $this->attempts);

        $this->attempts = [];
        $this->invoke($router, 'claude-sonnet-5-5', $providers);
        $this->assertSame([['anthropic', 'claude-sonnet-5-5'], ['openai', 'gpt-6-luna']], $this->attempts);
    }

    public function testFindsFallbackModelsForModelNamesWithOptions()
    {
        $this->invoke(new FailoverModelRouter(['gpt-6-astra' => ['claude-fable-5-1']]), 'gpt-6-astra?temperature=0.5', [
            $this->createProvider('openai', ['gpt-6-astra?temperature=0.5']),
            $this->createProvider('anthropic', ['claude-fable-5-1']),
        ]);

        $this->assertSame([['openai', 'gpt-6-astra?temperature=0.5'], ['anthropic', 'claude-fable-5-1']], $this->attempts);
    }

    public function testAcceptsModelInstances()
    {
        $requested = new Model('gpt-6-astra');
        $fallback = new Model('claude-fable-5-1');

        $this->invoke(new FailoverModelRouter(['gpt-6-astra' => [$fallback]]), $requested, [$this->createProvider('any', [$requested, $fallback])]);

        $this->assertSame([['any', $requested], ['any', $fallback]], $this->attempts);
    }

    public function testAsksTheNextProviderWhenACatalogFails()
    {
        $down = $this->createStub(ProviderInterface::class);
        $down->method('supports')->willThrowException(new RuntimeException('Cannot connect.'));

        $this->invoke(new FailoverModelRouter(), 'gpt-6-astra', [$down, $this->createProvider('openai', ['gpt-6-astra'])]);

        $this->assertSame([['openai', 'gpt-6-astra']], $this->attempts);
    }

    public function testThrowsWhenNoProviderSupportsAnyModel()
    {
        $failure = new RuntimeException('Cannot connect.');
        $down = $this->createStub(ProviderInterface::class);
        $down->method('supports')->willThrowException($failure);
        $provider = (new FailoverModelRouter(['gpt-6-astra' => ['claude-fable-5-1']]))
            ->resolve('gpt-6-astra', [$down, $this->createProvider('ollama', ['qwen3'])], 'Hello')
            ->getProvider();

        $this->assertFalse($provider->supports('gpt-6-astra'));

        try {
            $provider->invoke('gpt-6-astra', 'Hello');
            $this->fail('An exception must be thrown.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame('No provider found for model "gpt-6-astra" or its fallback models.', $exception->getMessage());
            $this->assertSame($failure, $exception->getPrevious());
        }
    }

    public function testProviderThatReachedTheLimitIsAskedLast()
    {
        $providers = [$this->createProvider('openai', ['gpt-6-astra']), $this->createProvider('anthropic', ['claude-fable-5-1'], new BadRequestException('bad'))];
        $router = new FailoverModelRouter(['gpt-6-astra' => ['claude-fable-5-1']], $this->createRateLimiterFactory(2));

        $this->invoke($router, 'gpt-6-astra', $providers);
        $this->invoke($router, 'gpt-6-astra', $providers);
        $this->assertSame(['openai', 'anthropic', 'openai', 'anthropic'], array_column($this->attempts, 0));

        $this->attempts = [];
        $this->invoke($router, 'gpt-6-astra', $providers);
        $this->assertSame(['anthropic', 'openai'], array_column($this->attempts, 0));
    }

    public function testFailuresAreSharedThroughTheStorageOfTheRateLimiter()
    {
        $providers = [$this->createProvider('eu', ['gpt-6-astra']), $this->createProvider('us', ['gpt-6-astra'], new BadRequestException('bad'))];
        $factory = $this->createRateLimiterFactory(1);

        $this->invoke(new FailoverModelRouter([], $factory), 'gpt-6-astra', $providers);
        $this->invoke(new FailoverModelRouter([], $factory), 'gpt-6-astra', $providers);

        $this->assertSame(['eu', 'us', 'us', 'eu'], array_column($this->attempts, 0));
    }

    public function testCatalogOfAProviderThatReachedTheLimitIsNotAsked()
    {
        $down = $this->createMock(ProviderInterface::class);
        $down->method('getName')->willReturn('ollama');
        $down->expects($this->once())->method('supports')->willThrowException(new RuntimeException('Cannot connect.'));
        $answering = $this->createStub(ProviderInterface::class);
        $answering->method('getName')->willReturn('openai');
        $answering->method('supports')->willReturn(true);
        $answering->method('invoke')->willReturn(new DeferredResult(new PlainConverter(new TextResult('Hello')), new InMemoryRawResult()));
        $router = new FailoverModelRouter([], $this->createRateLimiterFactory(1));

        $router->resolve('gpt-6-astra', [$down, $answering], 'Hello')->getProvider()->invoke('gpt-6-astra', 'Hello');
        $router->resolve('gpt-6-astra', [$down, $answering], 'Hello')->getProvider()->invoke('gpt-6-astra', 'Hello');
    }

    #[DataProvider('provideFailuresOfTheRequest')]
    public function testFailuresOfTheRequestDoNotCountForTheProvider(\Exception $failure)
    {
        $providers = [$this->createProvider('openai', ['gpt-6-astra'], $failure), $this->createProvider('azure', ['gpt-6-astra'])];
        $router = new FailoverModelRouter([], $this->createRateLimiterFactory(1));

        $this->invoke($router, 'gpt-6-astra', $providers);
        $this->invoke($router, 'gpt-6-astra', $providers);

        $this->assertSame(['openai', 'azure', 'openai', 'azure'], array_column($this->attempts, 0));
    }

    /**
     * @return iterable<string, array{\Exception}>
     */
    public static function provideFailuresOfTheRequest(): iterable
    {
        yield 'bad request' => [new BadRequestException('bad')];
        yield 'context size' => [new ExceedContextSizeException('too long')];
        yield 'unknown model' => [new ModelNotFoundException('unknown')];
        yield 'undecodable answer' => [new RuntimeException('Cannot deserialize the content.')];
    }

    public function testLimitDoesNotDependOnTheOrderOfDifferentProviders()
    {
        $openAi = $this->createProvider('openai', ['gpt-6-astra']);
        $azure = $this->createProvider('azure', ['gpt-6-astra'], new BadRequestException('bad'));
        $router = new FailoverModelRouter([], $this->createRateLimiterFactory(1));

        $this->invoke($router, 'gpt-6-astra', [$openAi]);
        $this->invoke($router, 'gpt-6-astra', [$azure, $openAi, $this->createProvider('mistral', ['gpt-6-astra'])]);

        $this->assertSame(['openai', 'azure', 'mistral', 'openai'], array_column($this->attempts, 0));
    }

    public function testAcceptsAGeneratorOfProviders()
    {
        $providers = (fn (): \Generator => yield from [$this->createProvider('openai', ['gpt-6-astra']), $this->createProvider('anthropic', ['claude-fable-5-1'])])();

        $this->invoke(new FailoverModelRouter(['gpt-6-astra' => ['claude-fable-5-1']]), 'gpt-6-astra', $providers);

        $this->assertSame(['openai', 'anthropic'], array_column($this->attempts, 0));
    }

    public function testRejectsRequestedModelsWithOptions()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The fallback models have to be configured by the name of the requested model without options, "gpt-6-astra?temperature=0.5" given.');

        new FailoverModelRouter(['gpt-6-astra?temperature=0.5' => ['claude-fable-5-1']]);
    }

    public function testFailuresAreLogged()
    {
        $exception = new ServerException(503, 'down');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'The provider "{provider}" failed for the model "{model}": {message}',
            ['provider' => 'openai', 'model' => 'gpt-6-astra', 'message' => $exception->getMessage(), 'exception' => $exception],
        );

        $this->invoke(new FailoverModelRouter([], null, $logger), 'gpt-6-astra', [$this->createProvider('openai', ['gpt-6-astra'], $exception)]);
    }

    /**
     * @param iterable<ProviderInterface> $providers
     */
    private function invoke(FailoverModelRouter $router, string|Model $model, iterable $providers): void
    {
        try {
            $router->resolve($model, $providers, 'Hello')->getProvider()->invoke($model, 'Hello');
            $this->fail('An exception must be thrown.');
        } catch (RuntimeException|BadRequestException|ModelNotFoundException) {
            // All providers fail, so that every attempt is made
        }
    }

    /**
     * @param list<string|Model> $models
     */
    private function createProvider(string $name, array $models, \Exception $failure = new ServerException(503, 'down')): ProviderInterface
    {
        $provider = $this->createStub(ProviderInterface::class);
        $provider->method('getName')->willReturn($name);
        $provider->method('supports')->willReturnCallback(static fn (string|Model $model): bool => \in_array($model, $models, true));
        $provider->method('invoke')->willReturnCallback(function (string|Model $model) use ($name, $failure): never {
            $this->attempts[] = [$name, $model];

            throw $failure;
        });

        return $provider;
    }

    private function createRateLimiterFactory(int $limit): RateLimiterFactory
    {
        return new RateLimiterFactory(['policy' => 'fixed_window', 'id' => 'failover', 'interval' => '1 hour', 'limit' => $limit], new InMemoryStorage());
    }
}
