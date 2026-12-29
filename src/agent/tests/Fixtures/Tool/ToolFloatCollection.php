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

use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('tool_float_collection', 'A tool with float collection parameters')]
final class ToolFloatCollection
{
    /**
     * @param list<float>          $values
     * @param array<string,?float> $byName
     * @param float[][]|null       $matrix
     * @param array<int|float>     $mixed
     */
    public function __invoke(array $values, array $byName = [], ?array $matrix = null, array $mixed = []): string
    {
        return json_encode([$values, $byName, $matrix, $mixed], \JSON_PRESERVE_ZERO_FRACTION);
    }
}
