<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Toolbox\AmpToolExecutor;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Fixtures\ServiceCheckTool;
use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\HttpClient\AmpHttpClient;

require_once dirname(__DIR__).'/bootstrap.php';

$platform = Factory::createPlatform(env('OPENAI_API_KEY'), http_client(new AmpHttpClient()));

// The output shows the overlap: all checks start before the first one finishes. With the default
// SequentialToolExecutor, each check would start after the previous one is done.
$toolbox = new Toolbox([new ServiceCheckTool()], logger: logger());
$agent = new Agent($platform, 'gpt-6-luna', toolbox: $toolbox, toolExecutor: new AmpToolExecutor($toolbox));

$messages = new MessageBag(
    Message::forSystem('Check every service the user mentions with the check_service tool, requesting all checks within the same turn, and report the result in one or two sentences.'),
    Message::ofUser('Are the database, the mailer and the cache fine?'),
);

echo \PHP_EOL.$agent->call($messages)->asText().\PHP_EOL;
