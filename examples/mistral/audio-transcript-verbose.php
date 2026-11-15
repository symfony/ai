<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Platform\Bridge\Mistral\Factory;
use Symfony\AI\Platform\Bridge\Mistral\SpeechToText;
use Symfony\AI\Platform\Bridge\Mistral\SpeechToText\Result\Transcript;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\PlatformOptions;

require_once dirname(__DIR__).'/bootstrap.php';

$platform = Factory::createPlatform(env('MISTRAL_API_KEY'), http_client());

$result = $platform->invoke(new SpeechToText('voxtral-mini-transcribe-3'), Audio::fromFile(dirname(__DIR__, 2).'/fixtures/audio.mp3'), [
    PlatformOptions::PROVIDER_OPTIONS => [
        'verbose' => true,
        'diarize' => true,
    ],
]);

$transcript = $result->asObject();

assert($transcript instanceof Transcript);

echo 'Full Transcript: '.$transcript->getText().\PHP_EOL.\PHP_EOL;

echo 'Segments:'.\PHP_EOL;
foreach ($transcript->getSegments() as $segment) {
    echo sprintf(
        ' [%0.2f - %0.2f] %s: %s'.\PHP_EOL,
        $segment->getStart(),
        $segment->getEnd(),
        $segment->getSpeakerId() ?? 'unknown',
        trim($segment->getText()),
    );
}
