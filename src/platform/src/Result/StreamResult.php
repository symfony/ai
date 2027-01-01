<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Result;

use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Result\Stream\AssistantMessageStreamListener;
use Symfony\AI\Platform\Result\Stream\CompleteEvent;
use Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface;
use Symfony\AI\Platform\Result\Stream\DeltaEvent;
use Symfony\AI\Platform\Result\Stream\ErrorEvent;
use Symfony\AI\Platform\Result\Stream\ListenerInterface;
use Symfony\AI\Platform\Result\Stream\StartEvent;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class StreamResult extends BaseResult
{
    private readonly AssistantMessageStreamListener $assistantMessage;

    /**
     * Weak on purpose: the generator holds the result, so a strong reference would make the pair
     * a cycle and defer freeing the underlying HTTP response to the cycle collector.
     *
     * @var \WeakReference<\Generator<DeltaInterface>>|null
     */
    private ?\WeakReference $stream = null;

    private bool $started = false;

    private bool $finished = false;

    private bool $consuming = false;

    private ?CompleteEvent $completion = null;

    private ?\Throwable $failure = null;

    /**
     * @var ListenerInterface[]
     */
    private array $completing = [];

    /**
     * @var list<array{DeltaInterface, ListenerInterface[]}>
     */
    private array $trailing = [];

    /**
     * Kept to resume the trailing delta an abandoned read stopped in.
     *
     * @var \Generator<DeltaInterface>|null
     */
    private ?\Generator $emitting = null;

    /**
     * @param \Generator<DeltaInterface> $generator
     * @param ListenerInterface[]        $listeners
     */
    public function __construct(
        private readonly \Generator $generator,
        private array $listeners = [],
    ) {
        $this->assistantMessage = new AssistantMessageStreamListener();
    }

    /**
     * The assistant turn this stream carried, draining what the caller has not read.
     *
     * Two cases return the turn as collected so far rather than a complete one: reading it from
     * inside the stream - a listener's onComplete(), say - because the generator cannot be resumed
     * while its body is running, and reading it after a partial iteration whose generator is gone,
     * because a fresh one would re-read the delta the abandoned one stopped on. Keep the generator
     * in a variable to have an abandoned stream finished here. A stream abandoned on a trailing
     * delta is past that risk and is always finished here.
     *
     * Do not call this from inside a loop over the stream: a suspended generator is indistinguishable
     * from an abandoned one, so the rest of the turn is drained and the loop ends on the next delta.
     * Attach an {@see AssistantMessageStreamListener} to read the turn mid-stream.
     */
    public function getAssistantMessage(): AssistantMessage
    {
        $stream = $this->stream?->get();

        if (!$this->consuming && !$this->finished && (null !== $stream || !$this->started || null !== $this->completion)) {
            $stream ??= $this->consume();

            while ($stream->valid()) {
                $stream->next();
            }
        }

        return $this->assistantMessage->getAssistantMessage();
    }

    public function addListener(ListenerInterface $listener): void
    {
        $this->listeners[] = $listener;
    }

    /**
     * @return ListenerInterface[]
     */
    public function getListeners(): array
    {
        return $this->listeners;
    }

    /**
     * The deltas, from where the last consumer left off: the stream is read once, so a generator
     * taken after it finished yields nothing and two iterated in parallel split the deltas.
     *
     * @return \Generator<DeltaInterface>
     */
    public function getContent(): \Generator
    {
        $stream = $this->consume();
        $this->stream = \WeakReference::create($stream);

        return $stream;
    }

    /**
     * @return \Generator<DeltaInterface>
     */
    private function consume(): \Generator
    {
        if ($this->finished) {
            return;
        }

        $this->consuming = true;

        // resuming an abandoned stream continues the turn it collected
        if (!$this->started) {
            $this->started = true;
            $this->assistantMessage->reset();

            $event = new StartEvent($this);
            foreach ($this->listeners as $listener) {
                $listener->onStart($event);
            }
            $this->getMetadata()->merge($event->getMetadata());
        }

        if (null !== $this->completion) {
            foreach ($this->complete() as $inner) {
                yield $inner;
            }

            return;
        }

        try {
            foreach ($this->generator as $delta) {
                foreach ($this->emit($delta, $this->listeners) as $inner) {
                    yield $inner;
                }
            }
        } catch (\Throwable $e) {
            // Notify listeners before rethrowing (see ErrorEvent); an abandoned stream breaks out
            // and tears the generator down without entering this catch, so it stays unbilled.
            $event = new ErrorEvent($this, $e);
            foreach ($this->listeners as $listener) {
                try {
                    $listener->onError($event);
                } catch (\Throwable) {
                    // The remaining listeners and the caller must see the original stream error.
                }
            }
            $this->getMetadata()->merge($event->getMetadata());

            $this->finished = true;
            $this->consuming = false;

            throw $e;
        }

        $this->completion = new CompleteEvent($this);
        $this->completing = $this->listeners;

        foreach ($this->complete() as $inner) {
            yield $inner;
        }
    }

    /**
     * Completes the listeners one by one, each after the trailing deltas of the ones before it.
     *
     * @return \Generator<DeltaInterface>
     */
    private function complete(): \Generator
    {
        $resumed = null !== $this->emitting;

        while (null !== $this->emitting || [] !== $this->trailing || [] !== $this->completing) {
            // a listener that fails must not keep the other listeners from completing
            try {
                if (null === $this->emitting) {
                    if ([] === $this->trailing) {
                        $listener = array_shift($this->completing);
                        $listener->onComplete($this->completion);

                        foreach ($this->completion->takeAppended() as $appended) {
                            $this->trailing[] = [$appended, $this->completing];
                        }

                        continue;
                    }

                    [$appended, $listeners] = array_shift($this->trailing);
                    $this->emitting = $this->emit($appended, $listeners);
                }

                // the delta an abandoned read stopped on was already delivered
                if ($resumed) {
                    $resumed = false;
                    $this->emitting->next();
                }

                $emitting = $this->emitting;

                while ($emitting->valid()) {
                    yield $emitting->current();

                    // another read finished the stream while this one was suspended
                    if ($emitting !== $this->emitting) {
                        return;
                    }

                    $emitting->next();
                }

                $this->emitting = null;
            } catch (\Throwable $e) {
                $this->completion->takeAppended();
                $this->emitting = null;
                $this->trailing = [];
                $this->failure ??= $e;
            }
        }

        $this->getMetadata()->merge($this->completion->getMetadata());

        $this->finished = true;

        // cleared after the listeners: they run inside this generator and must not resume it
        $this->consuming = false;

        if (null !== $failure = $this->failure) {
            $this->failure = null;

            throw $failure;
        }
    }

    /**
     * @param ListenerInterface[] $listeners
     *
     * @return \Generator<DeltaInterface>
     */
    private function emit(DeltaInterface $delta, array $listeners): \Generator
    {
        foreach ($this->dispatch($delta, $listeners) as $inner) {
            $this->assistantMessage->accumulate($inner);

            // clear across the yield: suspended, the generator can be resumed and an
            // abandoned stream drained; resuming it while the body runs is fatal
            $this->consuming = false;

            yield $inner;

            $this->consuming = true;
        }
    }

    /**
     * Runs a delta through the listeners; what one of them emits is seen by the ones after it only.
     *
     * @param ListenerInterface[] $listeners
     *
     * @return \Generator<DeltaInterface>
     */
    private function dispatch(DeltaInterface $delta, array $listeners): \Generator
    {
        $event = new DeltaEvent($this, $delta);
        $trailing = [];

        while ([] !== $listeners) {
            $listener = array_shift($listeners);
            $listener->onDelta($event);

            foreach ($event->takePrepended() as $prepended) {
                foreach ($this->dispatch($prepended, $listeners) as $inner) {
                    yield $inner;
                }
            }

            // a later listener sits closer to the delta, so its appended deltas come first
            foreach (array_reverse($event->takeAppended()) as $appended) {
                array_unshift($trailing, [$appended, $listeners]);
            }
        }

        $this->getMetadata()->merge($event->getMetadata());

        if (!$event->isDeltaSkipped()) {
            $emitted = $event->getDelta();

            foreach ($emitted instanceof DeltaInterface ? [$emitted] : $emitted as $inner) {
                yield $inner;
            }
        }

        foreach ($trailing as [$appended, $remaining]) {
            foreach ($this->dispatch($appended, $remaining) as $inner) {
                yield $inner;
            }
        }
    }
}
