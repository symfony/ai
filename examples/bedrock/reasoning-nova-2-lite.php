<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Platform\Bridge\Bedrock\Factory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformOptions;

require_once dirname(__DIR__).'/bootstrap.php';

if (!isset($_SERVER['AWS_ACCESS_KEY_ID'], $_SERVER['AWS_SECRET_ACCESS_KEY'], $_SERVER['AWS_DEFAULT_REGION'])
) {
    echo 'Please set the AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY and AWS_DEFAULT_REGION environment variables.'.\PHP_EOL;
    exit(1);
}

$platform = Factory::createPlatform();

$messages = new MessageBag(
    Message::ofUser('A bat and a ball cost 1.10 EUR in total. The bat costs 1 EUR more than the ball. How much is the ball?'),
);
$result = $platform->invoke('nova-2-lite', $messages, [
    PlatformOptions::PROVIDER_OPTIONS => [
        'inferenceConfig' => [
            'reasoningConfig' => ['type' => 'enabled', 'maxReasoningEffort' => 'low'],
        ],
    ],
]);

echo $result->asText().\PHP_EOL;
