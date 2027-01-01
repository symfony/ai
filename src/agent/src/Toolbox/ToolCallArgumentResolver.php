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

use Symfony\AI\Agent\Toolbox\Exception\InvalidToolCallArgumentsException;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerException;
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
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;

/**
 * @author Valtteri R <valtzu@gmail.com>
 */
final class ToolCallArgumentResolver implements ToolCallArgumentResolverInterface
{
    private readonly DenormalizerInterface $denormalizer;
    private readonly TypeResolver $typeResolver;

    public function __construct(
        ?DenormalizerInterface $denormalizer = null,
        ?TypeResolver $typeResolver = null,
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

        $this->denormalizer = $denormalizer;
        $this->typeResolver = $typeResolver ?? TypeResolver::create();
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
        $arguments = [];
        $parameters = [];
        $sources = null;
        foreach ($method->getParameters() as $parameter) {
            if (MappedToolArgument::isToolCall($parameter)) {
                $arguments[$parameter->getName()] = $toolCall;
            } elseif (MappedToolArgument::isSourceCollection($parameter)) {
                $arguments[$parameter->getName()] = $sources ??= new SourceCollection();
            } else {
                $parameters[$parameter->getName()] = $parameter;
            }
        }

        $mapped = MappedToolArgument::forMethod($method);
        if (null !== $mapped) {
            try {
                $argument = $this->denormalizer->denormalize($toolCall->getArguments(), $mapped->className, 'json');
            } catch (SerializerException $e) {
                throw new InvalidToolCallArgumentsException(\sprintf('Cannot map arguments for tool "%s": "%s".', $toolCall->getName(), $e->getMessage()), previous: $e);
            }

            return [
                $mapped->parameter->getName() => $argument,
                ...$arguments,
            ];
        }

        foreach ($parameters as $name => $reflectionParameter) {
            if (!\array_key_exists($name, $toolCall->getArguments())) {
                if (!$reflectionParameter->isOptional()) {
                    throw new InvalidToolCallArgumentsException(\sprintf('Parameter "%s" is mandatory for tool "%s".', $name, $toolCall->getName()));
                }
                continue;
            }

            $value = $toolCall->getArguments()[$name];
            $parameterType = $this->typeResolver->resolve($reflectionParameter);

            if ($parameterType instanceof NullableType) {
                $parameterType = $parameterType->getWrappedType();

                if (null === $value) {
                    $arguments[$name] = null;
                    continue;
                }
            }

            $dimensions = '';
            while ($parameterType instanceof CollectionType) {
                $dimensions .= '[]';
                $parameterType = $parameterType->getCollectionValueType();
            }

            // JSON may encode a whole number as an integer, including inside a float collection.
            $itemType = $parameterType instanceof NullableType ? $parameterType->getWrappedType() : $parameterType;
            if ('float' === (string) $itemType) {
                if ('' === $dimensions && \is_int($value)) {
                    $value = (float) $value;
                } elseif ('' !== $dimensions && \is_array($value)) {
                    array_walk_recursive($value, static function (mixed &$item): void {
                        if (\is_int($item)) {
                            $item = (float) $item;
                        }
                    });
                }
            }

            $parameterType .= $dimensions;

            if ($this->denormalizer->supportsDenormalization($value, $parameterType, 'json')) {
                try {
                    $value = $this->denormalizer->denormalize($value, $parameterType, 'json');
                } catch (SerializerException $e) {
                    throw new InvalidToolCallArgumentsException(\sprintf('Invalid value for parameter "%s" of tool "%s": "%s"', $name, $toolCall->getName(), $e->getMessage()), previous: $e);
                }
            }

            $arguments[$name] = $value;
        }

        return $arguments;
    }
}
