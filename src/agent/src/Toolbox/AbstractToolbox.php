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

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Exception\CancellationException;
use Symfony\AI\Agent\Execution\CancellationInterface;
use Symfony\AI\Agent\Toolbox\Event\ToolExecutionFailed;
use Symfony\AI\Agent\Toolbox\Event\ToolExecutionStarting;
use Symfony\AI\Agent\Toolbox\Event\ToolExecutionSucceeded;
use Symfony\AI\Agent\Toolbox\Exception\ToolErrorException;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionException;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;
use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\Tool\SuspendedDelegation;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * What executing a tool call shares across toolboxes: looking the tool up, the tool call events
 * and the error handling. Subclasses only say how a call turns into a value.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
abstract class AbstractToolbox implements ToolboxInterface
{
    public function __construct(
        protected readonly LoggerInterface $logger = new NullLogger(),
        protected readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {
    }

    final public function execute(ToolCall $toolCall, ?CancellationInterface $cancellation = null): ToolResult
    {
        $metadata = $this->getMetadata($toolCall);

        $event = new ToolExecutionStarting($toolCall, $metadata);
        $this->eventDispatcher?->dispatch($event);

        if ($event->isDenied()) {
            $this->logger->debug(\sprintf('Tool "%s" denied: %s', $toolCall->getName(), $event->getDenialReason()));

            return new ToolResult($toolCall, $event->getDenialReason() ?? 'Tool execution denied.', isError: true);
        }

        if ($event->hasResult()) {
            return $event->getResult();
        }

        $tool = $this->getExecutable($metadata);
        $arguments = [];

        try {
            $this->logger->debug(\sprintf('Executing tool "%s".', $toolCall->getName()), $toolCall->getArguments());

            $arguments = $this->resolveArguments($tool, $metadata, $toolCall);
            $sourceCollection = null;
            foreach ($arguments as $argument) {
                if ($argument instanceof SourceCollection) {
                    $sourceCollection = $argument;
                    break;
                }
            }

            $result = new ToolResult(
                $toolCall,
                $this->invoke($tool, $metadata, $arguments, $cancellation),
                $sourceCollection,
            );

            $delegation = $result->getResult();
            // a call without id can't be decided later
            if ($delegation instanceof SuspendedDelegation && '' === $toolCall->getId()) {
                throw new ToolErrorException($delegation->getRefusal());
            }

            // the call of a suspended subagent is not finished yet
            if (!$delegation instanceof SuspendedDelegation) {
                $this->eventDispatcher?->dispatch(new ToolExecutionSucceeded($toolCall, $tool, $metadata, $arguments, $result));
            }
        } catch (ToolExecutionExceptionInterface $e) {
            $this->logger->warning(\sprintf('Failed to execute tool "%s".', $toolCall->getName()), ['exception' => $e]);
            $this->eventDispatcher?->dispatch(new ToolExecutionFailed($toolCall, $tool, $metadata, $arguments, $e));
            throw $e;
        } catch (\Throwable $e) {
            if ($e instanceof CancellationException && $cancellation?->isRequested()) {
                $this->eventDispatcher?->dispatch(new ToolExecutionFailed($toolCall, $tool, $metadata, $arguments, $e));
                throw $e;
            }

            $this->logger->warning(\sprintf('Failed to execute tool "%s".', $toolCall->getName()), ['exception' => $e]);
            $this->eventDispatcher?->dispatch(new ToolExecutionFailed($toolCall, $tool, $metadata, $arguments, $e));
            throw ToolExecutionException::executionFailed($toolCall, $e);
        }

        return $result;
    }

    /**
     * The object executing the call, as reported to the tool call events.
     */
    abstract protected function getExecutable(Tool $metadata): object;

    /**
     * @return array<string, mixed>
     */
    abstract protected function resolveArguments(object $tool, Tool $metadata, ToolCall $toolCall): array;

    /**
     * @param array<string, mixed> $arguments
     */
    abstract protected function invoke(object $tool, Tool $metadata, array $arguments, ?CancellationInterface $cancellation = null): mixed;

    final protected function getMetadata(ToolCall $toolCall): Tool
    {
        foreach ($this->getTools() as $metadata) {
            if ($metadata->getName() === $toolCall->getName()) {
                return $metadata;
            }
        }

        throw ToolNotFoundException::notFoundForToolCall($toolCall);
    }
}
