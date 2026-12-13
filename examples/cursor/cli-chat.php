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

// Without API key, the local "cursor-agent" CLI is used, in a sandbox denying its tools.
$platform = Factory::createPlatform(logger: logger());

$messages = new MessageBag(
    Message::forSystem('You are a concise assistant.'),
    Message::ofUser('What is Symfony? Explain in 3 sentences.'),
);
$result = $platform->invoke('auto', $messages);

echo $result->asText().\PHP_EOL;

print_token_usage($result->getMetadata()->get('token_usage'));
