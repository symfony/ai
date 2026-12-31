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
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlainConverter;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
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
use Symfony\Contracts\Cache\ItemInterface;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 */
final class CachePlatform implements PlatformInterface
{
    /**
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
        if (null === $this->cache || !\array_key_exists('prompt_cache_key', $options) || '' === $options['prompt_cache_key']) {
            return $this->platform->invoke($model, $input, $options);
        }

        $namespace = $options['prompt_cache_key'] ?? $this->cacheKey;
        $ttl = $options['prompt_cache_ttl'] ?? $this->cacheTtl;

        unset($options['prompt_cache_key'], $options['prompt_cache_ttl']);

        $mergedOptions = $model instanceof Model ? array_merge($model->getOptions(), $options) : $options;

        if ($mergedOptions['stream'] ?? false) {
            // the cache would make concurrent calls wait for each other
            return $this->platform->invoke($model, $input, $options);
        }

        $modelName = $model instanceof Model ? $model->getName() : $model;

        $normalizedInput = match (true) {
            \is_string($input) => md5($input),
            \is_array($input) => null,
            default => $this->generateInputCacheKey($input),
        };

        try {
            $normalizedInput ??= hash('xxh128', serialize($input));
            $normalizedOptions = hash('xxh128', serialize($mergedOptions));
        } catch (\Exception) {
            // inputs or options holding closures can't be keyed
            return $this->platform->invoke($model, $input, $options);
        }

        $cacheKey = (new UnicodeString())->join([
            $namespace,
            (new UnicodeString($modelName))->camel(),
            $normalizedInput,
            $normalizedOptions,
        ]);

        $liveResult = null;
        $cached = $this->cache->get($cacheKey, function (ItemInterface $item, bool &$save) use ($model, $modelName, $input, $options, $cacheKey, $ttl, &$liveResult): ?array {
            $item->tag((new UnicodeString($modelName))->camel());

            if (null !== $ttl) {
                $item->expiresAfter($ttl);
            }

            $liveResult = $this->platform->invoke($model, $input, $options);

            $result = $liveResult->getResult();

            try {
                $normalizedResult = $this->serializer->normalize($result, null, [ResultNormalizer::CACHE_ENTRY => true]);
            } catch (InvalidArgumentException|SerializerExceptionInterface|\JsonException) {
                // streams and results without a cacheable shape are handed out as they are
                $save = false;

                return null;
            }

            return [
                'result' => $normalizedResult,
                'raw_data' => ($result->getRawResult() ?? $liveResult->getRawResult())->getData(),
                'metadata' => $result->getMetadata()->all(),
                'cached_at' => $this->clock->now()->getTimestamp(),
                'cache_key' => $cacheKey,
            ];
        });

        if (null === $cached) {
            return $liveResult;
        }

        try {
            $restoredResult = $this->serializer->denormalize($cached['result'], ResultInterface::class, null, [ResultNormalizer::CACHE_ENTRY => true]);
        } catch (\Throwable) {
            // the classes of the application can throw anything
            $this->cache->delete($cacheKey);

            return $liveResult ?? $this->platform->invoke($model, $input, $options);
        }

        $result = new DeferredResult(
            new PlainConverter($restoredResult),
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

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->platform->getModelCatalog();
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
