<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\City;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\Trip;
use Symfony\Component\EventDispatcher\EventDispatcher;

require_once dirname(__DIR__).'/bootstrap.php';

$dispatcher = new EventDispatcher();
$dispatcher->addSubscriber(new PlatformSubscriber());

$platform = Factory::createPlatform(env('OPENAI_API_KEY'), http_client(), eventDispatcher: $dispatcher);

$destination = new City(name: 'Berlin', country: 'Germany');
$trip = new Trip(destination: $destination, origin: new City(name: 'Paris', population: 2100000));

echo "Initial object state:\n";
dump($trip);

$messages = new MessageBag(
    Message::forSystem('You are a helpful assistant that completes the data of trips.'),
    Message::ofUser('Complete the missing data of my trip from Paris to Berlin, and give it a short title.'),
);

// The model is asked for the title and the missing city data only, not for the names, for example
$result = $platform->invoke('gpt-6-luna', $messages, [
    'response_format' => $trip,
    'missing_properties_only' => true,
]);

echo "\nCompleted object state:\n";
dump($result->asObject());

echo "\nNested object identity preserved: ";
dump($destination === $trip->destination);
