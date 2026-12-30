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

use Symfony\Component\JsonSchema\Configuration;
use Symfony\Component\JsonSchema\PropertySchemaProvider\PropertySchemaProviderInterface;
use Symfony\Component\JsonSchema\SchemaDocument;
use Symfony\Component\TypeInfo\Type;

/**
 * Describes a selected nested object by its own class, so it is neither nullable nor one of several classes.
 *
 * @internal
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class PropertySelectionProvider implements PropertySchemaProviderInterface
{
    public function provide(string $class, string $property, Configuration $config, SchemaDocument $document): ?array
    {
        $selection = $config->context[Factory::PROPERTY_SELECTION] ?? null;

        // The context is inherited by objects described in full, which have no attributes
        if (null === $config->attributes || !$selection instanceof PropertySelection) {
            return null;
        }

        $nested = $selection->getProperties()[$property] ?? null;
        if (null === $nested) {
            return null;
        }

        return $document->describe(Type::object($nested->getClass()), new Configuration(
            $config->dialect,
            $config->groups,
            $nested->toAttributes(),
            $config->ignoredAttributes,
            $config->allowExtraAttributes,
            $config->validationGroups,
            $config->definitionName,
            $config->definitionPrefix,
            $config->format,
            $config->direction,
            [...$config->context, Factory::PROPERTY_SELECTION => $nested],
        ));
    }
}
