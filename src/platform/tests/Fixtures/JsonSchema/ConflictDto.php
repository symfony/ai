<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Fixtures\JsonSchema;

use Symfony\AI\Platform\Contract\JsonSchema\Attribute\JsonSchemaProvider;
use Symfony\Component\JsonSchema\Attribute\JsonSchemaConstraint;

final class ConflictDto
{
    public function __construct(
        #[JsonSchemaConstraint(enum: ['a', 'b'])]
        #[JsonSchemaProvider(StatusProvider::class)]
        public readonly string $status,
    ) {
    }
}
