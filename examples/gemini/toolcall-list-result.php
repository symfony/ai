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
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Fixtures\EuropeanCapitalsTool;
use Symfony\AI\Platform\Bridge\Gemini\Factory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

require_once dirname(__DIR__).'/bootstrap.php';

$platform = Factory::createPlatform(env('GEMINI_API_KEY'), http_client());

$toolbox = new Toolbox([new EuropeanCapitalsTool()], logger: logger());
$agent = new Agent($platform, 'gemini-2.5-flash', toolbox: $toolbox);

$messages = new MessageBag(
    Message::forSystem('Use the available tool to answer.'),
    Message::ofUser('List a few European capitals.'),
);
$result = $agent->call($messages);

echo $result->asText().\PHP_EOL;
