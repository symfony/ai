<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Platform\Bridge\Gradium\Factory;
use Symfony\AI\Platform\Message\Content\Text;

require_once dirname(__DIR__).'/bootstrap.php';

$platform = Factory::createPlatform(apiKey: env('GRADIUM_API_KEY'), httpClient: http_client());

$result = $platform->invoke('default', new Text('Hello world, this is Gradium speaking through Symfony AI.'), [
    'voice' => 'Bla6SbVMczYnOhfK', // Marlowe
]);

echo $result->asBinary();
