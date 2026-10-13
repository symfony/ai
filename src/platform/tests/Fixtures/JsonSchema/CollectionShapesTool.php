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

final class CollectionShapesTool
{
    /**
     * @param array{name: string, age?: int} $person
     * @param array<string, string>          $labels
     * @param list<Category>                 $categories
     */
    public function __invoke(mixed $any, array $person, array $labels, Category $category, array $categories): void
    {
    }
}
