<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Contract\JsonSchema;

use Symfony\AI\Platform\Contract\JsonSchema\Enricher\ParameterSchemaEnricherInterface;
use Symfony\AI\Platform\Contract\JsonSchema\Enricher\RequiredPropertyEnricher;
use Symfony\AI\Platform\Contract\JsonSchema\Enricher\SchemaAttributeEnricher;
use Symfony\AI\Platform\Contract\JsonSchema\Enricher\ValidatorConstraintsEnricher;
use Symfony\Component\JsonSchema\ClassSchemaResolver\ClassSchemaResolverInterface;
use Symfony\Component\JsonSchema\ClassSchemaResolver\NativeClassSchemaResolver;
use Symfony\Component\JsonSchema\Configuration;
use Symfony\Component\JsonSchema\DefinitionPolicy\ShortNameDefinitionPolicy;
use Symfony\Component\JsonSchema\DefinitionProcessor\DefinitionProcessorInterface;
use Symfony\Component\JsonSchema\Dialect;
use Symfony\Component\JsonSchema\DialectKeywords;
use Symfony\Component\JsonSchema\Direction;
use Symfony\Component\JsonSchema\NullSyntax;
use Symfony\Component\JsonSchema\PropertySchemaEnricher\AttributePropertySchemaEnricher;
use Symfony\Component\JsonSchema\PropertySchemaEnricher\PropertySchemaEnricherInterface;
use Symfony\Component\JsonSchema\Schema;
use Symfony\Component\JsonSchema\SchemaGenerator;
use Symfony\Component\PropertyInfo\Extractor\PhpStanExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\Extractor\SerializerExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractorInterface;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorFromClassMetadata;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolverInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @phpstan-type JsonSchema array{
 *     type: 'object',
 *     properties: array<string, array<string, mixed>|\ArrayObject<string, mixed>>,
 *     required?: list<string>,
 *     additionalProperties: false,
 *     '$defs'?: array<string, array<string, mixed>>,
 * }
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class Factory implements ParametersSchemaFactoryInterface, PropertiesSchemaFactoryInterface
{
    /**
     * @internal
     */
    public const PROPERTY_SELECTION = 'property_selection';

    private readonly SchemaGenerator $generator;
    /**
     * @var list<ParameterSchemaEnricherInterface>
     */
    private readonly array $parameterSchemaEnrichers;
    private readonly Configuration $config;

    /**
     * @param iterable<PropertySchemaEnricherInterface>|null $propertySchemaEnrichers null for the validator constraints, #[JsonSchemaConstraint] and schema attribute enrichers
     * @param iterable<ClassSchemaResolverInterface>|null    $classSchemaResolvers    null for the native class resolver
     * @param iterable<DefinitionProcessorInterface>|null    $definitionProcessors    null for none
     */
    public function __construct(
        ?iterable $propertySchemaEnrichers = null,
        ?iterable $classSchemaResolvers = null,
        ?iterable $definitionProcessors = null,
        ?PropertyInfoExtractorInterface $propertyInfoExtractor = null,
        ?ClassMetadataFactoryInterface $classMetadataFactory = null,
        ?TypeResolverInterface $typeResolver = null,
    ) {
        $classMetadataFactory ??= new ClassMetadataFactory(new AttributeLoader());

        $propertySchemaEnrichers = null === $propertySchemaEnrichers ? self::getDefaultEnrichers() : iterator_to_array($propertySchemaEnrichers, false);
        $this->parameterSchemaEnrichers = array_values(array_filter($propertySchemaEnrichers, static fn (PropertySchemaEnricherInterface $enricher): bool => $enricher instanceof ParameterSchemaEnricherInterface));

        $this->generator = new SchemaGenerator(
            $propertyInfoExtractor ?? self::createPropertyInfoExtractor($classMetadataFactory),
            new PropertySelectionDefinitionPolicy(new ShortNameDefinitionPolicy()),
            $classSchemaResolvers ?? [new NativeClassSchemaResolver([], $classMetadataFactory)],
            [new PropertySelectionProvider()],
            [...$propertySchemaEnrichers, new RequiredPropertyEnricher()],
            $definitionProcessors ?? [],
            new MetadataAwareNameConverter($classMetadataFactory),
            $classMetadataFactory,
            new ClassDiscriminatorFromClassMetadata($classMetadataFactory),
            $typeResolver,
        );
        $this->config = self::createConfigurationFor(new Dialect('#/$defs/', NullSyntax::Union, false), []);
    }

    public function buildParameters(string $className, string $methodName, array $context = []): ?array
    {
        $parameters = (new \ReflectionMethod($className, $methodName))->getParameters();
        $config = $this->createConfiguration($context);
        $schema = $this->generator->generateForParameters($parameters, $config)->flatten();
        $root = $schema->getRoot();

        if (!isset($root['properties'])) {
            return null;
        }

        foreach ($parameters as $parameter) {
            if (!isset($root['properties'][$parameter->name])) {
                continue;
            }

            $property = (array) $root['properties'][$parameter->name];
            unset($property['default']);
            // The toolbox passes a variadic parameter a single value, so it is described by its item schema.
            if ($parameter->isVariadic() && isset($property['items'])) {
                $property = [...(array) $property['items'], ...array_diff_key($property, ['type' => true, 'items' => true])];
            }
            foreach ($this->parameterSchemaEnrichers as $enricher) {
                $property = $enricher->enrichParameter($parameter, $property, $config);
            }
            $root['properties'][$parameter->name] = $property;
        }

        $parametersSchema = ['type' => 'object', 'properties' => $root['properties'], 'required' => $root['required'] ?? [], 'additionalProperties' => false];
        if ([] === $parametersSchema['required']) {
            unset($parametersSchema['required']);
        }

        return self::withDefinitions(self::normalize($parametersSchema), $schema);
    }

    public function buildProperties(string $className, array $context = []): ?array
    {
        $schema = $this->generator->generate(Type::object($className), $this->createConfiguration($context))->flatten();
        $root = self::normalize($schema->getRoot());

        if ([] === $schema->getDefinitions() && !isset($root['properties'])) {
            return null;
        }

        return self::withDefinitions($root, $schema);
    }

    /**
     * @return list<PropertySchemaEnricherInterface>
     */
    private static function getDefaultEnrichers(): array
    {
        $enrichers = [];
        if (interface_exists(ValidatorInterface::class)) {
            $enrichers[] = new ValidatorConstraintsEnricher();
        }
        $enrichers[] = new AttributePropertySchemaEnricher();
        $enrichers[] = new SchemaAttributeEnricher();

        return $enrichers;
    }

    private static function createPropertyInfoExtractor(ClassMetadataFactoryInterface $classMetadataFactory): PropertyInfoExtractorInterface
    {
        $reflectionExtractor = new ReflectionExtractor();
        $phpStanExtractor = new PhpStanExtractor();

        return new PropertyInfoExtractor(
            [new SerializerExtractor($classMetadataFactory), $reflectionExtractor],
            [$phpStanExtractor, $reflectionExtractor],
            [$phpStanExtractor],
            [$reflectionExtractor],
            [$reflectionExtractor],
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    private function createConfiguration(array $context): Configuration
    {
        $groups = $context['serializer_groups'] ?? [];
        $selection = $context[self::PROPERTY_SELECTION] ?? null;

        if ([] === $groups && null === $selection) {
            return $this->config;
        }

        return self::createConfigurationFor($this->config->dialect, $groups, $selection);
    }

    /**
     * @param list<string> $groups
     */
    private static function createConfigurationFor(?Dialect $dialect, array $groups, ?PropertySelection $selection = null): Configuration
    {
        return new Configuration($dialect, $groups, $selection?->toAttributes(), [], false, null, null, null, null, Direction::Input, null === $selection ? [] : [self::PROPERTY_SELECTION => $selection]);
    }

    /**
     * @param array<string, mixed> $root
     *
     * @return array<string, mixed>
     */
    private static function withDefinitions(array $root, Schema $schema): array
    {
        if ([] === $definitions = $schema->getDefinitions()) {
            return $root;
        }

        return [...$root, '$defs' => \array_map(self::normalize(...), $definitions)];
    }

    /**
     * Unwraps the schemas into arrays, keeping empty ones as \ArrayObject so they encode as {}, drops the empty items and
     * additionalProperties schemas, which allow any value, and adds null to the enum of nullable schemas.
     *
     * @param array<string, mixed>|\ArrayObject<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function normalize(array|\ArrayObject $schema): array
    {
        $schema = (array) $schema;

        if (isset($schema['enum']) && DialectKeywords::allowsNull($schema) && !\in_array(null, $schema['enum'], true)) {
            $schema['enum'][] = null;
        }

        foreach ($schema as $keyword => $value) {
            if ($value instanceof \ArrayObject) {
                $schema[$keyword] = $value = (array) $value;
            }

            if (\in_array($keyword, ['items', 'additionalProperties'], true) && [] === $value) {
                unset($schema[$keyword]);

                continue;
            }

            if (\is_array($value) && !\in_array($keyword, ['type', 'enum', 'const', 'required', 'examples'], true)) {
                $schema[$keyword] = array_is_list($value) || \in_array($keyword, ['properties', '$defs'], true)
                    ? \array_map(static fn (mixed $item): mixed => \is_array($item) || $item instanceof \ArrayObject ? self::normalizeSubschema($item) : $item, $value)
                    : self::normalizeSubschema($value);
            }
        }

        return $schema;
    }

    /**
     * @param array<string, mixed>|\ArrayObject<string, mixed> $schema
     *
     * @return array<string, mixed>|\ArrayObject<string, mixed>
     */
    private static function normalizeSubschema(array|\ArrayObject $schema): array|\ArrayObject
    {
        $schema = self::normalize($schema);

        return [] === $schema ? new \ArrayObject() : $schema;
    }
}
