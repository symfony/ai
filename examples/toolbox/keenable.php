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
use Symfony\AI\Agent\Bridge\Keenable\Keenable;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

require_once dirname(__DIR__).'/bootstrap.php';

$platform = Factory::createPlatform(env('OPENAI_API_KEY'), http_client());

// Without an API key, the tools use the public endpoints of Keenable
$keenable = new Keenable(http_client(), optional_env('KEENABLE_API_KEY'));
$toolbox = new Toolbox([$keenable], logger: logger());
$agent = new Agent($platform, 'gpt-6-luna', toolbox: $toolbox, includeSources: true);

$prompt = 'Search the web for the documentation of the Symfony Messenger component, fetch the most relevant page and explain in three sentences how to handle failed messages.';
$result = $agent->call(new MessageBag(Message::ofUser($prompt)));

echo $result->asText().\PHP_EOL.\PHP_EOL;

print_sources($result->getMetadata()->get('sources'));
