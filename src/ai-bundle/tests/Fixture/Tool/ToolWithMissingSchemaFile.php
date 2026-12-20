<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\AiBundle\Tests\Fixture\Tool;

use Symfony\AI\Platform\Contract\JsonSchema\Attribute\JsonSchemaFile;

final class ToolWithMissingSchemaFile
{
    public function __invoke(
        #[JsonSchemaFile(__DIR__.'/non_existent.json')]
        string $query,
    ): string {
        return $query;
    }
}
