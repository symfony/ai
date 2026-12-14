<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform;

use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Tracks the agent and tool calls in progress, so the traceable decorators can attribute their calls to them.
 *
 * @author Stiven Llupa <stiven.llupa@gmail.com>
 *
 * @internal
 *
 * @phpstan-type Caller array{agent: string, call: int, instance?: object}|array{tool_call: ToolCall}
 */
final class CallerStack implements ResetInterface
{
    /**
     * Callers per fiber, the code outside of fibers is represented by the stack itself.
     *
     * @var \WeakMap<object, list<Caller>>
     */
    private \WeakMap $callers;

    public function __construct()
    {
        $this->callers = new \WeakMap();
    }

    /**
     * @template T
     *
     * @param Caller        $caller
     * @param \Closure(): T $callback
     *
     * @return T
     */
    public function within(array $caller, \Closure $callback): mixed
    {
        // Keep writing to the map the callback started with, as reset() may swap it
        $callers = $this->callers;
        $previous = $callers[\Fiber::getCurrent() ?? $this] ?? null;
        $callers[\Fiber::getCurrent() ?? $this] = [...$this->getCallers(), $caller];

        try {
            return $callback();
        } finally {
            // Looked up again, as a suspended fiber referencing itself would never be destroyed
            if (null === $previous) {
                unset($callers[\Fiber::getCurrent() ?? $this]);
            } else {
                $callers[\Fiber::getCurrent() ?? $this] = $previous;
            }
        }
    }

    /**
     * @return list<Caller>
     */
    public function getCallers(): array
    {
        $fiber = \Fiber::getCurrent();

        if (null === $fiber || isset($this->callers[$fiber])) {
            return $this->callers[$fiber ?? $this] ?? [];
        }

        // The backtrace of a fiber continues with the code that started or resumed it
        foreach (debug_backtrace(\DEBUG_BACKTRACE_PROVIDE_OBJECT | \DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $object = $frame['object'] ?? null;
            if ($object instanceof \Fiber && isset($this->callers[$object])) {
                return $this->callers[$object];
            }
        }

        return $this->callers[$this] ?? [];
    }

    public function reset(): void
    {
        $this->callers = new \WeakMap();
    }
}
