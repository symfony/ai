<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Execution;

use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Agent\Execution\Update\Progress;

/**
 * Numbers the progress updates of an execution and keeps them in memory, to poll them with a cursor.
 *
 * Attach it with {@see ExecutionInterface::onProgress()} before the execution is consumed.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class ProgressRecorder
{
    /**
     * @var list<ExecutionEvent>
     */
    private array $events = [];

    public function __invoke(Progress $progress): void
    {
        // a delta is sent for every token, recording them would grow the events without bound
        if (Progress::STAGE_DELTA === $progress->getStage()) {
            return;
        }

        $this->record($progress);
    }

    /**
     * Records a progress update, with the next sequence unless an explicit one is given.
     *
     * @throws InvalidArgumentException when the explicit sequence is not greater than the last recorded one
     */
    public function record(Progress $progress, ?int $sequence = null): void
    {
        $last = [] === $this->events ? 0 : $this->events[array_key_last($this->events)]->getSequence();
        $sequence ??= $last + 1;

        if ($sequence <= $last) {
            throw new InvalidArgumentException(\sprintf('The sequence must be greater than the last recorded one (%d), got %d.', $last, $sequence));
        }

        $this->events[] = ExecutionEvent::fromProgress($sequence, $progress);
    }

    /**
     * The events recorded after the given sequence, in order.
     *
     * @return list<ExecutionEvent>
     */
    public function since(int $sequence = 0): array
    {
        return array_values(array_filter(
            $this->events,
            static fn (ExecutionEvent $event): bool => $event->getSequence() > $sequence,
        ));
    }
}
