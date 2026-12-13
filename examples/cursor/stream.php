<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Platform\Bridge\Cursor\Factory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

require_once dirname(__DIR__).'/bootstrap.php';

$platform = Factory::createPlatform(env('CURSOR_API_KEY'), httpClient: http_client(), logger: logger());

$messages = new MessageBag(
    Message::forSystem('You are a concise assistant.'),
    Message::ofUser('What is Symfony? Explain in 3 sentences.'),
);
$result = $platform->invoke('auto', $messages, ['stream' => true]);

foreach ($result->asTextStream() as $delta) {
    echo $delta;
}
echo \PHP_EOL;
