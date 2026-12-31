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
 * The cancellation as seen by a single tool call, so its callbacks end with the call.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @internal
 */
final class ToolCallCancellation implements CancellationInterface
{
    /**
     * @var list<\Closure(?string): void>
     */
    private array $callbacks = [];

    public function __construct(
        private readonly Cancellation $cancellation,
    ) {
    }

    public function isRequested(): bool
    {
        return $this->cancellation->isRequested();
    }

    public function onRequest(\Closure $callback): void
    {
        if ($this->isRequested()) {
            $callback($this->cancellation->getReason());

            return;
        }

        $this->callbacks[] = $callback;
    }

    public function notify(): void
    {
        foreach ($this->callbacks as $callback) {
            $callback($this->cancellation->getReason());
        }
    }
}
