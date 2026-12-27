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
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\InputProcessor\SystemPromptInputProcessor;
use Symfony\AI\Agent\MultiAgent\Handoff;
use Symfony\AI\Agent\MultiAgent\Handoff\Decision;
use Symfony\AI\Agent\MultiAgent\MultiAgent;
use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\Component\EventDispatcher\EventDispatcher;

require_once dirname(__DIR__).'/bootstrap.php';

$dispatcher = new EventDispatcher();
$dispatcher->addSubscriber(new PlatformSubscriber());

$platform = Factory::createPlatform(env('OPENAI_API_KEY'), http_client(), eventDispatcher: $dispatcher);

$multiAgent = new MultiAgent(
    orchestrator: new Agent($platform, 'gpt-6-luna', [new SystemPromptInputProcessor('You route user questions to specialized agents.')]),
    handoffs: [
        new Handoff(
            to: new Agent($platform, 'gpt-6-luna', [new SystemPromptInputProcessor('You are a technical support specialist. Answer in one or two sentences.')], name: 'technical'),
            when: ['bug', 'problem', 'technical', 'error'],
        ),
    ],
    fallback: new Agent($platform, 'gpt-6-luna', [new SystemPromptInputProcessor('You are a helpful general assistant.')], name: 'fallback'),
);

$execution = $multiAgent->call(new MessageBag(Message::ofUser('PHP says "Call to undefined method User::getName()", what is wrong?')));

// iterating the multi-agent reports the routing decision and the steps of the agent it delegates to
foreach ($execution as $update) {
    if (!$update instanceof Progress) {
        continue;
    }

    echo '>> '.$update->getMessage().\PHP_EOL;

    if (MultiAgent::STAGE_HANDOFF === $update->getStage() && $update->getPayload() instanceof Decision) {
        echo '   Reason: '.$update->getPayload()->getReasoning().\PHP_EOL;
    }
}

echo \PHP_EOL.$execution->asText().\PHP_EOL;
