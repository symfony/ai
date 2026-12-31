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

final class Basket
{
    private int $discount = 0;

    public function __construct(
        public readonly mixed $content = null,
    ) {
    }

    public function applyDiscount(int $discount): self
    {
        $this->discount = $discount;

        return $this;
    }

    public function isDiscounted(): bool
    {
        return 0 !== $this->discount;
    }
}
