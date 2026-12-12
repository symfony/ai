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

use Symfony\Contracts\Service\ResetInterface;

/**
 * Tracks the agent calls in progress, so the traceable decorators can attribute their calls to them.
 *
 * @author Stiven Llupa <stiven.llupa@gmail.com>
 *
 * @internal
 *
 * @phpstan-type Caller array{agent: string, call: int}
 */
final class CallerStack implements ResetInterface
{
    /**
     * @var list<Caller>
     */
    private array $callers = [];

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
        $this->callers[] = $caller;

        try {
            return $callback();
        } finally {
            array_pop($this->callers);
        }
    }

    /**
     * @return list<Caller>
     */
    public function getCallers(): array
    {
        return $this->callers;
    }

    public function reset(): void
    {
        $this->callers = [];
    }
}
