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

final class Voucher
{
    public function __construct(
        private readonly string $code,
    ) {
    }

    public function matches(string $code): bool
    {
        return $code === $this->code;
    }
}
