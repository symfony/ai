<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\FiberToolExecutor;
use Symfony\AI\Agent\Toolbox\SuspendableTrait;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformInterface;

require_once dirname(__DIR__).'/bootstrap.php';

#[AsTool('research_topic', 'Researches a single topic and returns a short briefing about it')]
final class Researcher
{
    use SuspendableTrait;

    public function __construct(
        private readonly PlatformInterface $platform,
    ) {
    }

    /**
     * @param string $topic The topic to research
     */
    public function __invoke(string $topic): string
    {
        $result = $this->platform->invoke('gpt-6-luna', new MessageBag(
            Message::forSystem('Describe the topic the user names in two sentences.'),
            Message::ofUser($topic),
        ));
        echo sprintf('- %s: request sent', $topic).\PHP_EOL;

        // Reading the result blocks, so the other tool calls get to send their requests first
        $this->suspend();

        $briefing = $result->asText();
        echo sprintf('- %s: answer received', $topic).\PHP_EOL;

        return $briefing;
    }
}

$platform = Factory::createPlatform(env('OPENAI_API_KEY'), http_client());

// The output shows the overlap: all requests are sent before the first answer is read. With the
// default SequentialToolExecutor, each request would wait for the previous answer.
$toolbox = new Toolbox([new Researcher($platform)], logger: logger());
$agent = new Agent($platform, 'gpt-6-luna', toolbox: $toolbox, toolExecutor: new FiberToolExecutor($toolbox));

$messages = new MessageBag(
    Message::forSystem('Research every topic the user mentions with the research_topic tool, requesting all of them within the same turn, and report back with one short paragraph per topic.'),
    Message::ofUser('Please brief me on Symfony, Laravel and Drupal.'),
);

echo \PHP_EOL.$agent->call($messages)->asText().\PHP_EOL;
