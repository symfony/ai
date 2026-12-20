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

use Symfony\Component\Validator\Constraints as Assert;

final class ConstrainedMapsDto
{
    /**
     * @param array<string, string>   $labels
     * @param array<string, int>|null $counts
     * @param array{name: string}     $person
     */
    public function __construct(
        #[Assert\Count(min: 1, max: 3)]
        #[Assert\All([new Assert\Length(max: 5)])]
        public array $labels,
        #[Assert\All([new Assert\Positive()])]
        public ?array $counts,
        #[Assert\Count(max: 2)]
        public array $person,
    ) {
    }
}
