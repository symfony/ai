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
use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\UpdateInterface;

/**
 * Executes the requested tool calls concurrently using PHP Fibers for cooperative multitasking.
 *
 * All fibers are started before any result is collected, and a round-robin scheduler gives every
 * suspended fiber a turn in each pass. Tool implementations that yield via {@see \Fiber::suspend()}
 * (for example through the {@see SuspendableTrait}) can therefore interleave their setup work before
 * any blocking operation begins. This benefits I/O-bound tools, but note that PHP Fibers do not
 * provide OS-level parallelism within a single process.
 *
 * Results are returned in the same order as the given tool calls, regardless of the order in which
 * the fibers terminate.
 *
 * Tools can also wait through the Revolt event loop, which runs until they are done.
 *
 * In a fiber of the Revolt event loop, the tool calls run as concurrent callbacks of that loop instead. Tools have to
 * yield through the loop there, e.g. with the {@see SuspendableTrait}, a bare {@see \Fiber::suspend()} never resumes.
 *
 * Once the agent execution is canceled, suspended tools are not resumed anymore. A tool waiting for the event loop, or
 * running in a fiber of it, is left to the loop.
 *
 * @author Denis Zunke <denis.zunke@gmail.com>
 */
final class FiberToolExecutor implements ToolExecutorInterface
{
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

        $isCanceled = static fn (): bool => [] !== array_filter($executions, static fn (ToolExecution $execution): bool => $execution->isCanceled());

        if (EventLoopScheduler::inLoopFiber()) {
            return array_values(EventLoopScheduler::all(array_map(
                static fn (ToolExecution $execution): \Closure => $execution->execute(...),
                $executions,
            ), $isCanceled));
        }

        $fibers = [];
        $results = [];
        $errors = [];
        foreach ($executions as $index => $execution) {
            $fibers[$index] = new \Fiber(static function () use ($index, $execution, &$results, &$errors): void {
                try {
                    $results[$index] = $execution->execute();
                } catch (\Throwable $e) {
                    // the event loop would wrap an error of a fiber it resumed
                    $errors[$index] = $e;
                }
            });
            $fibers[$index]->start();
        }

        while ([] !== $fibers) {
            $resumed = false;
            $awaitsLoop = false;
            foreach ($fibers as $index => $fiber) {
                if ($fiber->isTerminated()) {
                    unset($fibers[$index]);
                } elseif ($isCanceled()) {
                    // without a reference, PHP unwinds the suspended tools, running their finally blocks
                    unset($fibers, $fiber);

                    throw new CancellationException();
                } elseif (EventLoopScheduler::awaitsLoop($fiber)) {
                    $awaitsLoop = true;
                } else {
                    $fiber->resume();
                    $resumed = true;
                }
            }

            if (!$awaitsLoop) {
                continue;
            }

            if ($resumed) {
                EventLoopScheduler::yield();
            } elseif (!EventLoopScheduler::wait($fibers, $isCanceled)) {
                foreach (array_keys($fibers) as $index) {
                    $errors[$index] = new RuntimeException(\sprintf('Tool "%s" waits for the event loop, but nothing is left on it that could resume the tool.', $executions[$index]->getToolCall()->getName()));
                }

                break;
            }
        }

        if ([] !== $errors) {
            ksort($errors);

            throw reset($errors);
        }

        ksort($results);

        return array_values($results);
    }
}
