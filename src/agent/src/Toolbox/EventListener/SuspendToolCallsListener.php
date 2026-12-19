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

use Symfony\AI\Agent\Toolbox\Event\ToolCallsRequested;

/**
 * Suspends tool calls until they get approved: the calls of the given tools, or by default the calls of every tool
 * that is not declared read-only, so a tool without effect hints needs approval as well.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class SuspendToolCallsListener
{
    /**
     * @param list<string>|null $toolNames the tools whose calls need approval, null for every tool that is not read-only
     * @param string|null       $agentName the agent whose rounds are covered, null for every agent
     */
    public function __construct(
        private readonly ?array $toolNames = null,
        private readonly ?string $agentName = null,
        private readonly string $reason = 'The tool call needs approval.',
    ) {
    }

    public function __invoke(ToolCallsRequested $event): void
    {
        if (null !== $this->agentName && $this->agentName !== $event->getAgentName()) {
            return;
        }

        foreach ($event->getToolCalls() as $toolCall) {
            $needsApproval = null === $this->toolNames
                ? true !== $event->getDefinition($toolCall)?->isReadOnly()
                : \in_array($toolCall->getName(), $this->toolNames, true);

            if (!$needsApproval) {
                continue;
            }

            // a call without id cannot be approved later, so it fails closed
            if ('' === $toolCall->getId()) {
                $event->reject($toolCall, 'The tool call needs approval, but has no id to approve it by.');

                continue;
            }

            $event->suspend($toolCall, $this->reason);
        }
    }
}
