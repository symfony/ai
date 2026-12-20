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

final class CollectionShapesDto
{
    /**
     * @param array{name: string, age?: int} $person
     * @param array<string, string>          $labels
     * @param array<int, string>             $byIndex
     * @param list<string>                   $tags
     * @param array<mixed>                   $plain
     * @param iterable<string>               $items
     */
    public function __construct(
        public mixed $any,
        public array $person,
        public array $labels,
        public array $byIndex,
        public array $tags,
        public array $plain,
        public iterable $items,
    ) {
    }
}
