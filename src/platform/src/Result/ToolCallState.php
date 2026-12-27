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

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
enum ToolCallState: string
{
    /**
     * The model requested the tool call, and the agent executes it.
     */
    case Requested = 'requested';

    /**
     * The agent holds the tool call back until it gets approved, rejected or fulfilled, for example by a user.
     */
    case Suspended = 'suspended';

    /**
     * The suspended tool call got approved. The next agent call starts it, then executes it.
     */
    case Approved = 'approved';

    /**
     * The agent started the approved tool call. Without an answer, it waits to be rejected or fulfilled.
     */
    case Started = 'started';

    /**
     * The tool call got rejected. The agent answers it with the reason and doesn't execute it.
     */
    case Rejected = 'rejected';

    /**
     * The suspended tool call got its answer from the caller, for example from a user or a frontend. The agent
     * doesn't execute it.
     */
    case Fulfilled = 'fulfilled';
}
