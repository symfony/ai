<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Platform\Bridge\Anthropic\Factory as AnthropicFactory;
use Symfony\AI\Platform\Bridge\Failover\FailoverModelRouter;
use Symfony\AI\Platform\Bridge\OpenAi\Factory as OpenAiFactory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Platform;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

require_once dirname(__DIR__).'/bootstrap.php';

$rateLimiter = new RateLimiterFactory([
    'id' => 'failover',
    'policy' => 'fixed_window',
    'limit' => 1,
    'interval' => '1 minute',
], new InMemoryStorage());

// The invalid API key makes OpenAI fail, after that one failure it is skipped
$platform = new Platform([
    OpenAiFactory::createProvider('sk-invalid', http_client()),
    AnthropicFactory::createProvider(env('ANTHROPIC_API_KEY'), http_client()),
], new FailoverModelRouter(['gpt-6-astra' => ['claude-fable-5-1']], $rateLimiter, logger()));

foreach (['What is the capital of France?', 'What is the capital of Japan?'] as $question) {
    echo $platform->invoke('gpt-6-astra', new MessageBag(Message::ofUser($question)))->asText().\PHP_EOL;
}
