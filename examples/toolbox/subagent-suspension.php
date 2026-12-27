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
use Symfony\AI\Agent\Bridge\Filesystem\Filesystem;
use Symfony\AI\Agent\InputProcessor\SystemPromptInputProcessor;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Agent\Toolbox\Event\ToolCallsRequested;
use Symfony\AI\Agent\Toolbox\EventListener\SuspendToolCallsListener;
use Symfony\AI\Agent\Toolbox\FaultTolerantToolbox;
use Symfony\AI\Agent\Toolbox\Tool\Subagent;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolFactory\MemoryToolFactory;
use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;

require_once dirname(__DIR__).'/bootstrap.php';

$platform = Factory::createPlatform(env('OPENAI_API_KEY'), http_client());

$workspace = sys_get_temp_dir().'/symfony-ai-subagent-suspension';
$filesystem = new SymfonyFilesystem();
$filesystem->dumpFile($workspace.'/notes.txt', 'Some notes.');
$filesystem->dumpFile($workspace.'/todo.txt', 'Buy milk.');

// only the calls of the subagent need approval, and only those of tools that are not read-only
$eventDispatcher = new EventDispatcher();
$eventDispatcher->addListener(ToolCallsRequested::class, new SuspendToolCallsListener(agentName: 'archivist'));

$archivist = new Subagent(new Agent(
    $platform,
    'gpt-4o-mini',
    [new SystemPromptInputProcessor('You manage the files of a workspace. All paths are relative to it, "." is the workspace itself.')],
    name: 'archivist',
    toolbox: new FaultTolerantToolbox(new Toolbox([new Filesystem($filesystem, $workspace, allowDelete: true)], logger: logger(), eventDispatcher: $eventDispatcher)),
    eventDispatcher: $eventDispatcher,
));

$toolFactory = (new MemoryToolFactory())->addTool($archivist, 'archivist', 'Lists, reads and deletes the files of the workspace.');
$agent = new Agent(
    $platform,
    'gpt-4o-mini',
    toolbox: new Toolbox([$archivist], $toolFactory, logger: logger(), eventDispatcher: $eventDispatcher),
    eventDispatcher: $eventDispatcher,
    messageStore: new InMemoryMessageStore(),
);

$execution = $agent->call(new MessageBag(Message::ofUser('Ask the archivist to list the files in the workspace and to delete notes.txt.')));
$execution->getResult();

while ($execution->isSuspended()) {
    // the parent is the call of the subagent, null for a call of the agent itself
    $conversation = $execution->getMessages()->withDecidedToolCalls(static function (ToolCall $toolCall, ?ToolCall $parent): ToolCall {
        output()->write(sprintf('Allow the "%s" to call "%s" with %s? [y/N] ', $parent?->getName() ?? 'agent', $toolCall->getName(), json_encode($toolCall->getArguments())));

        return 'y' === strtolower(trim(fgets(\STDIN))) ? $toolCall->approve() : $toolCall->reject('The user rejected this tool call.');
    });

    $execution = $agent->call($conversation);
    $execution->getResult();
}

echo $execution->getContent().\PHP_EOL;
