<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\CodingAgent;

use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Exception\CancellationException;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

use function Amp\async;

/**
 * Works on the files of the current directory, in a terminal UI that stays responsive while the agent runs.
 *
 * DISCLAIMER: This is a demo, not a product. Symfony AI does not want to build or maintain a coding agent. The only
 * purpose of this code is to show that an event loop, Symfony TUI and Symfony AI play well together for building one.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsCommand('app:coding-agent', 'Chat with an agent working on the files of the current directory')]
final class CodingAgentCommand
{
    private readonly UuidV7 $conversationId;
    private ?ExecutionInterface $execution = null;

    public function __construct(
        #[Autowire(service: 'ai.agent.coding')]
        private readonly AgentInterface $agent,
        private readonly Screen $screen,
    ) {
        $this->conversationId = Uuid::v7();
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if (!stream_isatty(\STDIN) || !stream_isatty(\STDOUT)) {
            $io->error('The coding agent needs an interactive terminal.');

            return Command::FAILURE;
        }

        $this->screen->print(\sprintf('Working in %s. Messages sent while the agent works reach it right away. PgUp and PgDn scroll, Esc cancels or quits.', getcwd()), 'gray');
        $this->screen->run($this->submit(...), $this->cancel(...));

        return Command::SUCCESS;
    }

    private function submit(string $text): void
    {
        if (null === $this->execution) {
            $this->screen->print('> '.$text, 'cyan');
            // the store has the earlier messages, also when the conversation continued in a branch
            $this->execution = $this->agent->call(MessageBag::forId($this->conversationId, $text), ['stream' => true]);
            async($this->work(...), $this->execution)->ignore();

            return;
        }

        $this->screen->print($this->execution->inject($text) ? '(queued) '.$text : 'The agent is about to finish, try again.', 'gray');
    }

    private function cancel(): void
    {
        if (null === $this->execution) {
            $this->screen->stop();

            return;
        }

        $this->execution->cancel();
    }

    private function work(ExecutionInterface $execution): void
    {
        try {
            $this->follow($execution);

            while ($execution->isSuspended()) {
                $pending = $execution->getPendingMessages();
                $this->execution = $execution = $this->agent->call($this->decide($execution), ['stream' => true]);
                \array_map($execution->inject(...), $pending);

                $this->follow($execution);
            }
        } catch (CancellationException) {
            $this->screen->print('Cancelled.', 'red');
        } catch (\Throwable $e) {
            $this->screen->print($e->getMessage(), 'red');
        } finally {
            $this->execution = null;
            $this->screen->status(null);
        }
    }

    /**
     * Shows what the agent does until it answered or waits for an approval.
     */
    private function follow(ExecutionInterface $execution): void
    {
        $this->screen->status('Working ...');

        $answer = null;
        foreach ($execution as $update) {
            if (!$update instanceof Progress) {
                continue;
            }

            $payload = $update->getPayload();
            if ($payload instanceof TextDelta) {
                $answer ??= $this->screen->print('');
                $this->screen->update($answer, $answer->getText().$payload->getText());

                continue;
            }

            $answer = null;
            if (Progress::STAGE_INJECTION === $update->getStage()) {
                $this->screen->print('> '.$payload->asText(), 'cyan');
            } elseif (Progress::STAGE_TOOL_RESULT === $update->getStage()) {
                $this->screen->print('- '.self::describe($payload->getToolCall()), 'gray');
            }
        }

        // throws if the execution was cancelled
        $execution->getResult();
    }

    private function decide(ExecutionInterface $execution): MessageBag
    {
        $conversation = $execution->getMessages();
        foreach ($execution->getPendingToolCalls() as $toolCall) {
            $conversation = $conversation->withToolCall($this->screen->confirm(\sprintf('Allow %s?', self::describe($toolCall)))
                ? $toolCall->approve()
                : $toolCall->reject('The user rejected this tool call.'));
        }

        return $conversation;
    }

    private static function describe(ToolCall $toolCall): string
    {
        return \sprintf('%s %s', $toolCall->getName(), json_encode($toolCall->getArguments(), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
    }
}
