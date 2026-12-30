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

/**
 * The properties of a class to describe, down to those of nested objects that already exist.
 *
 * @internal
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class PropertySelection
{
    /**
     * @param class-string                          $class
     * @param array<string, PropertySelection|null> $properties PHP property names, null to describe the property in full
     */
    public function __construct(
        private readonly string $class,
        private readonly array $properties,
    ) {
    }

    /**
     * @return class-string
     */
    public function getClass(): string
    {
        return $this->class;
    }

    /**
     * @return array<string, PropertySelection|null>
     */
    public function getProperties(): array
    {
        return $this->properties;
    }

    /**
     * The selection in the format of the Serializer's `attributes` context, e.g. `['title', 'destination' => ['mayor']]`.
     *
     * @return array<int|string, mixed>
     */
    public function toAttributes(): array
    {
        $attributes = [];
        foreach ($this->properties as $name => $selection) {
            if (null === $selection) {
                $attributes[] = $name;
                continue;
            }

            $attributes[$name] = $selection->toAttributes();
        }

        return $attributes;
    }
}
