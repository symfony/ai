<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Platform\Bridge\Ovh\Factory;
use Symfony\AI\Platform\Result\RealtimeSessionResult;

require_once dirname(__DIR__).'/bootstrap.php';

$platform = Factory::createPlatform(env('OVH_AI_SECRET_KEY'), http_client());

// The session is opened server side. A browser or mobile client then streams
// the audio to its WebSocket URL and receives the transcripts from there.
$session = $platform->invoke('solaria-3', [
    'encoding' => 'wav/pcm',
    'sample_rate' => 16000,
    'language_config' => ['languages' => ['en']],
])->getResult();

assert($session instanceof RealtimeSessionResult);

echo sprintf('Session: %s', $session->getId()).\PHP_EOL;
echo sprintf('Model:   %s', $session->getModel()).\PHP_EOL;

// The URL holds the token of the session, so never log or print it as a whole.
echo sprintf('Host:    %s', parse_url($session->getClientSecret(), \PHP_URL_HOST)).\PHP_EOL;
