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

use Symfony\AI\Platform\Exception\InvalidArgumentException;

/**
 * Merges the JSON Schema of a file into the schema of a property or a parameter.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
final class JsonSchemaFile
{
    public function __construct(
        public readonly string $path,
    ) {
        if (!is_readable($path)) {
            throw new InvalidArgumentException(\sprintf('The schema file "%s" is not readable.', $path));
        }
    }
}
