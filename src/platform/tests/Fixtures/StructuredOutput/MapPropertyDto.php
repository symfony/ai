<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Fixtures\StructuredOutput;

class MapPropertyDto
{
    /**
     * @param array<string, string> $labels
     * @param list<string>          $tags
     */
    public function __construct(
        public array $labels = [],
        public array $tags = [],
    ) {
    }
}
