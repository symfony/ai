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

use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\ExampleBackedEnum;
use Symfony\Component\Validator\Constraints as Assert;

final class NullabilityConstraintsDto
{
    public function __construct(
        #[Assert\NotBlank]
        public ?string $title,
        #[Assert\NotNull]
        public ?ExampleBackedEnum $status,
        #[Assert\NotBlank(allowNull: true)]
        public ?string $note = null,
        #[Assert\Blank]
        public ?string $empty = null,
    ) {
    }
}
