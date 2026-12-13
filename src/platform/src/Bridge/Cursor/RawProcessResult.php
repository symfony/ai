<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor;

use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Reads the newline-delimited JSON events printed by the CLI.
 *
 * @author Gumbraise
 */
final class RawProcessResult implements RawResultInterface
{
    public function __construct(
        private readonly Process $process,
    ) {
    }

    /**
     * Waits for the CLI to finish and returns its "result" event.
     */
    public function getData(): array
    {
        try {
            $this->process->wait();
        } catch (ProcessTimedOutException $e) {
            throw new RuntimeException($e->getMessage(), previous: $e);
        }

        $this->assertSuccessful();

        $result = [];
        foreach (explode("\n", $this->process->getOutput()) as $line) {
            $event = json_decode($line, true);

            if (\is_array($event) && 'result' === ($event['type'] ?? null)) {
                $result = $event;
            }
        }

        return $result;
    }

    public function getDataStream(): \Generator
    {
        $buffer = '';

        do {
            try {
                $this->process->checkTimeout();
            } catch (ProcessTimedOutException $e) {
                throw new RuntimeException($e->getMessage(), previous: $e);
            }

            // Checked before reading, so that the last read happens after the process ended.
            $running = $this->process->isRunning();
            $buffer .= $this->process->getIncrementalOutput();

            $lines = explode("\n", $buffer);
            $buffer = $running ? array_pop($lines) : '';

            foreach ($lines as $line) {
                if (\is_array($event = json_decode($line, true))) {
                    yield $event;
                }
            }

            if ($running) {
                usleep(10_000);
            }
        } while ($running);

        $this->assertSuccessful();
    }

    public function getObject(): Process
    {
        return $this->process;
    }

    private function assertSuccessful(): void
    {
        if ($this->process->isSuccessful()) {
            return;
        }

        $reason = trim($this->process->getErrorOutput()) ?: \sprintf('exit code %d', $this->process->getExitCode() ?? -1);
        $message = \sprintf('Cursor CLI process failed: "%s"', $reason);

        if (str_starts_with($reason, 'Cannot use this model')) {
            throw new ModelNotFoundException($message);
        }

        throw new RuntimeException($message);
    }
}
