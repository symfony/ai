<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Toolbox\Approval;

use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Requires approval for the tools with one of the given effects and the tools with one of the given names. Without
 * both, every tool that is not read-only needs approval.
 *
 * Selecting by effect, a tool that declares no effects needs approval as well, since nothing is known about it.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ApprovalPolicy implements ApprovalPolicyInterface
{
    /**
     * @param list<Effect> $effects
     * @param list<string> $toolNames
     * @param list<string> $exceptToolNames tools that never need approval
     */
    public function __construct(
        private readonly array $effects = [],
        private readonly array $toolNames = [],
        private readonly array $exceptToolNames = [],
    ) {
    }

    public function needsApproval(ToolCall $toolCall, ?Tool $tool): bool
    {
        if (\in_array($toolCall->getName(), $this->exceptToolNames, true)) {
            return false;
        }

        if ([] === $this->effects && [] === $this->toolNames) {
            return true !== $tool?->isReadOnly();
        }

        if (\in_array($toolCall->getName(), $this->toolNames, true)) {
            return true;
        }

        $effects = $tool?->getEffects();
        if (null === $effects) {
            return [] !== $this->effects;
        }

        foreach ($effects as $effect) {
            if (\in_array($effect, $this->effects, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function getToolNames(): array
    {
        return $this->toolNames;
    }

    /**
     * @return list<string>
     */
    public function getExceptToolNames(): array
    {
        return $this->exceptToolNames;
    }
}
