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
interface CancellationInterface
{
    public function isRequested(): bool;

    /**
     * Calls the callback once the execution is canceled, or right away if it already is.
     *
     * @param \Closure(?string): void $callback receives the reason of the cancellation, not called anymore after the tool call ended
     */
    public function onRequest(\Closure $callback): void;
}
