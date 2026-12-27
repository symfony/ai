<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Toolbox\Approval;

use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Decides whether a tool call needs approval before it gets executed.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
interface ApprovalPolicyInterface
{
    /**
     * @param Tool|null $tool null if no registered tool has the name of the call
     */
    public function needsApproval(ToolCall $toolCall, ?Tool $tool): bool;
}
