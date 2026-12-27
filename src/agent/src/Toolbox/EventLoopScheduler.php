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
     * order is thrown once all of them finished.
     *
     * @template TKey of array-key
     * @template TResult
     *
     * @param array<TKey, \Closure(): TResult> $closures
     *
     * @return array<TKey, TResult>
     */
    public static function all(array $closures): array
    {
        if ([] === $closures) {
            return [];
        }

        $suspension = EventLoop::getSuspension();
        $pending = \count($closures);
        $results = [];
        $errors = [];

        foreach ($closures as $key => $closure) {
            EventLoop::queue(static function () use ($key, $closure, $suspension, &$pending, &$results, &$errors): void {
                try {
                    $results[$key] = $closure();
                } catch (\Throwable $e) {
                    $errors[$key] = $e;
                }

                if (0 === --$pending) {
                    $suspension->resume();
                }
            });
        }

        $suspension->suspend();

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
}
