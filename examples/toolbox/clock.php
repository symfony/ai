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
use Symfony\AI\Agent\Toolbox\ToolFactory\MemoryToolFactory;
use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

require_once dirname(__DIR__).'/bootstrap.php';

$platform = Factory::createPlatform(env('OPENAI_API_KEY'), http_client());

$clock = clock();
$metadataFactory = (new MemoryToolFactory())
    ->addTool($clock, 'clock', 'Get the current date and time', 'now');
$toolbox = new Toolbox([$clock], $metadataFactory, logger: logger());
$agent = new Agent($platform, 'gpt-6-luna', toolbox: $toolbox);

$messages = new MessageBag(Message::ofUser('What date and time is it?'));
$result = $agent->call($messages);

echo $result->asText().\PHP_EOL;
