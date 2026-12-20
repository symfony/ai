<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Gemini\Gemini;

/**
 * Turns a JSON Schema into the OpenAPI-flavored schema of Gemini's "responseSchema".
 *
 * The batch endpoint ignores "responseJsonSchema", so a batch sends its response
 * format as a "responseSchema", which rejects "additionalProperties" and array types.
 *
 * - Removes 'additionalProperties'.
 * - Converts array-style nullable types ['string', 'null'] to
 *   ['type' => 'string', 'nullable' => true], and removes the null value of an enum,
 *   as "nullable" allows it.
 *
 * @internal
 */
final class SchemaNormalizer
{
    /**
     * @template T of array
     *
     * @param T $schema
     *
     * @return T
     */
    public static function normalize(array $schema): array
    {
        unset($schema['additionalProperties']);

        if (isset($schema['type']) && \is_array($schema['type'])) {
            $nullIndex = array_search('null', $schema['type'], true);
            if (false !== $nullIndex) {
                $types = $schema['type'];
                unset($types[$nullIndex]);
                $types = array_values($types);

                if (1 === \count($types)) {
                    $schema['type'] = $types[0];
                    $schema['nullable'] = true;

                    if (isset($schema['enum'])) {
                        $schema['enum'] = array_values(array_filter($schema['enum'], static fn (mixed $value): bool => null !== $value));
                    }
                }
            }
        }

        foreach ($schema as &$value) {
            if (\is_array($value)) {
                $value = self::normalize($value);
            }
        }

        return $schema;
    }
}
