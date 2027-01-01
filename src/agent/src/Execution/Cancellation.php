<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Execution;

use Symfony\AI\Agent\Exception\CancellationException;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @internal
 */
final class Cancellation
{
    private bool $requested = false;

    private ?string $reason = null;

    /**
     * @var (\Closure(?string): void)|null
     */
    private ?\Closure $onCancel = null;

    /**
     * @var array<int, ToolCallCancellation> the running tool calls, keyed by object id
     */
    private array $toolCalls = [];

    private ?ExecutionInterface $delegate = null;

    private ?\Throwable $saveError = null;

    public function request(?string $reason = null): void
    {
        if ($this->requested) {
            return;
        }

        $this->requested = true;
        $this->reason = $reason;

        if (null !== $this->onCancel) {
            ($this->onCancel)($reason);
        }

        $error = null;
        foreach ($this->toolCalls as $toolCall) {
            try {
                $toolCall->request($reason);
            } catch (\Throwable $e) {
                $error ??= $e;
            }
        }

        if (null !== $error) {
            throw $error;
        }
    }

    /**
     * @template T
     *
     * @param \Closure(ToolCallCancellation): T $call
     *
     * @return T
     */
    public function duringToolCall(\Closure $call): mixed
    {
        $toolCall = new ToolCallCancellation();
        $this->toolCalls[spl_object_id($toolCall)] = $toolCall;

        try {
            return $call($toolCall);
        } catch (CancellationException $exception) {
            // set if a canceled subagent could not save its round
            $this->saveError ??= $exception->getPrevious();

            throw $exception;
        } finally {
            unset($this->toolCalls[spl_object_id($toolCall)]);
        }
    }

    public function activate(RawResultInterface $result): void
    {
        $this->watch(static function () use ($result): void {
            // Read on cancellation, as a failover replaces the response
            $response = $result->getObject();

            if ($response instanceof ResponseInterface) {
                $response->cancel();
            }
        });
    }

    /**
     * Forwards a cancellation request to the execution of a delegated agent.
     */
    public function forward(ExecutionInterface $execution): ExecutionInterface
    {
        $this->delegate = $execution;
        $this->watch($execution->cancel(...));

        return $execution;
    }

    public function deactivate(): void
    {
        $this->onCancel = null;
    }

    public function isRequested(): bool
    {
        return $this->requested;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function getDelegate(): ?ExecutionInterface
    {
        return $this->delegate;
    }

    public function setSaveError(\Throwable $error): void
    {
        $this->saveError = $error;
    }

    public function getSaveError(): ?\Throwable
    {
        return $this->saveError;
    }

    /**
     * @param \Closure(?string): void $onCancel
     */
    private function watch(\Closure $onCancel): void
    {
        $this->onCancel = $onCancel;

        if ($this->requested) {
            $onCancel($this->reason);
        }
    }
}
