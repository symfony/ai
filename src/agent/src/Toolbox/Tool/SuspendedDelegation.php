<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Toolbox\Tool;

use Symfony\AI\Platform\Message\MessageBag;

/**
 * The outcome of a {@see Subagent} whose agent waits for a decision, so the call of the subagent waits as well.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @internal
 */
final class SuspendedDelegation
{
    public function __construct(
        private readonly MessageBag $messages,
        private readonly string $reason,
        private readonly string $refusal,
    ) {
    }

    public function getMessages(): MessageBag
    {
        return $this->messages;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    /**
     * What the model gets if the call of the subagent can't wait.
     */
    public function getRefusal(): string
    {
        return $this->refusal;
    }
}
