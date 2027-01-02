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
use Symfony\AI\Agent\Exception\LogicException;
use Symfony\AI\Agent\Exception\MissingResultException;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;
use Symfony\AI\Platform\Exception\ErrorCodeAwareInterface;
use Symfony\AI\Platform\Exception\UnexpectedResultTypeException;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Metadata\Metadata;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\TypedResultTrait;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\TimeBasedUidInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A lazy agent execution that is also the {@see ResultInterface} it produces.
 *
 * Returned by {@see \Symfony\AI\Agent\AgentInterface::call()}, it can be consumed in three ways:
 *  - as a result:    $execution->getContent()                              (drives to completion, returns the answer)
 *  - as a process:   foreach ($execution as $update) { ... }               (observe every progress and result update)
 *  - with callbacks: $execution->onProgress(...)->onResult(...)->getResult()   (drives to completion, returns the result)
 *
 * Consuming drives the agent, including its side effects. The final result is cached, so reading it (via
 * getContent()/getResult()/getMetadata()) is idempotent; re-iterating a consumed execution throws — call the
 * agent again for a fresh execution.
 *
 * The typed accessors of {@see TypedResultTrait} narrow the result (asText(), asObject(), ...) or, with the
 * stream option, its deltas (asStream(), asTextStream(), asStreamedObject(), ...).
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class Execution implements ExecutionInterface
{
    use TypedResultTrait {
        asVectors as private;
        asReranking as private;
        as as private resultAs;
    }

    /**
     * @var list<callable(Progress): void>
     */
    private array $progressCallbacks = [];

    /**
     * @var list<callable(Result): void>
     */
    private array $resultCallbacks = [];

    private bool $consumed = false;

    private bool $canceled = false;

    private bool $finished = false;

    private ?ResultInterface $result = null;

    private ?Result $resultUpdate = null;

    private ?string $error = null;

    /**
     * @var list<string|Model>
     */
    private array $models = [];

    /**
     * @var non-empty-string|null
     */
    private ?string $errorCode = null;

    private readonly Metadata $metadata;

    private readonly Cancellation $cancellation;

    private readonly AbstractUid&TimeBasedUidInterface $id;

    /**
     * @param \Closure(): \Generator<int, UpdateInterface, mixed, void> $factory
     * @param bool                                                      $streamed   whether the answer is streamed, in which case getContent() yields the deltas
     * @param PendingInjections|null                                    $injections receives the messages given to {@see self::inject()}, null if the producer doesn't take any
     */
    public function __construct(
        private readonly \Closure $factory,
        private readonly bool $streamed = false,
        ?Cancellation $cancellation = null,
        private readonly ?PendingInjections $injections = null,
    ) {
        $this->metadata = new Metadata();
        $this->cancellation = $cancellation ?? new Cancellation();
        $this->id = Uuid::v7();
    }

    /**
     * Identifies this run, the conversation is identified by the id of its MessageBag.
     */
    public function getId(): AbstractUid&TimeBasedUidInterface
    {
        return $this->id;
    }

    /**
     * @return \Generator<int, UpdateInterface, mixed, void>
     */
    public function getIterator(): \Generator
    {
        yield from $this->consume();
    }

    public function getStatus(): ExecutionStatus
    {
        if ($this->canceled) {
            return ExecutionStatus::Cancelled;
        }

        if (null !== $this->error) {
            return ExecutionStatus::Failed;
        }

        if (null !== $this->result) {
            return [] === $this->getPendingToolCalls() ? ExecutionStatus::Completed : ExecutionStatus::WaitingForInput;
        }

        return $this->consumed ? ExecutionStatus::Running : ExecutionStatus::Pending;
    }

    /**
     * Whether tool calls of the model are unanswered, see {@see ExecutionStatus::WaitingForInput}.
     */
    public function isSuspended(): bool
    {
        return ExecutionStatus::WaitingForInput === $this->getStatus();
    }

    /**
     * The tool calls of the final result, left unanswered by the agent.
     *
     * @return list<ToolCall>
     */
    public function getPendingToolCalls(): array
    {
        $parts = $this->result instanceof MultiPartResult ? $this->result->getContent() : [$this->result];

        $toolCalls = [];
        foreach ($parts as $part) {
            if ($part instanceof ToolCallResult) {
                array_push($toolCalls, ...array_values($part->getContent()));
            }
        }

        return $toolCalls;
    }

    /**
     * The message of the error of a failed execution.
     */
    public function getError(): ?string
    {
        return $this->error;
    }

    public function getModels(): array
    {
        return $this->models;
    }

    /**
     * The machine readable code of the exception that failed the execution, when it implements {@see ErrorCodeAwareInterface}.
     * A {@see ToolExecutionExceptionInterface} without a code of its own is reported as "tool_execution_failed".
     *
     * @return non-empty-string|null
     */
    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    /**
     * @param callable(Progress): void $callback
     */
    public function onProgress(callable $callback): self
    {
        $this->progressCallbacks[] = $callback;

        return $this;
    }

    /**
     * @param callable(Result): void $callback
     */
    public function onResult(callable $callback): self
    {
        $this->resultCallbacks[] = $callback;

        return $this;
    }

    /**
     * Whether the answer is streamed, in which case getContent() yields the deltas.
     */
    public function isStreamed(): bool
    {
        return $this->streamed;
    }

    /**
     * Cancels the execution and its active HTTP response.
     */
    public function cancel(?string $reason = null): void
    {
        if ($this->canceled || $this->finished || null !== $this->result) {
            return;
        }

        $this->canceled = true;
        $this->cancellation->request($reason);
    }

    /**
     * Adds a message to the running execution, e.g. a correction the user typed while the agent is still working.
     *
     * The model receives it with its next request: after the tool calls of the current round, or
     * in an additional round after its answer. It is part of the conversation in {@see self::getMessages()}.
     *
     * @return bool false if the execution can't take the message anymore, start a new one with it instead
     */
    public function inject(string|UserMessage $message): bool
    {
        if (null === $this->injections || $this->canceled || $this->finished || null !== $this->result) {
            return false;
        }

        return $this->injections->add($message);
    }

    /**
     * Messages given to {@see self::inject()} that the model hasn't received, also after the execution ended.
     *
     * After a suspension, pass them to inject() of the execution that resumes the decided tool calls. Appending
     * them to the conversation instead skips the approved calls.
     *
     * @return list<UserMessage>
     */
    public function getPendingMessages(): array
    {
        return $this->injections?->getPending() ?? [];
    }

    /**
     * Drives the execution to completion and returns the final result.
     *
     * @throws CancellationException  when the execution was canceled
     * @throws MissingResultException when the agent finished without a result
     */
    public function getResult(): ResultInterface
    {
        if (null !== $this->result) {
            return $this->result;
        }

        if ($this->consumed && $this->canceled) {
            throw new CancellationException($this->cancellation->getReason(), $this->getSaveError());
        }

        foreach ($this->consume() as $update) {
            if ($update instanceof Result) {
                return $update->getResult();
            }
        }

        if ($this->canceled) {
            throw new CancellationException($this->cancellation->getReason(), $this->getSaveError());
        }

        throw new MissingResultException();
    }

    /**
     * Drives the execution to completion and returns the given messages followed by the new ones, ending with the answer.
     *
     * @throws LogicException when the agent doesn't provide the messages of its execution
     */
    public function getMessages(): MessageBag
    {
        $this->getResult();

        if (null === $messages = $this->resultUpdate?->getMessages()) {
            throw new LogicException('The agent did not provide the messages of its execution.');
        }

        return $messages;
    }

    public function getContent(): string|iterable|object|null
    {
        if ($this->streamed) {
            return $this->asStream();
        }

        return $this->getResult()->getContent();
    }

    public function getMetadata(): Metadata
    {
        if ($this->streamed) {
            // populated while the deltas are consumed, mirroring a StreamResult
            return $this->metadata;
        }

        return $this->getResult()->getMetadata();
    }

    public function getRawResult(): ?RawResultInterface
    {
        return $this->getResult()->getRawResult();
    }

    public function setRawResult(RawResultInterface $rawResult): void
    {
        $this->getResult()->setRawResult($rawResult);
    }

    /**
     * Yields the streamed deltas of the answer, driving the execution as they arrive.
     *
     * @return \Generator<int, DeltaInterface, mixed, void>
     *
     * @throws LogicException when the answer is not streamed
     */
    public function asStream(): \Generator
    {
        if (!$this->streamed) {
            throw new LogicException('The execution is not streamed, pass the "stream" option to the agent to stream its answer.');
        }

        foreach ($this->consume() as $update) {
            if ($update instanceof Progress && Progress::STAGE_DELTA === $update->getStage() && $update->getPayload() instanceof DeltaInterface) {
                yield $update->getPayload();
            }
        }
    }

    /**
     * @template T of ResultInterface
     *
     * @param class-string<T> $type
     *
     * @return T
     *
     * @throws LogicException when the answer is missing, since the execution waits for a decision on suspended tool calls
     */
    private function as(string $type): ResultInterface
    {
        try {
            return $this->resultAs($type);
        } catch (UnexpectedResultTypeException $exception) {
            $suspended = array_filter($this->getPendingToolCalls(), static fn (ToolCall $toolCall): bool => $toolCall->isSuspended() || $toolCall->isStarted());
            if ([] === $suspended) {
                throw $exception;
            }

            throw new LogicException(\sprintf('The execution waits for a decision on the tool calls "%s"; approve, reject or fulfill them and call the agent again for its answer.', implode('", "', \array_map(static fn (ToolCall $toolCall): string => $toolCall->getName(), $suspended))), previous: $exception);
        }
    }

    /**
     * Why the tool call round could not be saved, also when a delegated agent ran it.
     */
    private function getSaveError(): ?\Throwable
    {
        $delegate = $this->cancellation->getDelegate();

        return $this->cancellation->getSaveError() ?? ($delegate instanceof self ? $delegate->getSaveError() : null);
    }

    /**
     * Runs the agent and passes its updates through, keeping the final result and its metadata
     * and invoking the registered callbacks along the way, whichever way the execution is consumed.
     *
     * An execution runs the agent, including its side effects — consuming it
     * twice would silently run the agent twice.
     *
     * @return \Generator<int, UpdateInterface, mixed, void>
     */
    private function consume(): \Generator
    {
        if ($this->consumed) {
            throw new LogicException('The execution was already consumed. Call the agent again for a new execution.');
        }

        $this->consumed = true;

        if ($this->canceled) {
            $this->finished = true;

            return;
        }

        try {
            foreach (($this->factory)() as $update) {
                if ($this->canceled) {
                    break;
                }

                if ($update instanceof Result) {
                    // the final result carries the metadata aggregated over all rounds, e.g. token usage
                    $this->result = $update->getResult();
                    $this->resultUpdate = $update;
                    $this->metadata->merge($update->getResult()->getMetadata());

                    foreach ($this->resultCallbacks as $callback) {
                        $callback($update);
                    }
                }

                if ($update instanceof Progress) {
                    if (Progress::STAGE_MODEL_REQUEST === $update->getStage()) {
                        $model = $update->getPayload();
                        if (\is_string($model) || $model instanceof Model) {
                            $this->models[] = $model;
                        }
                    }

                    foreach ($this->progressCallbacks as $callback) {
                        $callback($update);
                    }
                }

                yield $update;

                // @phpstan-ignore if.alwaysFalse (cancellation can happen while the generator is suspended)
                if ($this->canceled) {
                    break;
                }
            }
        } catch (\Throwable $exception) {
            if (!$this->canceled) {
                $this->error = $exception->getMessage();
                $this->errorCode = match (true) {
                    $exception instanceof ErrorCodeAwareInterface => $exception->getErrorCode(),
                    // the toolbox passes these on unwrapped, so they don't get the code of the ToolExecutionException
                    $exception instanceof ToolExecutionExceptionInterface => 'tool_execution_failed',
                    default => null,
                };

                throw $exception;
            }
        } finally {
            $this->finished = true;

            if (!$this->canceled && null === $this->result) {
                if (null === $this->error) {
                    $missingResult = new MissingResultException();
                    $this->error = $missingResult->getMessage();
                    $this->errorCode = $missingResult->getErrorCode();
                }
            }
        }
    }
}
