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
use Symfony\Component\JsonSchema\DefinitionParent;
use Symfony\Component\JsonSchema\DefinitionPolicy\DefinitionPolicyInterface;
use Symfony\Component\JsonSchema\SchemaDocument;
use Symfony\Component\TypeInfo\Type\GenericType;
use Symfony\Component\TypeInfo\Type\ObjectType;

/**
 * Keeps definitions apart that select the same properties on nested objects of different classes.
 *
 * @internal
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class PropertySelectionDefinitionPolicy implements DefinitionPolicyInterface
{
    public function __construct(
        private readonly DefinitionPolicyInterface $definitionPolicy,
    ) {
    }

    /**
     * @param ObjectType<object>|GenericType<ObjectType<object>> $type
     */
    public function nameFor(ObjectType|GenericType $type, Configuration $config, SchemaDocument $document, ?DefinitionParent $parent = null): string
    {
        $name = $this->definitionPolicy->nameFor($type, $config, $document, $parent);
        $selection = $config->context[Factory::PROPERTY_SELECTION] ?? null;

        if (null === $config->attributes || !$selection instanceof PropertySelection) {
            return $name;
        }

        return $name.'-'.substr(hash('sha256', serialize($selection)), 0, 12);
    }
}
