<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Toolbox\Argument;

use Symfony\AI\Agent\Toolbox\Exception\InvalidToolCallArgumentsException;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;

/**
 * Denormalizes the argument of the tool call with the name of the parameter.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class DenormalizingResolver implements ToolArgumentResolverInterface
{
    public function __construct(
        private readonly DenormalizerInterface $denormalizer,
        private readonly TypeResolver $typeResolver,
    ) {
    }

    public function supports(\ReflectionParameter $parameter): bool
    {
        return true;
    }

    public function isProvidedByModel(): bool
    {
        return true;
    }

    public function resolve(\ReflectionParameter $parameter, ToolCall $toolCall): iterable
    {
        $name = $parameter->getName();
        if (!\array_key_exists($name, $toolCall->getArguments())) {
            return;
        }

        $value = $toolCall->getArguments()[$name];
        $type = $this->typeResolver->resolve($parameter);

        if ($type instanceof NullableType) {
            if (null === $value) {
                yield null;

                return;
            }

            $type = $type->getWrappedType();
        }

        $dimensions = '';
        while ($type instanceof CollectionType) {
            $dimensions .= '[]';
            $type = $type->getCollectionValueType();
        }

        $type .= $dimensions;

        if ('float' === $type && \is_int($value)) {
            $value = (float) $value;
        }

        if ($this->denormalizer->supportsDenormalization($value, $type, 'json')) {
            try {
                $value = $this->denormalizer->denormalize($value, $type, 'json');
            } catch (SerializerException $e) {
                throw new InvalidToolCallArgumentsException(\sprintf('Invalid value for parameter "%s" of tool "%s": "%s"', $name, $toolCall->getName(), $e->getMessage()), previous: $e);
            }
        }

        yield $value;
    }
}
