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
use Symfony\AI\Agent\Bridge\Clock\Clock;
use Symfony\AI\Agent\Exception\MaxIterationsExceededException;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

require_once dirname(__DIR__).'/bootstrap.php';

$platform = Factory::createPlatform(env('OPENAI_API_KEY'), http_client());

$toolbox = new Toolbox([new Clock(clock())], logger: logger());
$agent = new Agent($platform, 'gpt-6-luna', toolbox: $toolbox, maxToolCalls: 3);

$messages = new MessageBag(
    Message::forSystem('Keep checking the time with the tool, one call per turn, and only answer once the condition of the user is met.'),
    Message::ofUser('Tell me when the year 2100 has started.'),
);

try {
    $answer = $agent->call($messages)->asText();
} catch (MaxIterationsExceededException $e) {
    echo $e->getMessage().\PHP_EOL;

    exit(0);
}

output()->writeln('<error>Expected the tool call limit to stop the agent, but it returned a result.</error>');
echo $answer.\PHP_EOL;

exit(1);
