<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cache\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Cache\CacheKeyGenerator;
use Symfony\AI\Platform\Bridge\Cache\CachePlatform;
use Symfony\AI\Platform\Bridge\Cache\ResultNormalizer;
use Symfony\AI\Platform\Bridge\Cache\Tests\Fixtures\Basket;
use Symfony\AI\Platform\Bridge\Cache\Tests\Fixtures\City;
use Symfony\AI\Platform\Bridge\Cache\Tests\Fixtures\Coordinate;
use Symfony\AI\Platform\Bridge\Cache\Tests\Fixtures\Trip;
use Symfony\AI\Platform\Bridge\Cache\Tests\Fixtures\TripStatus;
use Symfony\AI\Platform\Bridge\Cache\Tests\Fixtures\Voucher;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Message\Content\Collection;
use Symfony\AI\Platform\Message\Content\DocumentUrl;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlainConverter;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\WebSearchResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorFromClassMetadata;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class CachePlatformTest extends TestCase
{
    public function testPlatformCanReturnCachedResultWhenCalledTwice()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform(
            $platform,
            new MonotonicClock(),
            new TagAwareAdapter(new ArrayAdapter()),
        );

        $deferredResult = $cachedPlatform->invoke('foo', 'bar', [
            'prompt_cache_key' => 'symfony',
        ]);

        $this->assertSame('test content', $deferredResult->getResult()->getContent());
        $this->assertTrue($deferredResult->getMetadata()->has('cached_at'));

        $secondDeferredResult = $cachedPlatform->invoke('foo', 'bar', [
            'prompt_cache_key' => 'symfony',
        ]);

        $this->assertSame('test content', $secondDeferredResult->getResult()->getContent());
        $this->assertTrue($secondDeferredResult->getMetadata()->has('cached_at'));
        $this->assertSame($deferredResult->getMetadata()->get('cached_at'), $secondDeferredResult->getMetadata()->get('cached_at'));
    }

    public function testPlatformReportsTheTokenUsageOnce()
    {
        $textResult = new TextResult('test content');
        $textResult->getMetadata()->add('token_usage', new TokenUsage(null, null, null, null, null, null, null, null, null, null, 15));

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter($textResult), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        // the first call fills the cache, the second one reads from it
        for ($i = 0; $i < 2; ++$i) {
            $deferredResult = $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony']);

            $this->assertSame(15, $deferredResult->getResult()->getMetadata()->get('token_usage')->getTotalTokens());
            $this->assertSame(15, $deferredResult->getMetadata()->get('token_usage')->getTotalTokens());
            $this->assertTrue($deferredResult->getResult()->getMetadata()->get('cached'));
        }
    }

    public function testPlatformCachesTheRawResultTheResultWasConvertedFrom()
    {
        $result = new TextResult('accepted');
        $result->setRawResult(new InMemoryRawResult(['answer' => 'accepted']));

        $platform = $this->createMock(PlatformInterface::class);
        $platform->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter($result), new InMemoryRawResult(['answer' => 'rejected']),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony'])->getResult();
        $deferredResult = $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony']);

        $this->assertSame(['answer' => 'accepted'], $deferredResult->getRawResult()->getData());
    }

    public function testPlatformRestoresCachedObjectResultWithSharedSerializer()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new ObjectResult(new City('Paris'))), new InMemoryRawResult(),
        ));

        $objectNormalizer = new ObjectNormalizer();
        $serializer = new Serializer([new ResultNormalizer($objectNormalizer), $objectNormalizer], [new JsonEncoder()]);

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()), $serializer);

        $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony'])->getResult();
        $deferredResult = $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony']);

        $this->assertEquals(new City('Paris'), $deferredResult->getResult()->getContent());
    }

    public function testPlatformCanReturnCachedResultWhenCalledTwiceWithMessageBag()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $adapter = new ArrayAdapter();

        $cachedPlatform = new CachePlatform(
            $platform,
            new MonotonicClock(),
            new TagAwareAdapter($adapter),
        );

        $messageBag = new MessageBag(
            Message::ofUser('Hello there'),
        );

        $deferredResult = $cachedPlatform->invoke('foo', $messageBag, [
            'prompt_cache_key' => 'symfony',
        ]);

        $this->assertSame('test content', $deferredResult->getResult()->getContent());
        $this->assertTrue($deferredResult->getMetadata()->has('cached_at'));
        $this->assertCount(3, $adapter->getValues());

        $secondDeferredResult = $cachedPlatform->invoke('foo', $messageBag, [
            'prompt_cache_key' => 'symfony',
        ]);

        $this->assertCount(3, $adapter->getValues());
        $this->assertSame('test content', $secondDeferredResult->getResult()->getContent());
        $this->assertTrue($secondDeferredResult->getMetadata()->has('cached_at'));
        $this->assertSame($deferredResult->getMetadata()->get('cached_at'), $secondDeferredResult->getMetadata()->get('cached_at'));
    }

    public function testPlatformReturnsCachedResultForSeparateMessageBagWithSameContent()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        $deferredResult = $cachedPlatform->invoke('foo', new MessageBag(Message::ofUser('Hello there')), ['prompt_cache_key' => 'symfony']);
        $deferredResult->getResult();
        $secondDeferredResult = $cachedPlatform->invoke('foo', new MessageBag(Message::ofUser('Hello there')), ['prompt_cache_key' => 'symfony']);

        $this->assertSame('test content', $secondDeferredResult->getResult()->getContent());
        $this->assertSame($deferredResult->getMetadata()->get('cached_at'), $secondDeferredResult->getMetadata()->get('cached_at'));
    }

    public function testPlatformDoesNotReturnCachedResultWhenMessageBagGrows()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')->willReturnOnConsecutiveCalls(
            new DeferredResult(new PlainConverter(new TextResult('first')), new InMemoryRawResult()),
            new DeferredResult(new PlainConverter(new TextResult('second')), new InMemoryRawResult()),
        );

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));
        $messageBag = new MessageBag(Message::ofUser('Hello there'));

        $first = $cachedPlatform->invoke('foo', $messageBag, ['prompt_cache_key' => 'symfony']);
        $second = $cachedPlatform->invoke('foo', $messageBag->with(Message::ofAssistant('first'))->with(Message::ofUser('And now?')), ['prompt_cache_key' => 'symfony']);

        $this->assertSame('first', $first->getResult()->getContent());
        $this->assertSame('second', $second->getResult()->getContent());
    }

    public function testPlatformDoesNotShareCacheBetweenDifferentOptions()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony', 'temperature' => 0.1])->getResult();
        $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony', 'temperature' => 0.9]);
    }

    public function testPlatformDoesNotShareCacheBetweenDifferentModelOptions()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(3))->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        $cachedPlatform->invoke(new Model('foo', [], ['temperature' => 0.1]), 'bar', ['prompt_cache_key' => 'symfony'])->getResult();
        $cachedPlatform->invoke(new Model('foo', [], ['temperature' => 0.9]), 'bar', ['prompt_cache_key' => 'symfony']);
        $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony'])->getResult();
    }

    public function testPlatformSharesCacheBetweenModelAndCallOptionsResultingInTheSameOptions()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        $cachedPlatform->invoke(new Model('foo', [], ['temperature' => 0.1]), 'bar', ['prompt_cache_key' => 'symfony'])->getResult();
        $cachedPlatform->invoke(new Model('foo'), 'bar', ['prompt_cache_key' => 'symfony', 'temperature' => 0.1]);
    }

    public function testPlatformDoesNotForwardCacheOptionsWhenBypassingTheCache()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')
            ->with('foo', 'bar', [PlatformOptions::TEMPERATURE => 0.1])
            ->willReturn(new DeferredResult(new PlainConverter(new TextResult('test content')), new InMemoryRawResult()));

        $cachedPlatform = new CachePlatform($platform);

        $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony', 'prompt_cache_ttl' => 5, PlatformOptions::TEMPERATURE => 0.1]);
    }

    public function testPlatformBypassesCacheForOptionsThatCannotBeHashed()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));
        $options = ['prompt_cache_key' => 'symfony', PlatformOptions::PROVIDER_OPTIONS => ['callback' => static fn () => null]];

        $this->assertFalse($cachedPlatform->invoke('foo', 'bar', $options)->getResult()->getMetadata()->has('cached_at'));
        $cachedPlatform->invoke('foo', 'bar', $options)->getResult();
    }

    public function testPlatformCachesContentObjectInput()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $document = new DocumentUrl('https://example.com/document.pdf');
        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        $deferredResult = $cachedPlatform->invoke('foo', $document, ['prompt_cache_key' => 'symfony']);
        $this->assertSame('test content', $deferredResult->getResult()->getContent());
        $this->assertTrue($deferredResult->getMetadata()->has('cached_at'));

        $secondDeferredResult = $cachedPlatform->invoke('foo', $document, ['prompt_cache_key' => 'symfony']);
        $this->assertSame('test content', $secondDeferredResult->getResult()->getContent());
        $this->assertSame($deferredResult->getMetadata()->get('cached_at'), $secondDeferredResult->getMetadata()->get('cached_at'));
    }

    public function testPlatformDoesNotShareCacheBetweenDifferentContentObjectInputs()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        $cachedPlatform->invoke('foo', new DocumentUrl('https://example.com/first.pdf'), ['prompt_cache_key' => 'symfony'])->getResult();
        $cachedPlatform->invoke('foo', new DocumentUrl('https://example.com/second.pdf'), ['prompt_cache_key' => 'symfony']);
    }

    public function testPlatformCachesArrayInput()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        $deferredResult = $cachedPlatform->invoke('foo', [new Collection(new Text('Hello'), new Image('image-bytes', 'image/png'))], ['prompt_cache_key' => 'symfony']);
        $deferredResult->getResult();
        $secondDeferredResult = $cachedPlatform->invoke('foo', [new Collection(new Text('Hello'), new Image('image-bytes', 'image/png'))], ['prompt_cache_key' => 'symfony']);

        $this->assertSame('test content', $secondDeferredResult->getResult()->getContent());
        $this->assertSame($deferredResult->getMetadata()->get('cached_at'), $secondDeferredResult->getMetadata()->get('cached_at'));
    }

    public function testPlatformDoesNotShareCacheBetweenDifferentContentArrayInputs()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        $cachedPlatform->invoke('foo', [new Collection(new Text('First'), new Image('first-bytes', 'image/png'))], ['prompt_cache_key' => 'symfony'])->getResult();
        $cachedPlatform->invoke('foo', [new Collection(new Text('Second'), new Image('second-bytes', 'image/jpeg'))], ['prompt_cache_key' => 'symfony']);
    }

    public function testPlatformDoesNotShareCacheBetweenDifferentArrayInputsWithInvalidUtf8()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        $cachedPlatform->invoke('foo', ['first', "second \xff"], ['prompt_cache_key' => 'symfony'])->getResult();
        $cachedPlatform->invoke('foo', ["third \xff", 'fourth'], ['prompt_cache_key' => 'symfony']);
    }

    public function testPlatformBypassesCacheForArrayInputsThatCannotBeHashed()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));
        $input = ['bar', static fn () => null];

        $this->assertFalse($cachedPlatform->invoke('foo', $input, ['prompt_cache_key' => 'symfony'])->getResult()->getMetadata()->has('cached_at'));
        $cachedPlatform->invoke('foo', $input, ['prompt_cache_key' => 'symfony'])->getResult();
    }

    public function testPlatformBypassesCacheForUnsupportedObjectInput()
    {
        $input = new Collection(new Text('foo'));

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')->with('foo', $input, [])->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        $this->assertFalse($cachedPlatform->invoke('foo', $input, ['prompt_cache_key' => 'symfony'])->getResult()->getMetadata()->has('cached_at'));
        $cachedPlatform->invoke('foo', $input, ['prompt_cache_key' => 'symfony'])->getResult();
    }

    public function testPlatformCachesWithTheConfiguredCacheKeyByDefault()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')->with('foo', 'bar', [])->willReturnCallback(static fn (): DeferredResult => new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()), $this->createSerializer(), 'default');

        $first = $cachedPlatform->invoke('foo', 'bar')->getResult()->getMetadata();
        $second = $cachedPlatform->invoke('foo', 'bar')->getResult()->getMetadata();
        $other = $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'other'])->getResult()->getMetadata();

        $this->assertStringStartsWith('default', $first->get('cache_key'));
        $this->assertSame($first->get('cache_key'), $second->get('cache_key'));
        $this->assertStringStartsWith('other', $other->get('cache_key'));
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('provideCallsWithoutCache')]
    public function testPlatformDoesNotCacheWithoutCacheOrCacheKey(bool $hasCache, ?string $cacheKey, array $options)
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')->with('foo', 'bar', ['temperature' => 0.5])->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), $hasCache ? new TagAwareAdapter(new ArrayAdapter()) : null, $this->createSerializer(), $cacheKey);

        $this->assertFalse($cachedPlatform->invoke('foo', 'bar', ['temperature' => 0.5] + $options)->getResult()->getMetadata()->has('cached_at'));
        $cachedPlatform->invoke('foo', 'bar', ['temperature' => 0.5] + $options)->getResult();
    }

    /**
     * @return iterable<string, array{bool, string|null, array<string, mixed>}>
     */
    public static function provideCallsWithoutCache(): iterable
    {
        yield 'no cache key' => [true, null, ['prompt_cache_ttl' => 5]];
        yield 'opt-out of a single call' => [true, 'default', ['prompt_cache_key' => '', 'prompt_cache_ttl' => 5]];
        yield 'no cache' => [false, 'default', ['prompt_cache_key' => 'symfony', 'prompt_cache_ttl' => 5]];
    }

    public function testPlatformUsesCustomCacheKeyGenerator()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $generator = new class implements CacheKeyGenerator {
            public function supports(object $input): bool
            {
                return $input instanceof \stdClass;
            }

            public function generate(object $input): string
            {
                return $input->id;
            }
        };

        $input = new \stdClass();
        $input->id = 'custom-key';

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()), $this->createSerializer(), null, null, [$generator]);

        $deferredResult = $cachedPlatform->invoke('foo', $input, ['prompt_cache_key' => 'symfony']);
        $this->assertSame('test content', $deferredResult->getResult()->getContent());

        $secondDeferredResult = $cachedPlatform->invoke('foo', $input, ['prompt_cache_key' => 'symfony']);
        $this->assertSame($deferredResult->getMetadata()->get('cached_at'), $secondDeferredResult->getMetadata()->get('cached_at'));
    }

    public function testPlatformCannotReturnCachedResultWhenCalledTwiceWhileUsingShortCustomTtl()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')->willReturnCallback(static fn (): DeferredResult => new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $clock = new MonotonicClock();

        $cachedPlatform = new CachePlatform(
            $platform,
            $clock,
            new TagAwareAdapter(new ArrayAdapter()),
        );

        $deferredResult = $cachedPlatform->invoke('foo', 'bar', [
            'prompt_cache_key' => 'symfony',
            'prompt_cache_ttl' => 2,
        ]);

        $this->assertSame('test content', $deferredResult->getResult()->getContent());
        $this->assertTrue($deferredResult->getMetadata()->has('cached_at'));

        $clock->sleep(3);

        $secondDeferredResult = $cachedPlatform->invoke('foo', 'bar', [
            'prompt_cache_key' => 'symfony',
        ]);

        $this->assertSame('test content', $secondDeferredResult->getResult()->getContent());
        $this->assertTrue($secondDeferredResult->getMetadata()->has('cached_at'));
        $this->assertNotSame($deferredResult->getMetadata()->get('cached_at'), $secondDeferredResult->getMetadata()->get('cached_at'));
    }

    public function testPlatformCanReturnCachedResultWhenCalledTwiceWhileUsingShortCustomTtl()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $clock = new MonotonicClock();

        $cachedPlatform = new CachePlatform(
            $platform,
            $clock,
            new TagAwareAdapter(new ArrayAdapter()),
        );

        $deferredResult = $cachedPlatform->invoke('foo', 'bar', [
            'prompt_cache_key' => 'symfony',
            'prompt_cache_ttl' => 5,
        ]);

        $this->assertSame('test content', $deferredResult->getResult()->getContent());
        $this->assertTrue($deferredResult->getMetadata()->has('cached_at'));

        $clock->sleep(2);

        $secondDeferredResult = $cachedPlatform->invoke('foo', 'bar', [
            'prompt_cache_key' => 'symfony',
        ]);

        $this->assertSame('test content', $secondDeferredResult->getResult()->getContent());
        $this->assertTrue($secondDeferredResult->getMetadata()->has('cached_at'));
        $this->assertSame($deferredResult->getMetadata()->get('cached_at'), $secondDeferredResult->getMetadata()->get('cached_at'));
    }

    /**
     * @param list<mixed> $arguments
     */
    #[DataProvider('provideSerializerArguments')]
    public function testPlatformCachesToolCalls(array $arguments)
    {
        $toolCalls = [new ToolCall('call-1', 'get_weather', ['city' => 'Paris', 'radius' => 1.0], 'sig-1'), new ToolCall('call-2', 'clock')];

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new ToolCallResult($toolCalls)), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()), ...$arguments);

        // the first call fills the cache, the second one reads from it
        for ($i = 0; $i < 2; ++$i) {
            $deferredResult = $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony']);

            $this->assertEquals($toolCalls, $deferredResult->asToolCalls());
            $this->assertSame(1.0, $deferredResult->asToolCalls()[0]->getArguments()['radius']);
            $this->assertTrue($deferredResult->getMetadata()->has('cached_at'));
        }
    }

    /**
     * @return iterable<string, array{list<mixed>}>
     */
    public static function provideSerializerArguments(): iterable
    {
        $objectNormalizer = new ObjectNormalizer();

        yield 'default serializer' => [[]];
        yield 'shared serializer' => [[new Serializer([new ResultNormalizer($objectNormalizer), $objectNormalizer], [new JsonEncoder()])]];
    }

    public function testPlatformDoesNotCacheStreams()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')
            ->willReturnCallback(static fn (): DeferredResult => new DeferredResult(
                new PlainConverter(new StreamResult((static function (): \Generator {
                    yield new TextDelta('Hello ');
                    yield new TextDelta('world');
                })())),
                new InMemoryRawResult(),
            ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        for ($i = 0; $i < 2; ++$i) {
            $deferredResult = $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony']);

            $this->assertSame(['Hello ', 'world'], array_map(
                static fn (TextDelta $delta): string => $delta->getText(),
                iterator_to_array($deferredResult->asStream(), false),
            ));
            $this->assertFalse($deferredResult->getMetadata()->has('cached_at'));
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('provideStreamingCalls')]
    public function testPlatformBypassesCacheForStreamingCalls(string|Model $model, array $options)
    {
        $expected = new DeferredResult(new PlainConverter(new TextResult('test content')), new InMemoryRawResult());

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->with($model, 'bar', $options)->willReturn($expected);

        $cache = $this->createMock(TagAwareAdapter::class);
        $cache->expects($this->never())->method('getItem');

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), $cache);

        $this->assertSame($expected, $cachedPlatform->invoke($model, 'bar', $options + ['prompt_cache_key' => 'symfony', 'prompt_cache_ttl' => 5]));
    }

    /**
     * @return iterable<string, array{string|Model, array<string, mixed>}>
     */
    public static function provideStreamingCalls(): iterable
    {
        yield 'call option' => ['foo', ['stream' => true]];
        yield 'model option' => [new Model('foo', [], ['stream' => true]), []];
    }

    #[DataProvider('provideResultsThatCannotBeNormalized')]
    public function testPlatformDoesNotCacheResultsThatCannotBeNormalized(ResultInterface $result)
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter($result), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        $this->assertSame($result, $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony'])->getResult());
        $this->assertSame($result, $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony'])->getResult());
    }

    /**
     * @return iterable<string, array{ResultInterface}>
     */
    public static function provideResultsThatCannotBeNormalized(): iterable
    {
        $node = new \stdClass();
        $node->parent = $node;

        yield 'unsupported result type' => [new MultiPartResult([new WebSearchResult('symfony ai'), new TextResult('test content')])];
        yield 'object with circular reference' => [new ObjectResult($node)];
        yield 'tool call arguments without JSON representation' => [new ToolCallResult([new ToolCall('call-1', 'search', ['radius' => \INF])])];
    }

    public function testPlatformCachesNestedObjectsWithDefaultSerializer()
    {
        $trip = new Trip(new City('Paris'), [new City('Berlin'), new City('Cologne')], new \DateTimeImmutable('2026-12-31 12:30:15.123456+01:00'), TripStatus::Planned);

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new ObjectResult($trip)), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony'])->getResult();
        $deferredResult = $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony']);

        $this->assertEquals($trip, $deferredResult->asObject());
        $this->assertTrue($deferredResult->getMetadata()->has('cached_at'));
    }

    #[DataProvider('provideResultsThatCannotBeRestored')]
    public function testPlatformReturnsTheLiveResultWhenItCannotBeRestored(ResultInterface $result)
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter($result), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        $this->assertSame($result, $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony'])->getResult());
        $this->assertSame($result, $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony'])->getResult());
    }

    /**
     * @return iterable<string, array{ResultInterface}>
     */
    public static function provideResultsThatCannotBeRestored(): iterable
    {
        yield 'constructor argument without getter' => [new ObjectResult(new Voucher('SYMFONY'))];
        yield 'private state' => [new ObjectResult((new Basket())->applyDiscount(10))];
        yield 'nested object of unknown type' => [new ObjectResult(new Basket(new City('Paris')))];
        yield 'dynamic properties' => [new ObjectResult((object) ['name' => 'Paris'])];
        yield 'part of a result' => [new MultiPartResult([new TextResult('test content'), new ObjectResult((new Basket())->applyDiscount(10))])];
    }

    /**
     * @param array{class: class-string, payload: mixed} $entry
     */
    #[DataProvider('provideEntriesThatCannotBeRestored')]
    public function testPlatformReplacesAnEntryThatCannotBeRestoredAnymore(array $entry)
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')->with('foo', 'bar', [])->willReturnCallback(static fn (): DeferredResult => new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $cache = new TagAwareAdapter(new ArrayAdapter());
        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), $cache);

        $cacheKey = $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony'])->getResult()->getMetadata()->get('cache_key');

        $item = $cache->getItem($cacheKey);
        $item->set(['result' => $entry] + $item->get());
        $cache->save($item);

        // the live result replaces the entry, the second call reads it
        for ($i = 0; $i < 2; ++$i) {
            $this->assertSame('test content', $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony'])->asText());
        }
    }

    /**
     * @return iterable<string, array{array{class: class-string, payload: mixed}}>
     */
    public static function provideEntriesThatCannotBeRestored(): iterable
    {
        yield 'removed class' => [['class' => ObjectResult::class, 'payload' => ['type' => 'App\\Removed', 'content' => []]]];
        yield 'constructor throwing an exception' => [['class' => ObjectResult::class, 'payload' => ['type' => Coordinate::class, 'content' => ['latitude' => 123.4]]]];
        yield 'outdated payload' => [['class' => TextResult::class, 'payload' => null]];
    }

    public function testPlatformDefersTheCallUntilTheResultIsRead()
    {
        $converter = $this->createMock(ResultConverterInterface::class);
        $converter->expects($this->exactly(2))->method('convert')->willThrowException(new AuthenticationException('Invalid API key.'));

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')->willReturnCallback(static fn (): DeferredResult => new DeferredResult($converter, new InMemoryRawResult()));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        // an error isn't cached, so the second call reaches the platform again
        for ($i = 0; $i < 2; ++$i) {
            $deferredResult = $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony']);

            try {
                $deferredResult->getResult();
                $this->fail('Reading the result should throw the error of the provider.');
            } catch (AuthenticationException $e) {
                $this->assertSame('Invalid API key.', $e->getMessage());
            }
        }
    }

    public function testPlatformCachesResultsOfResponsesThatAreNotJson()
    {
        $httpClient = new MockHttpClient(new MockResponse("\xff\xfb\x90", ['response_headers' => ['content-type' => 'audio/mpeg']]));

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturn(new DeferredResult(
            new PlainConverter(new BinaryResult("\xff\xfb\x90", 'audio/mpeg')), new RawHttpResult($httpClient->request('POST', 'https://example.com/speech')),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));

        $this->assertSame("\xff\xfb\x90", $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony'])->asBinary());

        $cachedResult = $cachedPlatform->invoke('foo', 'bar', ['prompt_cache_key' => 'symfony']);
        $this->assertSame("\xff\xfb\x90", $cachedResult->asBinary());
        $this->assertSame([], $cachedResult->getRawResult()->getData());
    }

    public function testPlatformBypassesCacheForMessagesThatCannotBeKeyed()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(2))->method('invoke')->willReturnCallback(static fn (): DeferredResult => new DeferredResult(
            new PlainConverter(new TextResult('test content')), new InMemoryRawResult(),
        ));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()));
        $messages = new MessageBag(Message::ofUser("invalid \xff"));

        $this->assertSame('test content', $cachedPlatform->invoke('foo', $messages, ['prompt_cache_key' => 'symfony'])->asText());
        $this->assertSame('test content', $cachedPlatform->invoke('foo', $messages, ['prompt_cache_key' => 'symfony'])->asText());
    }

    public function testPlatformDoesNotHideErrorsOfACacheKeyGenerator()
    {
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->never())->method('invoke');

        $generator = $this->createStub(CacheKeyGenerator::class);
        $generator->method('supports')->willReturn(true);
        $generator->method('generate')->willThrowException(new \LogicException('Broken generator.'));

        $cachedPlatform = new CachePlatform($platform, new MonotonicClock(), new TagAwareAdapter(new ArrayAdapter()), $this->createSerializer(), 'default', null, [$generator]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Broken generator.');

        $cachedPlatform->invoke('foo', new \stdClass());
    }

    private function createSerializer(): Serializer
    {
        return new Serializer([
            new ResultNormalizer(new ObjectNormalizer(
                null,
                null,
                null,
                new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]),
                new ClassDiscriminatorFromClassMetadata(new ClassMetadataFactory(new AttributeLoader())),
            )),
        ], [new JsonEncoder()]);
    }
}
