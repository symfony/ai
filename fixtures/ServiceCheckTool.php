<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Fixtures;

use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

use function Amp\delay;

/**
 * A slow tool that waits through the event loop and prints when it starts and finishes.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsTool('check_service', 'Checks the health of a single service')]
final class ServiceCheckTool
{
    private const SERVICES = [
        'database' => [3, 'healthy, 12 of 100 connections in use'],
        'mailer' => [2, 'degraded, 340 messages are waiting in the queue'],
        'cache' => [1, 'healthy, hit rate of 97%'],
    ];

    /**
     * @param string $service The service to check, one of "database", "mailer" and "cache"
     */
    public function __invoke(string $service): string
    {
        [$duration, $status] = self::SERVICES[$service] ?? [0, 'unknown service'];

        echo \sprintf('- %s: started', $service).\PHP_EOL;
        delay($duration);
        echo \sprintf('- %s: finished', $service).\PHP_EOL;

        return $status;
    }
}
