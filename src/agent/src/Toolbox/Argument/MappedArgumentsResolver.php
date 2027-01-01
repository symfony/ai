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

use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;
use Symfony\AI\Agent\Toolbox\Exception\InvalidToolCallArgumentsException;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * Denormalizes all arguments of the tool call into the parameter with #[MapToolArguments].
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class MappedArgumentsResolver implements ToolArgumentResolverInterface
{
    public function __construct(
        private readonly DenormalizerInterface $denormalizer,
    ) {
    }

    public function supports(\ReflectionParameter $parameter): bool
    {
        return [] !== $parameter->getAttributes(MapToolArguments::class) && $parameter->getType() instanceof \ReflectionNamedType;
    }

    public function isProvidedByModel(): bool
    {
        return true;
    }

    public function resolve(\ReflectionParameter $parameter, ToolCall $toolCall): iterable
    {
        try {
            yield $this->denormalizer->denormalize($toolCall->getArguments(), (string) $parameter->getType(), 'json');
        } catch (SerializerException $e) {
            throw new InvalidToolCallArgumentsException(\sprintf('Cannot map arguments for tool "%s": "%s".', $toolCall->getName(), $e->getMessage()), previous: $e);
        }
    }
}
