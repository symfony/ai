<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Platform\Bridge\ClaudeCode\Factory;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

require_once dirname(__DIR__).'/bootstrap.php';

$platform = Factory::createPlatform(
    workingDirectory: dirname(__DIR__, 2),
    environment: ['CLAUDECODE' => false], // To enable Claude Code to execute the example
    logger: logger(),
);

$messages = new MessageBag(
    Message::ofUser(
        Image::fromFile(dirname(__DIR__, 2).'/fixtures/image.jpg'),
        'Describe this image in one sentence.',
    ),
);
$result = $platform->invoke('haiku', $messages, [
    'permission_mode' => 'plan',
    'max_turns' => 1,
]);

echo $result->asText().\PHP_EOL;
