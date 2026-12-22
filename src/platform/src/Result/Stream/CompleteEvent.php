<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Result\Stream;

use Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class CompleteEvent extends Event
{
    /**
     * @var list<DeltaInterface>
     */
    private array $appended = [];

    /**
     * Emits deltas at the end of the stream, to the listeners that follow and to the consumer.
     */
    public function append(DeltaInterface ...$deltas): void
    {
        $this->appended = [...$this->appended, ...array_values($deltas)];
    }

    /**
     * @internal
     *
     * @return list<DeltaInterface>
     */
    public function takeAppended(): array
    {
        $deltas = $this->appended;
        $this->appended = [];

        return $deltas;
    }
}
