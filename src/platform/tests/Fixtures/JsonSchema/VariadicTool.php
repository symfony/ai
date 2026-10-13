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

final class VariadicTool
{
    /**
     * @param string $query   the search query
     * @param string ...$tags the tags to filter by
     */
    public function __invoke(string $query, string ...$tags): void
    {
    }
}
