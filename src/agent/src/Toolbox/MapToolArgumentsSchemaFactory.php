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

use Symfony\AI\Agent\Toolbox\Argument\SourceCollectionResolver;
use Symfony\AI\Agent\Toolbox\Argument\ToolArgumentResolverInterface;
use Symfony\AI\Agent\Toolbox\Argument\ToolCallResolver;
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
    /**
     * @var list<ToolArgumentResolverInterface>
     */
    private readonly array $defaultResolvers;

    /**
     * @param iterable<ToolArgumentResolverInterface> $resolvers The same resolvers as passed to the ToolCallArgumentResolver
     */
    public function __construct(
        private readonly ParametersSchemaFactoryInterface&PropertiesSchemaFactoryInterface $inner = new Factory(),
        private readonly iterable $resolvers = [],
    ) {
        $this->defaultResolvers = [new ToolCallResolver(), new SourceCollectionResolver()];
    }

    public function buildParameters(string $className, string $methodName, array $context = []): ?array
    {
        $method = new \ReflectionMethod($className, $methodName);
        $parameters = array_column($method->getParameters(), null, 'name');
        $modelParameters = array_filter($parameters, $this->isProvidedByModel(...));

        if (null !== $mapped = MappedToolArgument::forMethod($method, $modelParameters)) {
            return $this->inner->buildProperties($mapped->className, $context);
        }

        $schema = $this->inner->buildParameters($className, $methodName, $context);
        foreach (array_keys(array_diff_key($parameters, $modelParameters)) as $name) {
            if (!isset($schema['properties'][$name])) {
                continue;
            }

            unset($schema['properties'][$name]);
            if ([] === $schema['properties']) {
                return null;
            }

            if (isset($schema['required'])) {
                $schema['required'] = array_values(array_diff($schema['required'], [$name]));
                if ([] === $schema['required']) {
                    unset($schema['required']);
                }
            }
        }

        return null === $schema ? null : self::withoutUnusedDefinitions($schema);
    }

    /**
     * Removes the definitions only the hidden parameters refer to.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function withoutUnusedDefinitions(array $schema): array
    {
        if (!isset($schema['$defs'])) {
            return $schema;
        }

        $definitions = $schema['$defs'];
        unset($schema['$defs']);

        $used = [];
        $pending = [$schema];
        while (null !== $current = array_pop($pending)) {
            $current = (array) $current;
            array_walk_recursive($current, static function (mixed $value) use ($definitions, &$used, &$pending): void {
                if (!\is_string($value) || !str_starts_with($value, '#/$defs/')) {
                    return;
                }

                $name = strtr(substr($value, \strlen('#/$defs/')), ['~1' => '/', '~0' => '~']);
                if (isset($definitions[$name]) && !isset($used[$name])) {
                    $used[$name] = true;
                    $pending[] = $definitions[$name];
                }
            });
        }

        if ([] !== $used) {
            $schema['$defs'] = array_intersect_key($definitions, $used);
        }

        return $schema;
    }

    private function isProvidedByModel(\ReflectionParameter $parameter): bool
    {
        foreach ([$this->resolvers, $this->defaultResolvers] as $resolvers) {
            foreach ($resolvers as $resolver) {
                if ($resolver->supports($parameter)) {
                    return $resolver->isProvidedByModel();
                }
            }
        }

        return true;
    }
}
