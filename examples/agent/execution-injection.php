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
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Fixtures\TemperatureTool;
use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ToolCall;

require_once dirname(__DIR__).'/bootstrap.php';

$platform = Factory::createPlatform(env('OPENAI_API_KEY'), http_client());
$toolbox = new Toolbox([new TemperatureTool()], logger: logger());
$agent = new Agent($platform, 'gpt-6-luna', toolbox: $toolbox);

$execution = $agent->call(new MessageBag(
    Message::forSystem('Answer in one sentence.'),
    Message::ofUser('What is the temperature in Berlin?'),
));

$corrected = false;
foreach ($execution as $update) {
    if (!$update instanceof Progress) {
        continue;
    }

    $payload = $update->getPayload();

    if ($payload instanceof ToolCall && Progress::STAGE_TOOL_CALL === $update->getStage()) {
        echo sprintf('Tool call: %s(%s)', $payload->getName(), json_encode($payload->getArguments())).\PHP_EOL;

        // The user changes their mind while the agent already looks up the temperature
        if (!$corrected) {
            $corrected = $execution->inject('Sorry, I meant Rome, not Berlin.');
        }
    }

    if ($payload instanceof UserMessage && Progress::STAGE_INJECTION === $update->getStage()) {
        echo 'Injected:  '.$payload->asText().\PHP_EOL;
    }
}

echo \PHP_EOL.$execution->asText().\PHP_EOL;
