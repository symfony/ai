<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\MultiAgent;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Exception\ExceptionInterface;
use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Agent\Exception\LogicException;
use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Execution\Cancellation;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Execution\PendingInjections;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result as ResultUpdate;
use Symfony\AI\Agent\InputNormalizer;
use Symfony\AI\Agent\MultiAgent\Handoff\Decision;
use Symfony\AI\Platform\Exception\InvalidArgumentException as PlatformInvalidArgumentException;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\ToolCallState;

/**
 * A multi-agent system that coordinates multiple specialized agents.
 *
 * This agent acts as a central orchestrator, delegating tasks to specialized agents
 * based on handoff rules and managing the conversation flow between agents.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class MultiAgent implements AgentInterface
{
    /**
     * The input was routed to another agent; the payload is the {@see Decision}.
     */
    public const STAGE_HANDOFF = 'handoff';

    /**
     * @param AgentInterface   $orchestrator Agent responsible for analyzing requests and selecting appropriate handoffs
     * @param Handoff[]        $handoffs     Handoff definitions for agent routing
     * @param AgentInterface   $fallback     Fallback agent when no handoff conditions match
     * @param non-empty-string $name         Name of the multi-agent
     * @param LoggerInterface  $logger       Logger for debugging handoff decisions
     */
    public function __construct(
        private AgentInterface $orchestrator,
        private array $handoffs,
        private AgentInterface $fallback,
        private string $name = 'multi-agent',
        private LoggerInterface $logger = new NullLogger(),
    ) {
        if ([] === $handoffs) {
            throw new InvalidArgumentException('MultiAgent requires at least 1 handoff.');
        }
    }

    /**
     * @return non-empty-string
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @throws ExceptionInterface When the agent encounters an error during orchestration or handoffs
     */
    public function call(string|MessageBag|UserMessage $input, array $options = []): ExecutionInterface
    {
        $cancellation = new Cancellation();
        $injections = new PendingInjections();

        return new Execution(function () use ($input, $options, $cancellation, $injections): \Generator {
            $messages = InputNormalizer::toMessageBag($input);
            $decided = array_values(array_filter($messages->getOpenToolCalls(), static fn (ToolCall $toolCall): bool => ToolCallState::Requested !== $toolCall->getState()));
            if ([] !== $decided) {
                throw $this->cannotSuspend($decided);
            }

            try {
                $userMessage = $messages->latestAs(Role::User);
            } catch (PlatformInvalidArgumentException $exception) {
                throw new RuntimeException('No user message found in conversation.', previous: $exception);
            }
            $userText = $userMessage->asText();
            $this->logger->debug('MultiAgent: Processing user message', ['user_text' => $userText]);

            $this->logger->debug('MultiAgent: Available agents for routing', ['agents' => array_map(static fn ($handoff) => [
                'to' => $handoff->getTo()->getName(),
                'when' => $handoff->getWhen(),
            ], $this->handoffs)]);

            $agentSelectionPrompt = $this->buildAgentSelectionPrompt($userText);

            // the selection round is internal machinery: its deltas spell out the Decision, not the answer
            $selection = yield from $this->delegate(
                $this->orchestrator,
                new MessageBag(Message::ofUser($agentSelectionPrompt)),
                array_merge($options, ['response_format' => Decision::class]),
                $cancellation,
            );

            if (null === $selection) {
                return;
            }

            $decision = $this->extractDecision($selection->getResult());

            if (null === $decision) {
                $this->logger->debug('MultiAgent: Failed to get decision, falling back to orchestrator');

                yield from $this->answerWith($this->orchestrator, $messages, $messages, $options, $cancellation, $injections);

                return;
            }

            $this->logger->debug('MultiAgent: Agent selection completed', [
                'selected_agent' => $decision->getAgentName(),
                'reasoning' => $decision->getReasoning(),
            ]);

            if (!$decision->hasAgent()) {
                $this->logger->debug('MultiAgent: Using fallback agent', ['reason' => 'no_agent_selected']);

                yield new Progress(self::STAGE_HANDOFF, \sprintf('Routing to fallback agent "%s".', $this->fallback->getName()), $decision);

                yield from $this->answerWith($this->fallback, $messages, $messages, $options, $cancellation, $injections);

                return;
            }

            // Find the target agent by name
            $targetAgent = null;
            foreach ($this->handoffs as $handoff) {
                if ($handoff->getTo()->getName() === $decision->getAgentName()) {
                    $targetAgent = $handoff->getTo();
                    break;
                }
            }

            if (!$targetAgent) {
                $this->logger->debug('MultiAgent: Target agent not found, using fallback agent', [
                    'requested_agent' => $decision->getAgentName(),
                    'reason' => 'agent_not_found',
                ]);

                yield new Progress(self::STAGE_HANDOFF, \sprintf('Routing to fallback agent "%s".', $this->fallback->getName()), $decision);

                yield from $this->answerWith($this->fallback, $messages, $messages, $options, $cancellation, $injections);

                return;
            }

            $this->logger->debug('MultiAgent: Delegating to agent', ['agent_name' => $decision->getAgentName()]);

            yield new Progress(self::STAGE_HANDOFF, \sprintf('Routing to agent "%s".', $targetAgent->getName()), $decision);

            // Call the selected agent with the original user question
            yield from $this->answerWith($targetAgent, new MessageBag($userMessage), $messages, $options, $cancellation, $injections);
        }, cancellation: $cancellation, injections: $injections);
    }

    /**
     * @param list<ToolCall> $toolCalls
     */
    private function cannotSuspend(array $toolCalls): LogicException
    {
        $names = array_map(static fn (ToolCall $toolCall): string => $toolCall->getName(), $toolCalls);

        return new LogicException(\sprintf('The multi agent "%s" cannot suspend or resume the tool calls of "%s", call the agent that suspended them directly instead.', $this->name, implode('", "', $names)));
    }

    /**
     * Runs a delegated agent and yields its result, unless the execution was canceled.
     *
     * @param array<string, mixed> $options
     *
     * @return \Generator<int, Progress|ResultUpdate, mixed, void>
     */
    private function answerWith(AgentInterface $agent, MessageBag $messages, MessageBag $input, array $options, Cancellation $cancellation, PendingInjections $injections): \Generator
    {
        $update = yield from $this->delegate($agent, $messages, $options, $cancellation, $injections);

        if (null === $update) {
            return;
        }

        // routing runs again on every call, so the agent that suspended would not get the decision
        $result = $update->getResult();
        $toolCalls = [];
        foreach ($result instanceof MultiPartResult ? $result->getContent() : [$result] as $part) {
            if ($part instanceof ToolCallResult) {
                array_push($toolCalls, ...array_filter($part->getContent(), static fn (ToolCall $toolCall): bool => $toolCall->isSuspended() || $toolCall->isStarted()));
            }
        }

        // tool calls of an agent without toolbox pass through, the caller answers them
        if ([] !== $toolCalls) {
            throw $this->cannotSuspend($toolCalls);
        }

        yield new ResultUpdate($update->getResult(), static function () use ($update, $messages, $input): ?MessageBag {
            $agentMessages = $update->getMessages();
            if (null === $agentMessages) {
                return null;
            }

            // an agent that got the whole input and continued in a branch of it takes the conversation over
            if ($messages === $input && null !== $agentMessages->getParent() && !$agentMessages->getId()->equals($input->getId())) {
                return $agentMessages;
            }

            // the agent may have been called with a part of the input only, and may have continued in a branch of it
            $ids = array_map(static fn (MessageInterface $message): string => $message->getId()->toRfc4122(), $messages->getMessages());

            return $input->merge(new MessageBag(...array_filter(
                $agentMessages->getMessages(),
                static fn (MessageInterface $message): bool => !\in_array($message->getId()->toRfc4122(), $ids, true),
            )));
        });
    }

    /**
     * Runs a delegated agent, forwarding its progress into this execution and returning the result it produced.
     *
     * @param array<string, mixed>   $options
     * @param PendingInjections|null $injections receives injected messages, null if the delegated run is not this agent's answer
     *
     * @return \Generator<int, Progress, mixed, ResultUpdate|null> the result, or null when the execution was canceled
     */
    private function delegate(AgentInterface $agent, MessageBag $messages, array $options, Cancellation $cancellation, ?PendingInjections $injections = null): \Generator
    {
        $result = null;

        $execution = $cancellation->forward($agent->call($messages, $options));
        foreach ($injections?->forward($execution) ?? $execution as $update) {
            if ($update instanceof ResultUpdate) {
                $result = $update;

                continue;
            }

            if (!$update instanceof Progress) {
                continue;
            }

            if (null === $injections && Progress::STAGE_DELTA === $update->getStage()) {
                continue;
            }

            yield $update;
        }

        if ($cancellation->isRequested()) {
            return null;
        }

        if (!$result instanceof ResultUpdate) {
            throw new RuntimeException(\sprintf('The agent "%s" finished without producing a result.', $agent->getName()));
        }

        return $result;
    }

    private function extractDecision(ResultInterface $result): ?Decision
    {
        // reasoning models return their thinking next to the decision
        foreach ($result instanceof MultiPartResult ? $result->getContent() : [$result] as $part) {
            $content = $part->getContent();
            if ($content instanceof Decision) {
                return $content;
            }
        }

        return null;
    }

    private function buildAgentSelectionPrompt(string $userQuestion): string
    {
        $agentDescriptions = [];
        $agentNames = [];

        foreach ($this->handoffs as $handoff) {
            $triggers = implode(', ', $handoff->getWhen());
            $agentName = $handoff->getTo()->getName();
            $agentDescriptions[] = "- {$agentName}: {$triggers}";
            $agentNames[] = $agentName;
        }

        $agentDescriptions[] = "- {$this->fallback->getName()}: fallback agent for general/unmatched queries";
        $agentNames[] = $this->fallback->getName();

        $agentList = implode("\n", $agentDescriptions);
        $validAgents = implode('", "', $agentNames);

        return <<<PROMPT
            You are an intelligent agent orchestrator. Based on the user's question, determine which specialized agent should handle the request.

            User question: "{$userQuestion}"

            Available agents and their capabilities:
            {$agentList}

            Analyze the user's question and select the most appropriate agent to handle this request.
            Return an empty string ("") for agentName if no specific agent matches the request criteria.

            Available agent names: {$validAgents}

            Provide your selection and explain your reasoning.
            PROMPT;
    }
}
