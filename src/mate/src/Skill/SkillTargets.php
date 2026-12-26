<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Skill;

use Symfony\AI\Mate\Exception\InvalidArgumentException;

/**
 * Normalizes the coding agents whose skill folders Mate generates.
 *
 * @internal
 *
 * @author Symfony Community
 */
final class SkillTargets
{
    public const AGENTS = 'agents';
    public const CLAUDE = 'claude';
    public const DEFAULT_AGENTS = [self::AGENTS, self::CLAUDE];

    private function __construct(
        private bool $agents,
        private bool $claude,
    ) {
    }

    public static function fromAgents(mixed $agents): self
    {
        if (
            !\is_array($agents)
            || [] === $agents
            || !array_is_list($agents)
            || [] !== array_filter($agents, static fn (mixed $agent): bool => !\in_array($agent, self::DEFAULT_AGENTS, true))
        ) {
            throw new InvalidArgumentException('The "mate.agents" parameter must be a non-empty list containing only "agents" and "claude".');
        }

        return new self(\in_array(self::AGENTS, $agents, true), \in_array(self::CLAUDE, $agents, true));
    }

    public function hasAgents(): bool
    {
        return $this->agents;
    }

    public function hasClaude(): bool
    {
        return $this->claude;
    }

    public function mirrorsClaude(): bool
    {
        return $this->agents && $this->claude;
    }

    public function canonicalDirectory(): string
    {
        return $this->agents ? SkillInstaller::AGENTS_SKILLS_DIR : SkillInstaller::CLAUDE_SKILLS_DIR;
    }

    /**
     * @return list<string>
     */
    public function directories(): array
    {
        $directories = [];
        if ($this->agents) {
            $directories[] = SkillInstaller::AGENTS_SKILLS_DIR;
        }
        if ($this->claude) {
            $directories[] = SkillInstaller::CLAUDE_SKILLS_DIR;
        }

        return $directories;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        $names = [];
        if ($this->agents) {
            $names[] = self::AGENTS;
        }
        if ($this->claude) {
            $names[] = self::CLAUDE;
        }

        return $names;
    }
}
