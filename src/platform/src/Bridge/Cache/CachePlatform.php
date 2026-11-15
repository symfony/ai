<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cache;

use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Metadata\Metadata;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlainConverter;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerExceptionInterface;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorFromClassMetadata;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\String\UnicodeString;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 */
final class CachePlatform implements PlatformInterface
{
    /**
     * @param string|null                 $cacheKey           Caches every call, unless it passes an empty "prompt_cache_key" option; without it, only calls passing that option are cached
     * @param iterable<CacheKeyGenerator> $cacheKeyGenerators Tried in order to key non-scalar inputs (objects)
     */
    public function __construct(
        private readonly PlatformInterface $platform,
        private readonly ClockInterface $clock = new MonotonicClock(),
        private readonly (CacheInterface&TagAwareAdapterInterface)|null $cache = null,
        private readonly SerializerInterface&NormalizerInterface&DenormalizerInterface $serializer = new Serializer([
            new ResultNormalizer(new ObjectNormalizer(
                propertyTypeExtractor: new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]),
                classDiscriminatorResolver: new ClassDiscriminatorFromClassMetadata(new ClassMetadataFactory(new AttributeLoader())),
            )),
        ], [new JsonEncoder()]),
        private readonly ?string $cacheKey = null,
        private readonly ?int $cacheTtl = null,
        private iterable $cacheKeyGenerators = [
            new MessageBagCacheKeyGenerator(),
            new DocumentUrlCacheKeyGenerator(),
            new ImageUrlCacheKeyGenerator(),
            new FileCacheKeyGenerator(),
        ],
    ) {
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        $namespace = $options['prompt_cache_key'] ?? $this->cacheKey;
        $ttl = $options['prompt_cache_ttl'] ?? $this->cacheTtl;

        unset($options['prompt_cache_key'], $options['prompt_cache_ttl']);

        if (null === $this->cache || null === $namespace || '' === $namespace) {
            return $this->platform->invoke($model, $input, $options);
        }

        $mergedOptions = $model instanceof Model ? PlatformOptions::merge($model->getOptions(), $options) : $options;

        if ($mergedOptions['stream'] ?? false) {
            return $this->platform->invoke($model, $input, $options);
        }

        $modelName = $model instanceof Model ? $model->getName() : $model;

        try {
            $normalizedInput = match (true) {
                \is_string($input) => md5($input),
                \is_array($input) => $this->hash($input),
                default => $this->generateInputCacheKey($input),
            };
            $normalizedOptions = $this->hash($mergedOptions);
        } catch (InvalidArgumentException) {
            return $this->platform->invoke($model, $input, $options);
        }

        $modelTag = (new UnicodeString($modelName))->camel()->toString();
        $item = $this->cache->getItem($namespace.$modelTag.$normalizedInput.$normalizedOptions);

        if ($item->isHit()) {
            try {
                return $this->restore($item->get(), $options);
            } catch (\Throwable) {
                // the classes of the application can throw anything, the live result replaces the entry
            }
        }

        $item->tag($modelTag);

        if (null !== $ttl) {
            $item->expiresAfter($ttl);
        }

        $deferredResult = $this->platform->invoke($model, $input, $options);
        $deferredResult->onConvert(function (ResultInterface $result) use ($deferredResult, $item): ResultInterface {
            $cacheMetadata = $this->store($item, $result, $deferredResult->getRawResult());

            $result->getMetadata()->merge($cacheMetadata);
            $deferredResult->getMetadata()->merge($cacheMetadata);

            return $result;
        });

        return $deferredResult;
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->platform->getModelCatalog();
    }

    private function store(CacheItem $item, ResultInterface $result, RawResultInterface $rawResult): Metadata
    {
        try {
            $normalizedResult = $this->serializer->normalize($result, null, [ResultNormalizer::CACHE_ENTRY => true]);
        } catch (InvalidArgumentException|SerializerExceptionInterface|\JsonException) {
            // e.g. streams have no cacheable shape
            return new Metadata();
        }

        try {
            $rawData = ($result->getRawResult() ?? $rawResult)->getData();
        } catch (HttpClientExceptionInterface|\JsonException) {
            // e.g. audio is not JSON
            $rawData = [];
        }

        $cachedAt = $this->clock->now()->getTimestamp();

        $isSaved = $this->cache->save($item->set([
            'result' => $normalizedResult,
            'raw_data' => $rawData,
            'metadata' => $result->getMetadata()->all(),
            'cached_at' => $cachedAt,
            'cache_key' => $item->getKey(),
        ]));

        return new Metadata($isSaved ? ['cached' => true, 'cache_key' => $item->getKey(), 'cached_at' => $cachedAt] : []);
    }

    /**
     * @param array{result: mixed, raw_data: array<string, mixed>, metadata: array<string, mixed>, cached_at: int, cache_key: string} $cached
     * @param array<string, mixed>                                                                                                    $options
     */
    private function restore(array $cached, array $options): DeferredResult
    {
        $result = new DeferredResult(
            new PlainConverter($this->serializer->denormalize($cached['result'], ResultInterface::class, null, [ResultNormalizer::CACHE_ENTRY => true])),
            new InMemoryRawResult($cached['raw_data']),
            $options,
        );

        // Only set here, DeferredResult merges it into the restored result.
        $result->getMetadata()->set([
            ...$cached['metadata'],
            'cached' => true,
            'cache_key' => $cached['cache_key'],
            'cached_at' => $cached['cached_at'],
        ]);

        return $result;
    }

    /**
     * @param array<mixed> $data
     */
    private function hash(array $data): string
    {
        try {
            return hash('xxh128', serialize($data));
        } catch (\Exception $e) {
            throw new InvalidArgumentException('Closures and other data that cannot be serialized have no cache key.', previous: $e);
        }
    }

    private function generateInputCacheKey(object $input): string
    {
        foreach ($this->cacheKeyGenerators as $generator) {
            if ($generator->supports($input)) {
                return $generator->generate($input);
            }
        }

        throw new InvalidArgumentException(\sprintf('Unsupported input type: "%s".', get_debug_type($input)));
    }
}
