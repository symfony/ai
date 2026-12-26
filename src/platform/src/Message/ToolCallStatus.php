<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Message;

/**
 * Where a tool call stands in the conversation: its state, see {@see \Symfony\AI\Platform\Result\ToolCallState}, together with its answer.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
enum ToolCallStatus: string
{
    /**
     * The model requested the tool call, and nobody answered it yet.
     */
    case Open = 'open';

    /**
     * The tool call is suspended and waits to be approved, rejected or fulfilled.
     */
    case AwaitingDecision = 'awaiting_decision';

    /**
     * The tool call is approved, rejected or fulfilled, and the next agent call answers it.
     */
    case Ready = 'ready';

    /**
     * The tool call was started, but its answer is missing, so the tool may or may not have run. It waits to be
     * rejected or fulfilled.
     */
    case Unfinished = 'unfinished';

    /**
     * A tool call message answers the tool call.
     */
    case Answered = 'answered';
}
