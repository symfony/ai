<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Fixtures\FrameworkDetails;
use Symfony\AI\Platform\Bridge\Gemini\Factory;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\Component\EventDispatcher\EventDispatcher;

require_once dirname(__DIR__).'/bootstrap.php';

$dispatcher = new EventDispatcher();
$dispatcher->addSubscriber(new PlatformSubscriber());

$platform = Factory::createPlatform(env('GEMINI_API_KEY'), http_client(), eventDispatcher: $dispatcher);

$messages = new MessageBag(
    Message::forSystem('Extract the text and the requested fields from the document, each field with its page number and bounding box.'),
    Message::ofUser(Document::fromFile(dirname(__DIR__, 2).'/fixtures/symfony_site_document.pdf')),
);

$result = $platform->invoke('gemini-2.5-flash', $messages, [
    'response_format' => FrameworkDetails::class,
]);

// Every field tells where it was found: the page and a box of [y_min, x_min, y_max, x_max] in thousandths of the page
// See https://docs.cloud.google.com/vertex-ai/generative-ai/docs/bounding-box-detection
dump($result->asObject());
