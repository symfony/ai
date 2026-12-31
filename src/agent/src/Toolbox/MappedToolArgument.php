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

use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;
use Symfony\AI\Agent\Toolbox\Exception\ToolConfigurationException;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Resolves an opt-in #[MapToolArguments] method signature for schema generation and argument resolution.
 *
 * @author Illia Vasylevskyi <ineersa@gmail.com>
 *
 * @internal
 */
final class MappedToolArgument
{
    private function __construct(
        public readonly \ReflectionParameter $parameter,
        public readonly string $className,
    ) {
    }

    public static function isToolCall(\ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof \ReflectionNamedType && ToolCall::class === $type->getName();
    }

    public static function isSourceCollection(\ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof \ReflectionNamedType && SourceCollection::class === $type->getName();
    }

    public static function isInjected(\ReflectionParameter $parameter): bool
    {
        return self::isToolCall($parameter) || self::isSourceCollection($parameter);
    }

    /**
     * @throws ToolConfigurationException When the attribute is present on an unsupported signature
     */
    public static function forMethod(\ReflectionMethod $method): ?self
    {
        $parameters = array_filter($method->getParameters(), static fn (\ReflectionParameter $parameter): bool => !self::isInjected($parameter));
        $mappedParameter = null;
        foreach ($parameters as $parameter) {
            if ([] !== $parameter->getAttributes(MapToolArguments::class)) {
                $mappedParameter = $parameter;
                break;
            }
        }

        if (null === $mappedParameter) {
            return null;
        }

        $className = $method->getDeclaringClass()->getName();
        $methodName = $method->getName();
        if (1 !== \count($parameters)) {
            throw ToolConfigurationException::invalidMapToolArguments($className, $methodName, 'the attribute is only valid on a method with exactly one parameter apart from injected arguments, and that parameter must carry the attribute.');
        }

        $parameter = $mappedParameter;
        if ($parameter->allowsNull()) {
            throw ToolConfigurationException::invalidMapToolArguments($className, $methodName, 'the mapped parameter must not be nullable.');
        }

        $type = $parameter->getType();
        if (!$type instanceof \ReflectionNamedType || $type->isBuiltin() || !class_exists($type->getName()) || !(new \ReflectionClass($type->getName()))->isInstantiable()) {
            throw ToolConfigurationException::invalidMapToolArguments($className, $methodName, 'the mapped parameter must be a concrete class.');
        }

        return new self($parameter, $type->getName());
    }
}
