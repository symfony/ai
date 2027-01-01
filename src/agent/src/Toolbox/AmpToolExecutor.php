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

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Future;
use Revolt\EventLoop;
use Symfony\AI\Agent\Exception\CancellationException;
use Symfony\AI\Agent\Exception\LogicException;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\UpdateInterface;

use function Amp\async;
use function Amp\Future\awaitAll;

/**
 * Executes tool calls concurrently using Amp and the Revolt event loop.
 *
 * Once the agent execution is canceled, the unfinished tool calls are left to the event loop.
 *
 * @author Illia Vasylevskyi <ineersa@gmail.com>
 */
final class AmpToolExecutor implements ToolExecutorInterface
{
    public function __construct()
    {
        if (!class_exists(Future::class)) {
            throw new LogicException('For using the Amp tool executor, the amphp/amp package is required. Try running "composer require amphp/amp:^3".');
        }
    }

    /**
     * @param ToolExecution[] $executions
     *
     * @return \Generator<int, UpdateInterface, mixed, ToolResult[]>
     */
    public function execute(array $executions): \Generator
    {
        foreach ($executions as $execution) {
            $toolCall = $execution->getToolCall();
            yield new Progress(Progress::STAGE_TOOL_CALL, \sprintf('Executing tool "%s".', $toolCall->getName()), $toolCall);
        }

        $futures = [];
        foreach ($executions as $execution) {
            $futures[] = async($execution->execute(...));
        }

        $deferredCancellation = new DeferredCancellation();
        $timer = EventLoopScheduler::onCancel(
            static fn (): bool => [] !== array_filter($executions, static fn (ToolExecution $execution): bool => $execution->isCanceled()),
            static fn () => $deferredCancellation->cancel(),
        );

        try {
            [$errors, $results] = awaitAll($futures, $deferredCancellation->getCancellation());
        } catch (CancelledException) {
            foreach ($futures as $future) {
                $future->ignore();
            }

            throw new CancellationException();
        } finally {
            EventLoop::cancel($timer);
        }

        if ([] !== $errors) {
            throw $errors[array_key_first($errors)];
        }

        ksort($results);

        return array_values($results);
    }
}
