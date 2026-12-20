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

    /**
     * @param array<array-key, mixed> $agents
     */
    public static function fromAgents(array $agents): self
    {
        if ([] === $agents) {
            return new self(true, true);
        }

        $enabledAgents = false;
        $enabledClaude = false;

        foreach ($agents as $key => $value) {
            if (\is_string($key)) {
                if (false === $value) {
                    continue;
                }

                foreach (self::expand($key) as $token) {
                    if (self::AGENTS === $token) {
                        $enabledAgents = true;
                    } elseif (self::CLAUDE === $token) {
                        $enabledClaude = true;
                    }
                }

                continue;
            }

            if (!\is_string($value)) {
                continue;
            }

            foreach (self::expand($value) as $token) {
                if (self::AGENTS === $token) {
                    $enabledAgents = true;
                } elseif (self::CLAUDE === $token) {
                    $enabledClaude = true;
                }
            }
        }

        if (!$enabledAgents && !$enabledClaude) {
            return new self(true, true);
        }

        return new self($enabledAgents, $enabledClaude);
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

    /**
     * @return list<string>
     */
    private static function expand(string $value): array
    {
        $tokens = preg_split('/[\s,]+/', strtolower(trim($value)));
        if (false === $tokens) {
            return [];
        }

        $expanded = [];
        foreach ($tokens as $token) {
            if ('' === $token) {
                continue;
            }

            if (\in_array($token, ['all', 'both'], true)) {
                $expanded[] = self::AGENTS;
                $expanded[] = self::CLAUDE;

                continue;
            }

            if (\in_array($token, [self::CLAUDE, 'claude-code', 'claude_code'], true)) {
                $expanded[] = self::CLAUDE;

                continue;
            }

            if (\in_array($token, [self::AGENTS, 'agents-md', 'agents_md', 'codex', 'opencode', 'copilot', 'github-copilot', 'cursor', 'gemini', 'gemini-cli'], true)) {
                $expanded[] = self::AGENTS;
            }
        }

        return $expanded;
    }
}
