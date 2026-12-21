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

final class ToolExclusiveMinimum
{
    public function __invoke(
        #[JsonSchemaConstraint(exclusiveMinimum: 5)]
        int $value,
    ): string {
        return "Value: $value";
    }
}
