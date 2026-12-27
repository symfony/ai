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
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ToolCall;

require_once dirname(__DIR__).'/bootstrap.php';

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsTool('search_hotels', 'Searches for available hotels in a city')]
final class HotelSearch
{
    private const HOTELS = [
        'berlin' => ['Hotel Spree' => 120, 'Pension Kreuzberg' => 75],
        'hamburg' => ['Hotel Alster' => 140, 'Hafen Hostel' => 60],
    ];

    /**
     * @param string $city The name of the city, e.g. "Berlin"
     */
    public function __invoke(string $city): string
    {
        return json_encode(self::HOTELS[strtolower($city)] ?? [], \JSON_THROW_ON_ERROR);
    }
}

$platform = Factory::createPlatform(env('OPENAI_API_KEY'), http_client());
$toolbox = new Toolbox([new HotelSearch()], logger: logger());
$agent = new Agent($platform, 'gpt-6-luna', toolbox: $toolbox);

$execution = $agent->call(new MessageBag(
    Message::forSystem('You help with booking hotels. Prices are in Euro per night. Answer in one or two sentences.'),
    Message::ofUser('Find me the cheapest hotel in Berlin.'),
));

$corrected = false;
foreach ($execution as $update) {
    if (!$update instanceof Progress) {
        continue;
    }

    $payload = $update->getPayload();

    if ($payload instanceof ToolCall && Progress::STAGE_TOOL_CALL === $update->getStage()) {
        echo sprintf('Tool call: %s(%s)', $payload->getName(), json_encode($payload->getArguments())).\PHP_EOL;

        // The user changes their mind while the agent already searches for hotels
        if (!$corrected) {
            $corrected = $execution->inject('Sorry, I meant Hamburg, not Berlin.');
        }
    }

    if ($payload instanceof UserMessage && Progress::STAGE_INJECTION === $update->getStage()) {
        echo 'Injected:  '.$payload->asText().\PHP_EOL;
    }
}

echo \PHP_EOL.$execution->asText().\PHP_EOL;
