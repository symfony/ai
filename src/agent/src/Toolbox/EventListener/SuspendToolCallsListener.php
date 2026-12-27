<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Toolbox\EventListener;

use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\Approval\ApprovalPolicy;
use Symfony\AI\Agent\Toolbox\Approval\ApprovalPolicyInterface;
use Symfony\AI\Agent\Toolbox\Event\ToolCallsRequested;

/**
 * Suspends the tool calls that need approval according to the given policy, by default the calls of every tool that is
 * not read-only.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class SuspendToolCallsListener
{
    private bool $checkedToolNames = false;

    /**
     * @param string|null          $agentName the agent whose rounds are covered, null for every agent
     * @param LoggerInterface|null $logger    warned once for each tool name of the policy that no registered tool has
     */
    public function __construct(
        private readonly ApprovalPolicyInterface $policy = new ApprovalPolicy(),
        private readonly ?string $agentName = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly string $reason = 'The tool call needs approval.',
    ) {
    }

    public function __invoke(ToolCallsRequested $event): void
    {
        if (null !== $this->agentName && $this->agentName !== $event->getAgentName()) {
            return;
        }

        if ($this->policy instanceof ApprovalPolicy && !$this->checkedToolNames) {
            $this->checkedToolNames = true;

            foreach (array_diff($this->policy->getToolNames(), array_keys($event->getDefinitions())) as $toolName) {
                $this->logger?->warning('The tool "{tool}" requires approval, but no registered tool has that name, so no call gets suspended for it.', ['tool' => $toolName, 'agent' => $event->getAgentName()]);
            }

            foreach (array_diff($this->policy->getExceptToolNames(), array_keys($event->getDefinitions())) as $toolName) {
                $this->logger?->warning('The tool "{tool}" is excepted from approval, but no registered tool has that name.', ['tool' => $toolName, 'agent' => $event->getAgentName()]);
            }
        }

        foreach ($event->getToolCalls() as $toolCall) {
            if (!$this->policy->needsApproval($toolCall, $event->getDefinition($toolCall))) {
                continue;
            }

            // a call without id can't be approved later, so it gets rejected
            if ('' === $toolCall->getId()) {
                $event->reject($toolCall, 'The tool call needs approval, but has no id to approve it by.');

                continue;
            }

            $event->suspend($toolCall, $this->reason);
        }
    }
}
