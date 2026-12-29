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

#[AsTool('tool_with_letter_pattern', 'A tool with a #[JsonSchemaConstraint] pattern matching letters of any script')]
final class ToolWithLetterPattern
{
    /**
     * @param string $city The name of the city, letters only
     */
    public function __invoke(
        #[JsonSchemaConstraint(pattern: '^\p{L}+$')]
        string $city,
    ): string {
        return \sprintf('City "%s".', $city);
    }
}
