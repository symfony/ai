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
use Symfony\AI\Platform\Result\StreamResult;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class DeltaEvent extends Event
{
    private bool $skipDelta = false;

    /**
     * @var DeltaInterface|\Generator<DeltaInterface>
     */
    private DeltaInterface|\Generator $delta;

    /**
     * @var list<DeltaInterface>
     */
    private array $prepended = [];

    /**
     * @var list<DeltaInterface>
     */
    private array $appended = [];

    public function __construct(
        StreamResult $result,
        DeltaInterface $delta,
    ) {
        parent::__construct($result);
        $this->delta = $delta;
    }

    /**
     * Replaces the delta about to be yielded.
     *
     * @param DeltaInterface|\Generator<DeltaInterface> $delta
     */
    public function setDelta(DeltaInterface|\Generator $delta): void
    {
        $this->delta = $delta;
    }

    /**
     * @return DeltaInterface|\Generator<DeltaInterface>
     */
    public function getDelta(): DeltaInterface|\Generator
    {
        return $this->delta;
    }

    /**
     * Emits deltas ahead of this one, to the listeners that follow and to the consumer.
     */
    public function prepend(DeltaInterface ...$deltas): void
    {
        $this->prepended = [...$this->prepended, ...array_values($deltas)];
    }

    /**
     * Emits deltas right after this one, to the listeners that follow and to the consumer.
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
    public function takePrepended(): array
    {
        $deltas = $this->prepended;
        $this->prepended = [];

        return $deltas;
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

    public function skipDelta(): void
    {
        $this->skipDelta = true;
    }

    public function isDeltaSkipped(): bool
    {
        return $this->skipDelta;
    }
}
