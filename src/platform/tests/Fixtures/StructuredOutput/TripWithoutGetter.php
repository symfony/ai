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

final class TripWithoutGetter
{
    public ?string $title = null;

    private ?City $destination = null;

    public function setDestination(?City $destination): void
    {
        $this->destination = $destination;
    }

    public function describeDestination(): ?City
    {
        return $this->destination;
    }
}
