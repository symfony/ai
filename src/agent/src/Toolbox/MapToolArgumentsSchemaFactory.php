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

use Symfony\AI\Platform\Contract\JsonSchema\Factory;
use Symfony\AI\Platform\Contract\JsonSchema\ParametersSchemaFactoryInterface;
use Symfony\AI\Platform\Contract\JsonSchema\PropertiesSchemaFactoryInterface;

/**
 * Describes the parameters of a tool with #[MapToolArguments] by the properties of the mapped class.
 *
 * @author Illia Vasylevskyi <ineersa@gmail.com>
 */
final class MapToolArgumentsSchemaFactory implements ParametersSchemaFactoryInterface
{
    public function __construct(
        private readonly ParametersSchemaFactoryInterface&PropertiesSchemaFactoryInterface $inner = new Factory(),
    ) {
    }

    public function buildParameters(string $className, string $methodName, array $context = []): ?array
    {
        $method = new \ReflectionMethod($className, $methodName);
        if (null !== $mapped = MappedToolArgument::forMethod($method)) {
            return $this->inner->buildProperties($mapped->className, $context);
        }

        $schema = $this->inner->buildParameters($className, $methodName, $context);
        foreach ($method->getParameters() as $parameter) {
            if (!MappedToolArgument::isInjected($parameter) || !isset($schema['properties'][$parameter->name])) {
                continue;
            }

            unset($schema['properties'][$parameter->name]);
            if ([] === $schema['properties']) {
                return null;
            }

            if (isset($schema['required'])) {
                $schema['required'] = array_values(array_diff($schema['required'], [$parameter->name]));
                if ([] === $schema['required']) {
                    unset($schema['required']);
                }
            }
        }

        return $schema;
    }
}
