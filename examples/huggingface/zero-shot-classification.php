<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Platform\Bridge\HuggingFace\Factory;
use Symfony\AI\Platform\PlatformOptions;

require_once dirname(__DIR__).'/bootstrap.php';

$platform = Factory::createPlatform(env('HUGGINGFACE_API_KEY'), httpClient: http_client());

$text = 'Hi, I recently bought a device from your company but it is not working as advertised and I would like to get reimbursed!';
$result = $platform->invoke('facebook/bart-large-mnli', $text, [
    PlatformOptions::PROVIDER_OPTIONS => [
        'candidate_labels' => ['refund', 'legal', 'faq'],
    ],
]);

dump($result->asObject());
