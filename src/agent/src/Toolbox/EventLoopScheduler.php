<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Toolbox;

use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;
use Symfony\AI\Agent\Exception\CancellationException;

/**
 * Cooperative scheduling on the Revolt event loop, whose fibers must only be suspended and resumed through it.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @internal
 */
final class EventLoopScheduler
{
    /**
     * @var array<string, array{\Fiber<mixed, mixed, mixed, mixed>|null, array<\Fiber<mixed, mixed, mixed, mixed>>}> waiting and awaited fibers by timer
     */
    private static array $waits = [];

    /**
     * Whether the current code runs in a fiber of the Revolt event loop, e.g. inside \Amp\async().
     */
    public static function inLoopFiber(): bool
    {
        if (null === $fiber = \Fiber::getCurrent()) {
            return false;
        }

        if (!class_exists(EventLoop::class)) {
            return false;
        }

        // EventLoop::getDriver()->isRunning() stays true once anything awaited the loop, even in foreign fibers
        $callable = (new \ReflectionFiber($fiber))->getCallable();
        if (!$callable instanceof \Closure) {
            return false;
        }

        $scope = (new \ReflectionFunction($callable))->getClosureScopeClass()?->getName() ?? '';

        return str_starts_with($scope, 'Revolt\\EventLoop\\');
    }

    /**
     * Whether the given suspended fiber waits for the event loop, which is then the only one allowed to resume it.
     *
     * @param \Fiber<mixed, mixed, mixed, mixed> $fiber
     */
    public static function awaitsLoop(\Fiber $fiber): bool
    {
        if (!interface_exists(Suspension::class)) {
            return false;
        }

        // the first frame is \Fiber::suspend(), the second one called it
        $caller = (new \ReflectionFiber($fiber))->getTrace(\DEBUG_BACKTRACE_IGNORE_ARGS)[1]['class'] ?? null;

        return null !== $caller && is_a($caller, Suspension::class, true);
    }

    /**
     * Runs the event loop, also outside of its fibers, until one of the given fibers no longer waits for it or the wait
     * is canceled.
     *
     * @param array<\Fiber<mixed, mixed, mixed, mixed>> $fibers
     * @param (\Closure(): bool)|null                   $isCanceled
     *
     * @return bool false if nothing is left on the event loop that could resume the fibers
     */
    public static function wait(array $fibers, ?\Closure $isCanceled = null): bool
    {
        $suspension = EventLoop::getSuspension();
        // the loop does not tell when a fiber it resumed calls \Fiber::suspend() itself, so this has to poll
        $timer = EventLoop::repeat(0.001, static function (string $timer) use ($suspension, $isCanceled): void {
            $released = self::isAnyReleased(self::$waits[$timer][1]) || (null !== $isCanceled && $isCanceled());
            if ($released || self::isDeadlocked($timer)) {
                EventLoop::cancel($timer);
                $suspension->resume($released);
            }
        });
        self::$waits[$timer] = [\Fiber::getCurrent(), $fibers];

        try {
            return $suspension->suspend();
        } finally {
            EventLoop::cancel($timer);
            unset(self::$waits[$timer]);
        }
    }

    /**
     * Gives every other callback queued on the event loop a turn before continuing.
     */
    public static function yield(): void
    {
        $suspension = EventLoop::getSuspension();
        // a queued microtask would run before any timer or stream, so a polling tool would block them
        EventLoop::defer(static fn () => $suspension->resume());
        $suspension->suspend();
    }

    /**
     * Runs the given closures concurrently on the event loop and waits for all of them.
     *
     * Each closure runs in its own fiber, so a closure awaiting I/O lets the others make progress.
     * Results keep the keys of the given closures. If closures fail, the error of the first one in
     * order is thrown once all of them finished. After a cancellation, the unfinished ones are left to the loop.
     *
     * @template TKey of array-key
     * @template TResult
     *
     * @param array<TKey, \Closure(): TResult> $closures
     * @param (\Closure(): bool)|null          $isCanceled
     *
     * @return array<TKey, TResult>
     *
     * @throws CancellationException when canceled before all closures finished
     */
    public static function all(array $closures, ?\Closure $isCanceled = null): array
    {
        if ([] === $closures) {
            return [];
        }

        $suspension = EventLoop::getSuspension();
        $pending = \count($closures);
        $results = [];
        $errors = [];
        /** @var bool $canceled set by the timer while suspended */
        $canceled = false;

        foreach ($closures as $key => $closure) {
            EventLoop::queue(static function () use ($key, $closure, $suspension, &$pending, &$results, &$errors, &$canceled): void {
                try {
                    $results[$key] = $closure();
                } catch (\Throwable $e) {
                    $errors[$key] = $e;
                }

                if (0 === --$pending && !$canceled) {
                    $suspension->resume();
                }
            });
        }

        $timer = null === $isCanceled ? null : self::onCancel($isCanceled, static function () use ($suspension, &$pending, &$canceled): void {
            if (0 !== $pending) {
                $canceled = true;
                $suspension->resume();
            }
        });

        try {
            $suspension->suspend();
        } finally {
            if (null !== $timer) {
                EventLoop::cancel($timer);
            }
        }

        if ($canceled) {
            throw new CancellationException();
        }

        foreach (array_keys($closures) as $key) {
            if (isset($errors[$key])) {
                throw $errors[$key];
            }
        }

        $ordered = [];
        foreach (array_keys($closures) as $key) {
            $ordered[$key] = $results[$key];
        }

        return $ordered;
    }

    /**
     * Calls the given callback once canceled, without keeping the event loop running for it.
     *
     * @param \Closure(): bool $isCanceled
     * @param \Closure(): void $callback
     *
     * @return string the identifier to cancel with {@see EventLoop::cancel()}
     */
    public static function onCancel(\Closure $isCanceled, \Closure $callback): string
    {
        return EventLoop::unreference(EventLoop::repeat(0.01, static function (string $timer) use ($isCanceled, $callback): void {
            if ($isCanceled()) {
                EventLoop::cancel($timer);
                $callback();
            }
        }));
    }

    /**
     * @param array<\Fiber<mixed, mixed, mixed, mixed>> $fibers
     */
    private static function isAnyReleased(array $fibers): bool
    {
        foreach ($fibers as $fiber) {
            if ($fiber->isTerminated() || !self::awaitsLoop($fiber)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Must be called in a timer callback, as only then no microtask is pending.
     */
    private static function isDeadlocked(string $timer): bool
    {
        foreach (EventLoop::getIdentifiers() as $id) {
            if ($id === $timer || !EventLoop::isEnabled($id) || !EventLoop::isReferenced($id)) {
                continue;
            }

            if (!isset(self::$waits[$id])) {
                return false;
            }

            [$waiting, $awaited] = self::$waits[$id];
            // a nested wait reports the deadlock itself
            if (\in_array($waiting, self::$waits[$timer][1], true) || self::isAnyReleased($awaited)) {
                return false;
            }
        }

        return true;
    }
}
