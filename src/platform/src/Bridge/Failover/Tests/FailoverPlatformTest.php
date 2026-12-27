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
use Symfony\AI\Platform\Bridge\Failover\FailoverPlatform;
use Symfony\AI\Platform\Exception\ContentFilterException;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Exception\ValidationException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\CompositeModelCatalog;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlainConverter;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class FailoverPlatformTest extends TestCase
{
    public function testPlatformCannotBeCreatedWithoutPlatforms()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"Symfony\AI\Platform\Bridge\Failover\FailoverPlatform" must have at least one platform configured.');
        $this->expectExceptionCode(0);
        new FailoverPlatform([], $this->createRateLimiterFactory());
    }

    public function testPlatformCannotPerformInvokeWithoutRemainingPlatform()
    {
        $mainPlatform = $this->createMock(PlatformInterface::class);
        $mainPlatform->expects($this->once())->method('invoke')
            ->willThrowException(new RuntimeException('The invoke method cannot be called from the main platform.'));

        $failedPlatform = $this->createMock(PlatformInterface::class);
        $failedPlatform->expects($this->once())->method('invoke')
            ->willThrowException(new RuntimeException('The invoke method cannot be called from a failed platform.'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('error');

        $failoverPlatform = new FailoverPlatform([
            $failedPlatform,
            $mainPlatform,
        ], self::createRateLimiterFactory(), new MonotonicClock(), $logger);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('All platforms failed.');
        $this->expectExceptionCode(0);
        $failoverPlatform->invoke('foo', 'foo');
    }

    public function testPlatformCannotRetrieveModelCatalogWithoutRemainingPlatform()
    {
        $mainPlatform = $this->createMock(PlatformInterface::class);
        $mainPlatform->expects($this->once())->method('getModelCatalog')
            ->willThrowException(new RuntimeException('The ModelCatalog cannot be retrieved from the main platform.'));

        $failedPlatform = $this->createMock(PlatformInterface::class);
        $failedPlatform->expects($this->once())->method('getModelCatalog')
            ->willThrowException(new RuntimeException('The ModelCatalog cannot be retrieved from a failed platform.'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('error');

        $failoverPlatform = new FailoverPlatform([
            $failedPlatform,
            $mainPlatform,
        ], self::createRateLimiterFactory(), new MonotonicClock(), $logger);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('All platforms failed.');
        $this->expectExceptionCode(0);
        $failoverPlatform->getModelCatalog();
    }

    public function testPlatformCanPerformInvokeWithRemainingPlatform()
    {
        $failedPlatform = $this->createMock(PlatformInterface::class);
        $failedPlatform->expects($this->once())->method('invoke')
            ->willThrowException(new RuntimeException('The invoke method cannot be called from a failed platform.'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $failoverPlatform = new FailoverPlatform([
            $failedPlatform,
            MockPlatformFactory::createPlatform(static fn (): string => 'foo'),
        ], self::createRateLimiterFactory(), new MonotonicClock(), $logger);

        $result = $failoverPlatform->invoke('foo', 'foo');

        $this->assertSame('foo', $result->asText());
    }

    public function testPlatformCanRetrieveModelCatalogWithRemainingPlatform()
    {
        $failedPlatform = $this->createMock(PlatformInterface::class);
        $failedPlatform->expects($this->once())->method('getModelCatalog')
            ->willThrowException(new RuntimeException('The ModelCatalog cannot be retrieved from a failed platform.'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $failoverPlatform = new FailoverPlatform([
            $failedPlatform,
            MockPlatformFactory::createPlatform(static fn (): string => 'foo'),
        ], self::createRateLimiterFactory(), new MonotonicClock(), $logger);

        $this->assertInstanceOf(CompositeModelCatalog::class, $failoverPlatform->getModelCatalog());
    }

    public function testPlatformCanPerformInvokeWhileRemovingPlatformAfterRetryPeriod()
    {
        $clock = new MonotonicClock();

        $failedPlatform = $this->createMock(PlatformInterface::class);
        $failedPlatform->expects($this->any())->method('invoke')
            ->willReturnCallback(static function (): DeferredResult {
                static $call = 0;

                if (1 === ++$call) {
                    throw new RuntimeException('An error occurred from a failed platform while calling invoke.');
                }

                return new DeferredResult(
                    new PlainConverter(new TextResult('foo')),
                    new InMemoryRawResult(['foo' => 'bar']),
                );
            });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $failoverPlatform = new FailoverPlatform([
            $failedPlatform,
            MockPlatformFactory::createPlatform(static fn (): string => 'bar'),
        ], self::createRateLimiterFactory(), new MonotonicClock(), $logger);

        $firstResult = $failoverPlatform->invoke('foo', 'foo');

        $this->assertSame('bar', $firstResult->asText());

        $clock->sleep(4);

        $finalResult = $failedPlatform->invoke('foo', 'bar');

        $this->assertSame('foo', $finalResult->asText());
    }

    public function testPlatformCanRetrieveModelCatalogWhileRemovingPlatformAfterRetryPeriod()
    {
        $clock = new MonotonicClock();

        $failedPlatform = $this->createMock(PlatformInterface::class);
        $failedPlatform->expects($this->any())->method('getModelCatalog')
            ->willReturnCallback(static function (): ModelCatalogInterface {
                static $call = 0;

                if (1 === ++$call) {
                    throw new RuntimeException('An error occurred from a failed platform while retrieving the ModelCatalog.');
                }

                return new FallbackModelCatalog();
            });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $failoverPlatform = new FailoverPlatform([
            $failedPlatform,
            MockPlatformFactory::createPlatform(static fn (): string => 'bar'),
        ], self::createRateLimiterFactory(), new MonotonicClock(), $logger);

        $modelCatalog = $failoverPlatform->getModelCatalog();
        $this->assertInstanceOf(CompositeModelCatalog::class, $modelCatalog);

        $clock->sleep(4);

        $this->assertInstanceOf(FallbackModelCatalog::class, $failoverPlatform->getModelCatalog());
    }

    public function testPlatformCannotPerformInvokeWhileAllPlatformFailedDuringRetryPeriod()
    {
        $clock = new MonotonicClock();

        $firstPlatform = $this->createMock(PlatformInterface::class);
        $firstPlatform->expects($this->any())->method('invoke')
            ->willReturnCallback(static function (): DeferredResult {
                static $call = 0;

                if (1 === ++$call) {
                    return new DeferredResult(
                        new PlainConverter(new TextResult('foo')),
                        new InMemoryRawResult(['foo' => 'bar']),
                    );
                }

                throw new RuntimeException('An error occurred from the main platform while calling invoke.');
            });

        $failedPlatform = $this->createMock(PlatformInterface::class);
        $failedPlatform->expects($this->any())->method('invoke')
            ->willReturnCallback(static function (): DeferredResult {
                static $call = 0;

                if (1 === ++$call) {
                    throw new RuntimeException('An error occurred from a failing platform while calling invoke.');
                }

                throw new RuntimeException('An error occurred from a failing platform while calling invoke.');
            });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(3))->method('error');

        $failoverPlatform = new FailoverPlatform([
            $failedPlatform,
            $firstPlatform,
        ], self::createRateLimiterFactory(), new MonotonicClock(), $logger);

        $firstResult = $failoverPlatform->invoke('foo', 'foo');

        $this->assertSame('foo', $firstResult->asText());

        $clock->sleep(2);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('All platforms failed.');
        $this->expectExceptionCode(0);
        $failoverPlatform->invoke('foo', 'foo');
    }

    public function testPlatformCannotRetrieveModelCatalogWhileAllPlatformFailedDuringRetryPeriod()
    {
        $clock = new MonotonicClock();

        $firstPlatform = $this->createMock(PlatformInterface::class);
        $firstPlatform->expects($this->any())->method('getModelCatalog')
            ->willReturnCallback(static function (): ModelCatalogInterface {
                static $call = 0;

                if (1 === ++$call) {
                    return new FallbackModelCatalog();
                }

                throw new RuntimeException('An error occurred');
            });

        $failedPlatform = $this->createMock(PlatformInterface::class);
        $failedPlatform->expects($this->any())->method('getModelCatalog')
            ->willReturnCallback(static function (): ModelCatalogInterface {
                static $call = 0;

                if (1 === ++$call) {
                    throw new RuntimeException('An error occurred from a failing platform');
                }

                throw new RuntimeException('An error occurred from a failing platform');
            });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(3))->method('error');

        $failoverPlatform = new FailoverPlatform([
            $failedPlatform,
            $firstPlatform,
        ], self::createRateLimiterFactory(), new MonotonicClock(), $logger);

        $this->assertInstanceOf(FallbackModelCatalog::class, $failoverPlatform->getModelCatalog());

        $clock->sleep(2);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('All platforms failed.');
        $this->expectExceptionCode(0);
        $failoverPlatform->getModelCatalog();
    }

    public function testPlatformCanPerformInvokeWhileAllPlatformFailedDuringRetryPeriodThenRecovered()
    {
        $clock = new MonotonicClock();

        $firstPlatform = $this->createMock(PlatformInterface::class);
        $firstPlatform->expects($this->any())->method('invoke')
            ->willReturnCallback(static function (): DeferredResult {
                static $call = 0;

                if (4 === ++$call) {
                    throw new RuntimeException('An error occurred from the first platform while calling invoke.');
                }

                return new DeferredResult(
                    new PlainConverter(new TextResult('foo')),
                    new InMemoryRawResult(['foo' => 'bar']),
                );
            });

        $failedPlatform = $this->createMock(PlatformInterface::class);
        $failedPlatform->expects($this->exactly(2))->method('invoke')
            ->willReturnCallback(static function (): DeferredResult {
                static $call = 0;

                if (1 === ++$call) {
                    throw new RuntimeException('An error occurred from a failing platform');
                }

                if (3 === ++$call) {
                    throw new RuntimeException('An error occurred from a failing platform');
                }

                throw new RuntimeException('An error occurred from a failing platform');
            });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('error');

        $failoverPlatform = new FailoverPlatform([
            $failedPlatform,
            $firstPlatform,
        ], self::createRateLimiterFactory(), new MonotonicClock(), $logger);

        $failoverPlatform->invoke('foo', 'foo');

        $clock->sleep(1);

        $failoverPlatform->invoke('foo', 'foo');

        $clock->sleep(1);

        $finalResult = $failoverPlatform->invoke('foo', 'foo');

        $this->assertSame('foo', $finalResult->asText());
    }

    public function testPlatformCanRetrieveModelCatalogWhileAllPlatformFailedDuringRetryPeriodThenRecovered()
    {
        $clock = new MonotonicClock();

        $firstPlatform = $this->createMock(PlatformInterface::class);
        $firstPlatform->expects($this->any())->method('getModelCatalog')
            ->willReturnCallback(static function (): ModelCatalogInterface {
                static $call = 0;

                if (4 === ++$call) {
                    throw new RuntimeException('An error occurred from the first platform while retrieving the model catalog.');
                }

                return new FallbackModelCatalog();
            });

        $failedPlatform = $this->createMock(PlatformInterface::class);
        $failedPlatform->expects($this->exactly(2))->method('getModelCatalog')
            ->willReturnCallback(static function (): ModelCatalogInterface {
                static $call = 0;

                if (1 === ++$call) {
                    throw new RuntimeException('An error occurred from a failing platform');
                }

                if (3 === ++$call) {
                    throw new RuntimeException('An error occurred from a failing platform');
                }

                throw new RuntimeException('An error occurred from a failing platform');
            });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('error');

        $failoverPlatform = new FailoverPlatform([
            $failedPlatform,
            $firstPlatform,
        ], self::createRateLimiterFactory(), new MonotonicClock(), $logger);

        $failoverPlatform->getModelCatalog();

        $clock->sleep(1);

        $failoverPlatform->getModelCatalog();

        $clock->sleep(1);

        $failoverPlatform->getModelCatalog();
    }

    public function testPlatformsOfTheSameClassUseTheirOwnRateLimiter()
    {
        $rateLimiterFactory = new RateLimiterFactory([
            'policy' => 'fixed_window',
            'id' => 'failover',
            'interval' => '1 hour',
            'limit' => 1,
        ], new InMemoryStorage());

        $keys = [];
        $spyFactory = $this->createMock(RateLimiterFactoryInterface::class);
        $spyFactory->method('create')
            ->willReturnCallback(static function (?string $key = null) use ($rateLimiterFactory, &$keys): LimiterInterface {
                $keys[] = $key;

                return $rateLimiterFactory->create($key);
            });

        $failoverPlatform = new FailoverPlatform([
            self::createPlatform(fails: true),
            self::createPlatform(fails: false),
        ], $spyFactory);

        $this->assertSame('ok', $failoverPlatform->invoke('foo', 'foo')->asText());
        $this->assertCount(2, array_unique($keys));
    }

    public function testPlatformIsSkippedWhileItsRateLimiterRefusesARetry()
    {
        $failingPlatform = $this->createMock(PlatformInterface::class);
        $failingPlatform->expects($this->once())->method('invoke')
            ->willThrowException(new RuntimeException('The platform is down.'));

        $failoverPlatform = new FailoverPlatform([
            $failingPlatform,
            self::createPlatform(fails: false),
        ], new RateLimiterFactory([
            'policy' => 'fixed_window',
            'id' => 'failover',
            'interval' => '1 hour',
            'limit' => 1,
        ], new InMemoryStorage()));

        $this->assertSame('ok', $failoverPlatform->invoke('foo', 'foo')->asText());
        $this->assertSame('ok', $failoverPlatform->invoke('foo', 'foo')->asText());
    }

    public function testSkippedPlatformIsTriedWhenNoOtherPlatformIsLeft()
    {
        $calls = 0;
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')
            ->willReturnCallback(static function () use (&$calls): DeferredResult {
                if (1 === ++$calls) {
                    throw new RuntimeException('The platform is down.');
                }

                return new DeferredResult(new PlainConverter(new TextResult('ok')), new InMemoryRawResult());
            });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $failoverPlatform = new FailoverPlatform([$platform], new RateLimiterFactory([
            'policy' => 'fixed_window',
            'id' => 'failover',
            'interval' => '1 hour',
            'limit' => 1,
        ], new InMemoryStorage()), new MonotonicClock(), $logger);

        try {
            $failoverPlatform->invoke('foo', 'foo');
            $this->fail('The first call must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('All platforms failed.', $exception->getMessage());
        }

        $this->assertSame('ok', $failoverPlatform->invoke('foo', 'foo')->asText());
    }

    public function testSkippedPlatformsAreTriedInOrderWhenAllPlatformsFailed()
    {
        $firstPlatform = $this->createMock(PlatformInterface::class);
        $firstPlatform->expects($this->exactly(2))->method('invoke')
            ->willThrowException(new RuntimeException('The first platform is down.'));

        $calls = 0;
        $secondPlatform = $this->createMock(PlatformInterface::class);
        $secondPlatform->expects($this->exactly(3))->method('invoke')
            ->willReturnCallback(static function () use (&$calls): DeferredResult {
                if (1 === ++$calls) {
                    throw new RuntimeException('The second platform is down.');
                }

                return new DeferredResult(new PlainConverter(new TextResult('ok')), new InMemoryRawResult());
            });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(3))->method('error');

        $failoverPlatform = new FailoverPlatform([
            $firstPlatform,
            $secondPlatform,
        ], new RateLimiterFactory([
            'policy' => 'fixed_window',
            'id' => 'failover',
            'interval' => '1 hour',
            'limit' => 1,
        ], new InMemoryStorage()), new MonotonicClock(), $logger);

        try {
            $failoverPlatform->invoke('foo', 'foo');
            $this->fail('The first call must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('All platforms failed.', $exception->getMessage());
        }

        $this->assertSame('ok', $failoverPlatform->invoke('foo', 'foo')->asText());
        $this->assertSame('ok', $failoverPlatform->invoke('foo', 'foo')->asText());
    }

    public function testNextPlatformAnswersWhenReadingTheResultFails()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')
            ->with($this->anything(), $this->callback(static fn (array $context): bool => $context['exception'] instanceof RateLimitExceededException));

        $failoverPlatform = new FailoverPlatform([
            $this->createPlatformFailingOnRead(new RateLimitExceededException(30)),
            MockPlatformFactory::createPlatform(static fn (): string => 'second answer'),
        ], self::createRateLimiterFactory(), new MonotonicClock(), $logger);

        $result = $failoverPlatform->invoke('foo', 'foo');

        $this->assertSame('second answer', $result->asText());
        $this->assertSame('second answer', $result->asText(), 'The platforms are asked once, not on every read.');
    }

    public function testNoPlatformIsAskedBeforeTheResultIsRead()
    {
        $secondPlatform = $this->createMock(PlatformInterface::class);
        $secondPlatform->expects($this->never())->method('invoke');

        $converter = $this->createMock(ResultConverterInterface::class);
        $converter->expects($this->never())->method('convert');

        $firstPlatform = $this->createStub(PlatformInterface::class);
        $firstPlatform->method('invoke')->willReturn(new DeferredResult($converter, new InMemoryRawResult(['id' => 'first'])));

        $failoverPlatform = new FailoverPlatform([$firstPlatform, $secondPlatform], self::createRateLimiterFactory());

        $this->assertSame(['id' => 'first'], $failoverPlatform->invoke('foo', 'foo')->getRawResult()->getData());
    }

    public function testFailuresOnInvokeAndOnReadReachTheLastPlatform()
    {
        $failingOnInvoke = $this->createMock(PlatformInterface::class);
        $failingOnInvoke->expects($this->once())->method('invoke')->willThrowException(new RuntimeException('Connection refused.'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(3))->method('error');

        $failoverPlatform = new FailoverPlatform([
            $this->createPlatformFailingOnRead(new ServerException(503)),
            $failingOnInvoke,
            $this->createPlatformFailingOnRead(new RateLimitExceededException()),
            MockPlatformFactory::createPlatform(static fn (): string => 'last answer'),
        ], self::createRateLimiterFactory(), new MonotonicClock(), $logger);

        $this->assertSame('last answer', $failoverPlatform->invoke('foo', 'foo')->asText());
    }

    public function testLastFailureIsThePreviousExceptionWhenReadingFromAllPlatformsFails()
    {
        $failure = new RateLimitExceededException(30);

        $failoverPlatform = new FailoverPlatform([
            $this->createPlatformFailingOnRead(new ServerException(503)),
            $this->createPlatformFailingOnRead($failure),
        ], self::createRateLimiterFactory());

        $result = $failoverPlatform->invoke('foo', 'foo');

        try {
            $result->getResult();
            $this->fail('Reading the result should fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('All platforms failed.', $exception->getMessage());
            $this->assertSame($failure, $exception->getPrevious());
        }
    }

    public function testStreamOfTheNextPlatformIsReadWhenTheFirstStreamCannotBeOpened()
    {
        $secondPlatform = $this->createStub(PlatformInterface::class);
        $secondPlatform->method('invoke')->willReturnCallback(static fn (): DeferredResult => new DeferredResult(
            new PlainConverter(new StreamResult((static function (): \Generator {
                yield new TextDelta('second ');
                yield new TextDelta('answer');
            })())),
            new InMemoryRawResult(),
        ));

        $failoverPlatform = new FailoverPlatform([
            $this->createPlatformFailingOnRead(new RateLimitExceededException(30)),
            $secondPlatform,
        ], self::createRateLimiterFactory());

        $text = '';
        foreach ($failoverPlatform->invoke('foo', 'foo', ['stream' => true])->asTextStream() as $delta) {
            $text .= $delta;
        }

        $this->assertSame('second answer', $text);
    }

    #[DataProvider('provideFailuresOfAnAnswer')]
    public function testPlatformThatAnsweredIsNotReplaced(\Exception $failure)
    {
        $secondPlatform = $this->createMock(PlatformInterface::class);
        $secondPlatform->expects($this->never())->method('invoke');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $failoverPlatform = new FailoverPlatform([
            $this->createPlatformFailingOnRead($failure),
            $secondPlatform,
        ], self::createRateLimiterFactory(), new MonotonicClock(), $logger);

        $this->expectExceptionObject($failure);
        $failoverPlatform->invoke('foo', 'foo')->getResult();
    }

    /**
     * @return iterable<string, array{\Exception}>
     */
    public static function provideFailuresOfAnAnswer(): iterable
    {
        yield 'cut at the output limit' => [new MaxOutputTokensException('Too long.')];
        yield 'filtered content' => [new ContentFilterException('Filtered.')];
        yield 'invalid structured output' => [new ValidationException(new ConstraintViolationList())];
    }

    public function testNextPlatformIsNotAskedWhenTheRequestIsCanceled()
    {
        $secondPlatform = $this->createMock(PlatformInterface::class);
        $secondPlatform->expects($this->never())->method('invoke');

        $response = (new MockHttpClient(new MockResponse('{}')))->request('GET', 'https://localhost');

        $converter = $this->createStub(ResultConverterInterface::class);
        $converter->method('convert')->willReturnCallback(static fn (RawResultInterface $result): ResultInterface => new TextResult($result->getObject()->getContent()));

        $firstPlatform = $this->createStub(PlatformInterface::class);
        $firstPlatform->method('invoke')->willReturn(new DeferredResult($converter, new RawHttpResult($response)));

        $failoverPlatform = new FailoverPlatform([$firstPlatform, $secondPlatform], self::createRateLimiterFactory());

        $result = $failoverPlatform->invoke('foo', 'foo');
        $result->getRawResult()->getObject()->cancel();

        $this->expectException(TransportExceptionInterface::class);
        $result->getResult();
    }

    public function testTokenUsageOfAStreamIsCountedOnce()
    {
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new StreamResult((static function (): \Generator {
                yield new TextDelta('answer');
                yield new TokenUsage(promptTokens: 5, completionTokens: 2, totalTokens: 7);
            })())),
            new InMemoryRawResult(),
        ));

        $result = (new FailoverPlatform([$platform], self::createRateLimiterFactory()))->invoke('foo', 'foo', ['stream' => true]);

        $this->assertSame('answer', implode('', iterator_to_array($result->asTextStream(), false)));
        $this->assertSame(7, $result->getMetadata()->get('token_usage')->getTotalTokens());
    }

    public function testTokenUsageSetBeforeTheResultIsReadIsCountedOnce()
    {
        // the way CachePlatform returns a cached result
        $deferredResult = new DeferredResult(new PlainConverter(new TextResult('answer')), new InMemoryRawResult());
        $deferredResult->getMetadata()->set(['cached' => true, 'token_usage' => new TokenUsage(totalTokens: 7)]);

        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturn($deferredResult);

        $result = (new FailoverPlatform([$platform], self::createRateLimiterFactory()))->invoke('foo', 'foo');

        $this->assertSame('answer', $result->asText());
        $this->assertTrue($result->getMetadata()->get('cached'));
        $this->assertSame(7, $result->getMetadata()->get('token_usage')->getTotalTokens());
    }

    public function testRawResultIsTheOneOfThePlatformThatAnswered()
    {
        $secondPlatform = $this->createStub(PlatformInterface::class);
        $secondPlatform->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('second answer')),
            new InMemoryRawResult(['id' => 'second'], [], $object = new \stdClass()),
        ));

        $failoverPlatform = new FailoverPlatform([
            $this->createPlatformFailingOnRead(new RateLimitExceededException()),
            $secondPlatform,
        ], self::createRateLimiterFactory());

        $result = $failoverPlatform->invoke('foo', 'foo');
        $rawResult = $result->getRawResult();
        $result->getResult();

        $this->assertSame(['id' => 'second'], $rawResult->getData());
        $this->assertSame($object, $rawResult->getObject());
        $this->assertSame($rawResult, $result->getRawResult());
    }

    public function testReadingAgainWithTheSameConverterThrowsTheSameFailure()
    {
        $failoverPlatform = new FailoverPlatform([
            $this->createPlatformFailingOnRead(new ServerException(503)),
            $this->createPlatformFailingOnRead(new RateLimitExceededException()),
        ], self::createRateLimiterFactory());

        $result = $failoverPlatform->invoke('foo', 'foo');
        $sameConverter = new DeferredResult($result->getResultConverter(), $result->getRawResult());

        $failures = [];
        foreach ([$result, $sameConverter] as $deferredResult) {
            try {
                $deferredResult->getResult();
            } catch (RuntimeException $exception) {
                $failures[] = $exception;
            }
        }

        $this->assertCount(2, $failures);
        $this->assertSame('All platforms failed.', $failures[0]->getMessage());
        $this->assertSame($failures[0], $failures[1]);
    }

    public function testSkippedPlatformIsAskedAgainWhenReadingFromTheOthersFails()
    {
        $calls = 0;
        $firstPlatform = $this->createMock(PlatformInterface::class);
        $firstPlatform->expects($this->exactly(2))->method('invoke')
            ->willReturnCallback(static function () use (&$calls): DeferredResult {
                if (1 === ++$calls) {
                    throw new RuntimeException('The platform is down.');
                }

                return new DeferredResult(new PlainConverter(new TextResult('first answer')), new InMemoryRawResult());
            });

        $failoverPlatform = new FailoverPlatform([
            $firstPlatform,
            $this->createPlatformFailingOnRead(new RateLimitExceededException(30)),
        ], new RateLimiterFactory([
            'policy' => 'fixed_window',
            'id' => 'failover',
            'interval' => '1 hour',
            'limit' => 1,
        ], new InMemoryStorage()));

        try {
            $failoverPlatform->invoke('foo', 'foo')->getResult();
            $this->fail('The first call must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('All platforms failed.', $exception->getMessage());
        }

        $this->assertSame('first answer', $failoverPlatform->invoke('foo', 'foo')->asText());
    }

    private function createPlatformFailingOnRead(\Throwable $failure): PlatformInterface
    {
        $converter = $this->createStub(ResultConverterInterface::class);
        $converter->method('convert')->willThrowException($failure);

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturn(new DeferredResult($converter, new InMemoryRawResult()));

        return $platform;
    }

    private static function createRateLimiterFactory(): RateLimiterFactoryInterface
    {
        return new RateLimiterFactory([
            'policy' => 'sliding_window',
            'id' => 'failover',
            'interval' => '60 seconds',
            'limit' => 3,
        ], new InMemoryStorage());
    }

    private static function createPlatform(bool $fails): PlatformInterface
    {
        return new class($fails) implements PlatformInterface {
            public function __construct(
                private readonly bool $fails,
            ) {
            }

            public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
            {
                if ($this->fails) {
                    throw new RuntimeException('The platform is down.');
                }

                return new DeferredResult(new PlainConverter(new TextResult('ok')), new InMemoryRawResult());
            }

            public function getModelCatalog(): ModelCatalogInterface
            {
                return new FallbackModelCatalog();
            }
        };
    }
}
