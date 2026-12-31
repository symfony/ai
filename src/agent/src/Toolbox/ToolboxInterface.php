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

use Symfony\AI\Agent\Exception\CancellationException;
use Symfony\AI\Agent\Execution\CancellationInterface;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;
use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
interface ToolboxInterface
{
    /**
     * @return Tool[]
     */
    public function getTools(): array;

    /**
     * @param CancellationInterface|null $cancellation the cancellation of the agent execution the call belongs to
     *
     * @throws CancellationException           if the execution was canceled while the tool was running
     * @throws ToolExecutionExceptionInterface if the tool execution fails
     * @throws ToolNotFoundException           if the tool is not found
     */
    public function execute(ToolCall $toolCall, ?CancellationInterface $cancellation = null): ToolResult;
}
