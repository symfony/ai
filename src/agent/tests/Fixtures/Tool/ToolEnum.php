<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\Fixtures\Tool;

use Symfony\Component\JsonSchema\Attribute\JsonSchemaConstraint;

final class ToolEnum
{
    public function __invoke(
        #[JsonSchemaConstraint(enum: ['red', 'green', 'blue'])]
        string $color,
    ): string {
        return "Color: $color";
    }
}
