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
use Symfony\Component\JsonSchema\Attribute\JsonSchemaConstraint;

#[AsTool('tool_with_scalar_constraints', 'A tool with #[JsonSchemaConstraint] constraints on scalar parameters')]
final class ToolWithScalarConstraints
{
    /**
     * @param string     $reference The order reference, e.g. "ORD-2026-0042"
     * @param int        $quantity  The number of items, between 1 and 10
     * @param array<int> $ratings   Individual ratings, at most 3, without duplicates
     */
    public function __invoke(
        #[JsonSchemaConstraint(pattern: '^ORD-\d{4}-\d{4}$')]
        string $reference,
        #[JsonSchemaConstraint(minimum: 1, maximum: 10)]
        int $quantity,
        #[JsonSchemaConstraint(maxItems: 3, uniqueItems: true)]
        array $ratings,
    ): string {
        return \sprintf('Order "%s": %d item(s).', $reference, $quantity);
    }
}
