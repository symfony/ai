<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Contract\JsonSchema\Enricher;

use Symfony\AI\Platform\Contract\JsonSchema\Attribute\JsonSchemaFile;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\JsonSchemaProvider;
use Symfony\AI\Platform\Contract\JsonSchema\Provider\SchemaProviderInterface;
use Symfony\AI\Platform\Exception\IOException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\Component\JsonSchema\Configuration;
use Symfony\Component\JsonSchema\PropertySchemaEnricher\PropertySchema;
use Symfony\Component\JsonSchema\PropertySchemaEnricher\PropertySchemaEnricherInterface;
use Symfony\Component\JsonSchema\SchemaDocument;

/**
 * Applies the #[JsonSchemaFile] and #[JsonSchemaProvider] attributes of a property or a tool parameter.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class SchemaAttributeEnricher implements PropertySchemaEnricherInterface, ParameterSchemaEnricherInterface
{
    /**
     * @var array<string, SchemaProviderInterface>
     */
    private readonly array $providers;

    /**
     * @param iterable<string, SchemaProviderInterface> $providers
     */
    public function __construct(iterable $providers = [])
    {
        $this->providers = $providers instanceof \Traversable ? iterator_to_array($providers) : $providers;
    }

    public function enrich(PropertySchema $property, Configuration $config, SchemaDocument $document): PropertySchema
    {
        if (!property_exists($property->class, $property->property)) {
            return $property;
        }

        $schema = $this->apply(new \ReflectionProperty($property->class, $property->property), $property->schema);

        return $schema === $property->schema ? $property : $property->withSchema($schema);
    }

    /**
     * @internal
     */
    public function enrichParameter(\ReflectionParameter $parameter, array $schema, Configuration $config): array
    {
        return $this->apply($parameter, $schema);
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     *
     * @internal
     */
    public function apply(\ReflectionProperty|\ReflectionParameter $reflector, array $schema): array
    {
        foreach ($reflector->getAttributes() as $reflectionAttribute) {
            $attribute = match ($reflectionAttribute->getName()) {
                JsonSchemaFile::class, JsonSchemaProvider::class => $reflectionAttribute->newInstance(),
                default => null,
            };

            if ($attribute instanceof JsonSchemaFile) {
                try {
                    $fileSchema = json_decode((string) file_get_contents($attribute->path), true, flags: \JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    throw new IOException(\sprintf('Failed to load the schema from "%s"', $attribute->path), 0, $e);
                }

                // Lists like "enum" replace the generated ones instead of being merged by index.
                foreach ($fileSchema as $key => $value) {
                    if (\is_array($value) && array_is_list($value)) {
                        unset($schema[$key]);
                    }
                }

                $schema = array_replace_recursive($schema, $fileSchema);
            }

            if ($attribute instanceof JsonSchemaProvider) {
                if (!isset($this->providers[$attribute->provider])) {
                    throw new RuntimeException(\sprintf('Schema provider "%s" is not registered. Register it as a service tagged "ai.platform.json_schema.provider" or pass it to the enricher.', $attribute->provider));
                }

                $fragment = $this->providers[$attribute->provider]->getSchemaFragment($attribute->context);
                $schema = array_replace_recursive(array_diff_key($schema, $fragment), $fragment);
            }
        }

        return $schema;
    }
}
