<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Toolbox;

use Symfony\AI\Agent\Toolbox\Argument\DenormalizingResolver;
use Symfony\AI\Agent\Toolbox\Argument\MappedArgumentsResolver;
use Symfony\AI\Agent\Toolbox\Argument\SourceCollectionResolver;
use Symfony\AI\Agent\Toolbox\Argument\ToolArgumentResolverInterface;
use Symfony\AI\Agent\Toolbox\Argument\ToolCallResolver;
use Symfony\AI\Agent\Toolbox\Exception\InvalidToolCallArgumentsException;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorFromClassMetadata;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;

/**
 * @author Valtteri R <valtzu@gmail.com>
 */
final class ToolCallArgumentResolver implements ToolCallArgumentResolverInterface
{
    /**
     * @var list<ToolArgumentResolverInterface>
     */
    private readonly array $defaultResolvers;
    private readonly ToolArgumentResolverInterface $fallbackResolver;

    /**
     * @param iterable<ToolArgumentResolverInterface> $resolvers Asked before the default ones, pass them to the MapToolArgumentsSchemaFactory as well
     */
    public function __construct(
        ?DenormalizerInterface $denormalizer = null,
        ?TypeResolver $typeResolver = null,
        private readonly iterable $resolvers = [],
    ) {
        if (null === $denormalizer) {
            $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
            $propertyTypeExtractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
            $denormalizer = new Serializer([
                new DateTimeNormalizer(),
                new BackedEnumNormalizer(),
                new ObjectNormalizer(
                    $classMetadataFactory,
                    new MetadataAwareNameConverter($classMetadataFactory),
                    null,
                    $propertyTypeExtractor,
                    new ClassDiscriminatorFromClassMetadata($classMetadataFactory),
                ),
                new ArrayDenormalizer(),
            ]);
        }

        $this->defaultResolvers = [
            new ToolCallResolver(),
            new SourceCollectionResolver(),
            new MappedArgumentsResolver($denormalizer),
        ];
        $this->fallbackResolver = new DenormalizingResolver($denormalizer, $typeResolver ?? TypeResolver::create());
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidToolCallArgumentsException When a mandatory tool parameter is missing or an argument cannot be denormalized
     */
    public function resolveArguments(Tool $metadata, ToolCall $toolCall): array
    {
        $reference = $metadata->getReference();
        $method = new \ReflectionMethod($reference->getClass(), $reference->getMethod());

        $resolvers = [];
        $modelParameters = [];
        foreach ($method->getParameters() as $parameter) {
            $resolver = $this->getResolver($parameter);
            $resolvers[$parameter->getName()] = $resolver;
            if ($resolver->isProvidedByModel()) {
                $modelParameters[$parameter->getName()] = $parameter;
            }
        }

        MappedToolArgument::forMethod($method, $modelParameters);

        $arguments = [];
        foreach ($method->getParameters() as $parameter) {
            $name = $parameter->getName();
            foreach ($resolvers[$name]->resolve($parameter, $toolCall) as $value) {
                $arguments[$name] = $value;
                continue 2;
            }

            if (!$parameter->isOptional()) {
                throw new InvalidToolCallArgumentsException(\sprintf('Parameter "%s" is mandatory for tool "%s".', $name, $toolCall->getName()));
            }
        }

        return $arguments;
    }

    private function getResolver(\ReflectionParameter $parameter): ToolArgumentResolverInterface
    {
        foreach ([$this->resolvers, $this->defaultResolvers] as $resolvers) {
            foreach ($resolvers as $resolver) {
                if ($resolver->supports($parameter)) {
                    return $resolver;
                }
            }
        }

        return $this->fallbackResolver;
    }
}
