<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Fixtures\StructuredOutput;

use Symfony\Component\JsonSchema\Attribute\JsonSchemaConstraint;

class ExampleDto
{
    public function __construct(
        public string $name,
        #[JsonSchemaConstraint(enum: [7, 19])] public int $taxRate,
        #[JsonSchemaConstraint(enum: ['Foo', 'Bar', null])] public ?string $category,
        #[JsonSchemaConstraint(description: 'The quantity of the ingredient', example: '2 cups')] public ?string $quantity = null,
    ) {
    }
}
