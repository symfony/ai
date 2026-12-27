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
use Symfony\AI\Agent\Toolbox\FiberToolExecutor;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Fixtures\ServiceCheckTool;
use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\HttpClient\AmpHttpClient;

use function Amp\async;

require_once dirname(__DIR__).'/bootstrap.php';

$platform = Factory::createPlatform(env('OPENAI_API_KEY'), http_client(new AmpHttpClient()));

$toolbox = new Toolbox([new ServiceCheckTool()], logger: logger());
$agent = new Agent($platform, 'gpt-6-luna', toolbox: $toolbox, toolExecutor: new FiberToolExecutor($toolbox));

$messages = new MessageBag(
    Message::forSystem('Check every service the user mentions with the check_service tool, requesting all checks within the same turn, and report the result in one or two sentences.'),
    Message::ofUser('Are the database, the mailer and the cache fine?'),
);

// Stands for the rest of the application, e.g. redrawing a terminal UI or serving other sessions
$ticks = 0;
$start = microtime(true);
$timer = EventLoop::repeat(0.1, static function () use (&$ticks, $start): void {
    fwrite(\STDERR, sprintf("%s %.1fs\r", ['|', '/', '-', '\\'][$ticks++ % 4], microtime(true) - $start));
});

$answer = async(static fn (): string => $agent->call($messages)->asText())->await();

EventLoop::cancel($timer);
fwrite(\STDERR, "\033[K");

echo \PHP_EOL.$answer.\PHP_EOL.\PHP_EOL;
echo sprintf('The application %s while the agent was working.', $ticks > 0 ? 'kept running' : 'was blocked').\PHP_EOL;
