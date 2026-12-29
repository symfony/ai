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

use Symfony\AI\Platform\Result\ToolCall;

/**
 * A requested tool call, ready to be executed by a {@see ToolExecutorInterface}.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolExecution
{
    /**
     * @param \Closure(ToolCall): ToolResult $executor
     */
    public function __construct(
        private readonly ToolCall $toolCall,
        private readonly \Closure $executor,
    ) {
    }

    public function getToolCall(): ToolCall
    {
        return $this->toolCall;
    }

    public function execute(): ToolResult
    {
        return ($this->executor)($this->toolCall);
    }
}
