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

/**
 * Tells a tool call that the agent execution it belongs to was canceled.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolCallCancellation
{
    private bool $requested = false;

    private ?string $reason = null;

    /**
     * @var list<\Closure(?string): void>
     */
    private array $callbacks = [];

    public function isRequested(): bool
    {
        return $this->requested;
    }

    /**
     * Calls the callback once the execution is canceled, or right away if it already is.
     *
     * @param \Closure(?string): void $callback receives the reason of the cancellation, not called anymore after the tool call ended
     */
    public function onRequest(\Closure $callback): void
    {
        if ($this->requested) {
            $callback($this->reason);

            return;
        }

        $this->callbacks[] = $callback;
    }

    /**
     * @internal
     *
     * @throws \Throwable the first error of the callbacks, once all of them were called
     */
    public function request(?string $reason = null): void
    {
        $this->requested = true;
        $this->reason = $reason;

        $error = null;
        foreach ($this->callbacks as $callback) {
            try {
                $callback($reason);
            } catch (\Throwable $e) {
                $error ??= $e;
            }
        }

        if (null !== $error) {
            throw $error;
        }
    }
}
