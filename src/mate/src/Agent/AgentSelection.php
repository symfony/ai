<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Agent;

use Symfony\AI\Mate\Exception\InvalidArgumentException;

/**
 * The coding agents a project is set up for, as configured in `mate.agents`.
 *
 * Claude Code is the only agent with a skills folder of its own, so it is the only one told apart.
 *
 * @internal
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class AgentSelection
{
    public const CLAUDE = 'claude';
    public const AGENTS = 'agents';

    private const KNOWN = [self::CLAUDE, self::AGENTS];

    /**
     * @param mixed $configuredAgents validated on use, so a typo cannot break building the container
     */
    public function __construct(
        private mixed $configuredAgents = null,
    ) {
    }

    /**
     * @throws InvalidArgumentException when `mate.agents` is not a list of known agents
     */
    public function includes(string $agent): bool
    {
        // Projects initialized before the setting existed keep getting everything.
        if (null === $this->configuredAgents) {
            return true;
        }

        if (!\is_array($this->configuredAgents) || [] === $this->configuredAgents
            || [] !== array_filter($this->configuredAgents, static fn (mixed $value): bool => !\in_array($value, self::KNOWN, true))
        ) {
            throw new InvalidArgumentException(\sprintf('The "mate.agents" parameter in mate/config.php must be a non-empty list of "%s".', implode('", "', self::KNOWN)));
        }

        return \in_array($agent, $this->configuredAgents, true);
    }
}
