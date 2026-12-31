<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cache\Tests\Fixtures;

final class Coordinate
{
    public function __construct(
        public readonly float $latitude,
    ) {
        if (abs($latitude) > 90) {
            throw new \DomainException('The latitude is out of range.');
        }
    }
}
