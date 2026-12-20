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

use Symfony\Component\JsonSchema\Attribute\JsonSchemaConstraint;
use Symfony\Component\Validator\Constraints as Assert;

final class ConstraintOverridesValidatorDto
{
    public function __construct(
        #[Assert\Length(max: 10)]
        #[JsonSchemaConstraint(maxLength: 5)]
        public readonly string $name,
        #[Assert\Choice(choices: ['low', 'normal', 'high'])]
        #[JsonSchemaConstraint(enum: ['low', 'normal'])]
        public readonly string $priority,
    ) {
    }
}
