<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Toolbox\Tool;

use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Exception\LogicException;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Toolbox\Exception\ToolErrorException;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesInterface;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesTrait;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallStatus;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class Subagent implements HasSourcesInterface
{
    use HasSourcesTrait;

    public function __construct(
        private readonly AgentInterface $agent,
    ) {
    }

    /**
     * @param string $message the message to pass to the subagent
     *
     * @throws ToolErrorException if the agent suspended tool calls, which only an agent calling this tool can wait for
     */
    public function __invoke(string $message): string
    {
        $answer = $this->run($message);

        if ($answer instanceof SuspendedDelegation) {
            throw new ToolErrorException($answer->getRefusal());
        }

        return $answer;
    }

    /**
     * @param MessageBag|null $delegation the conversation to continue instead of starting a new one with the message
     *
     * @internal
     */
    public function run(string $message, ?MessageBag $delegation = null): string|SuspendedDelegation
    {
        $execution = $this->agent->call($delegation ?? $message);
        $result = $execution->getResult();

        if ($execution->isSuspended()) {
            return $this->suspend($execution);
        }

        \assert($result instanceof TextResult || $result instanceof MultiPartResult);

        foreach ($result->getMetadata()->get('sources', []) as $source) {
            $this->addSource($source);
        }

        return $result instanceof MultiPartResult ? $result->asText() : $result->getContent();
    }

    private function suspend(ExecutionInterface $execution): SuspendedDelegation
    {
        $names = implode('", "', array_map(static fn (ToolCall $toolCall): string => $toolCall->getName(), $execution->getPendingToolCalls()));
        $refusal = \sprintf('The agent "%s" suspended its calls of "%s", which cannot be approved when it runs as a tool.', $this->agent->getName(), $names);

        try {
            $messages = $execution->getMessages();
        } catch (LogicException) {
            $messages = null;
        }

        // without the suspended calls in its messages, the agent could not continue after a decision
        if (null === $messages || [] === $messages->getToolCalls(ToolCallStatus::AwaitingDecision, ToolCallStatus::Unfinished)) {
            throw new ToolErrorException($refusal);
        }

        return new SuspendedDelegation($messages, \sprintf('The agent "%s" waits for a decision on its calls of "%s".', $this->agent->getName(), $names), $refusal);
    }
}
