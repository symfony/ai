<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Revolt\EventLoop;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\FiberToolExecutor;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\HttpClient\AmpHttpClient;

use function Amp\async;
use function Amp\delay;

require_once dirname(__DIR__).'/bootstrap.php';

function clear_status(): void
{
    fwrite(\STDERR, "\r\033[K");
}

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsTool('check_service', 'Checks the health of a single service')]
final class ServiceCheck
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

        clear_status();
        echo sprintf('- %s: started', $service).\PHP_EOL;

        // Stands for any I/O awaited through the event loop, like a process or a socket
        delay($duration);

        clear_status();
        echo sprintf('- %s: finished', $service).\PHP_EOL;

        return $status;
    }
}

$platform = Factory::createPlatform(env('OPENAI_API_KEY'), http_client(new AmpHttpClient()));
$toolbox = new Toolbox([new ServiceCheck()], logger: logger());
$agent = new Agent($platform, 'gpt-6-luna', toolbox: $toolbox, toolExecutor: new FiberToolExecutor($toolbox));

$messages = new MessageBag(
    Message::forSystem('Check every service the user mentions with the check_service tool, requesting all checks within the same turn, and report the result in one or two sentences.'),
    Message::ofUser('Are the database, the mailer and the cache fine?'),
);

// Stands for the rest of the application, e.g. redrawing a terminal UI or serving other sessions
$ticks = 0;
$start = microtime(true);
$timer = EventLoop::repeat(0.1, static function () use (&$ticks, $start): void {
    $spinner = ['|', '/', '-', '\\'][$ticks++ % 4];
    fwrite(\STDERR, sprintf("\r\033[K%s The application is still running (%.1fs)", $spinner, microtime(true) - $start));
});

$answer = async(static fn (): string => $agent->call($messages)->asText())->await();

EventLoop::cancel($timer);
clear_status();

echo \PHP_EOL.$answer.\PHP_EOL.\PHP_EOL;
echo sprintf('The application %s while the agent was working.', $ticks > 0 ? 'kept running' : 'was blocked').\PHP_EOL;
