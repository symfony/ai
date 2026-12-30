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

use Symfony\AI\Agent\Execution\UpdateInterface;

/**
 * Executes the tool calls a model requested and returns their results in the same order.
 *
 * Turning the results into conversation messages is the caller's responsibility, so an executor only
 * decides how the calls are run (sequentially, concurrently, ...). Each call has to run through
 * {@see ToolExecution::execute()} in the current process, as the caller tracks there which calls were started.
 *
 * The returned generator yields {@see UpdateInterface} updates while the tool calls are executed and
 * returns the resulting {@see ToolResult} list.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
interface ToolExecutorInterface
{
    /**
     * @param ToolExecution[] $executions
     *
     * @return \Generator<int, UpdateInterface, mixed, ToolResult[]> one result per execution, in the same order as the given executions
     */
    public function execute(array $executions): \Generator;
}
