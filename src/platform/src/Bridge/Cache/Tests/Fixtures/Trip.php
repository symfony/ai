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

final class Trip
{
    /**
     * @param City[] $stops
     */
    public function __construct(
        public readonly City $destination,
        public readonly array $stops,
        public readonly \DateTimeImmutable $departure,
        public readonly TripStatus $status,
    ) {
    }
}
