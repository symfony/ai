<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Contract\JsonSchema\Attribute;

/**
 * Merges the schema fragment of a {@see \Symfony\AI\Platform\Contract\JsonSchema\Provider\SchemaProviderInterface}
 * into the schema of a property or a parameter when the schema is generated.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
final class JsonSchemaProvider
{
    /**
     * @param string               $provider Service ID of the provider, its class name by default
     * @param array<string, mixed> $context  Passed to the provider's getSchemaFragment() call
     */
    public function __construct(
        public readonly string $provider,
        public readonly array $context = [],
    ) {
    }
}
