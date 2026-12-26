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
use Symfony\AI\Agent\Toolbox\Event\ToolCallsRequested;

/**
 * Suspends the calls of the given tools until they get approved. Without tools, it suspends the calls of every tool
 * that is not read-only, including tools that declare no effects.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class SuspendToolCallsListener
{
    private bool $checkedToolNames = false;

    /**
     * @param list<string>|null    $toolNames the tools whose calls need approval, null for every tool that is not read-only
     * @param string|null          $agentName the agent whose rounds are covered, null for every agent
     * @param LoggerInterface|null $logger    warned once for each tool name that no registered tool has
     */
    public function __construct(
        private readonly ?array $toolNames = null,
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

        if (null !== $this->toolNames && !$this->checkedToolNames) {
            $this->checkedToolNames = true;

            foreach (array_diff($this->toolNames, array_keys($event->getDefinitions())) as $toolName) {
                $this->logger?->warning('The tool "{tool}" requires approval, but no registered tool has that name, so no call gets suspended for it.', ['tool' => $toolName, 'agent' => $event->getAgentName()]);
            }
        }

        foreach ($event->getToolCalls() as $toolCall) {
            $needsApproval = null === $this->toolNames
                ? true !== $event->getDefinition($toolCall)?->isReadOnly()
                : \in_array($toolCall->getName(), $this->toolNames, true);

            if (!$needsApproval) {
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
