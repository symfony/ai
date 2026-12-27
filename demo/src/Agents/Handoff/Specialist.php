<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Agents\Handoff;

/**
 * The agents the "support" multi-agent hands a question to, backed by their names in ai.yaml.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
enum Specialist: string
{
    case Technical = 'technical';
    case Billing = 'billing';
    case General = 'fallback';

    /**
     * The orchestrator may name no agent or an unknown one, the multi-agent uses its fallback then.
     */
    public static function ofAgent(string $name): self
    {
        return self::tryFrom($name) ?? self::General;
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Technical => 'Technical Support',
            self::Billing => 'Billing',
            self::General => 'General Help',
        };
    }
}
