<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Bridge\Cursor\Exception\CliNotFoundException;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * @author Gumbraise
 */
final class ModelClient implements ModelClientInterface
{
    use PromptTrait;

    /**
     * @param string|null           $workspace   Directory the CLI may work in, with the permissions it has there.
     *                                           Null (the default) uses a sandbox where every tool is denied.
     * @param array<string, string> $environment Pass "CURSOR_API_KEY" here to authenticate with a key
     */
    public function __construct(
        private readonly ?string $cliBinary = null,
        private readonly ?string $workspace = null,
        private readonly ?float $timeout = 300,
        private readonly array $environment = [],
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly Sandbox $sandbox = new Sandbox(),
    ) {
    }

    public function supports(Model $model): bool
    {
        return $model instanceof Cursor;
    }

    /**
     * Supported options: "session_id" to resume a conversation and "mode" ("ask", the default, or "plan").
     */
    public function request(Model $model, array|string $payload, array $options = []): RawProcessResult
    {
        $input = $this->buildPrompt($payload, $options);
        $command = $this->buildCommand($model->getName(), $options);
        $cwd = $this->workspace ?? $this->sandbox->prepare();

        $this->logger->info('Spawning Cursor CLI subprocess.', ['command' => implode(' ', $command), 'cwd' => $cwd]);

        // The prompt goes through standard input: it never reaches a shell.
        $process = new Process($command, $cwd, $this->environment, $input, $this->timeout);
        $process->start();

        return new RawProcessResult($process);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<string>
     */
    private function buildCommand(string $model, array $options): array
    {
        $mode = $options['mode'] ?? 'ask';
        if (!\in_array($mode, ['ask', 'plan'], true)) {
            throw new InvalidArgumentException('The "mode" option must be "ask" or "plan".');
        }

        // Arguments can go through cmd.exe on Windows, so their characters are restricted.
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*(\[[A-Za-z0-9._=,-]*])?$/D', $model)) {
            throw new InvalidArgumentException(\sprintf('Invalid Cursor model name "%s".', $model));
        }

        $command = [$this->findBinary(), '-p', '--output-format', 'stream-json', '--stream-partial-output', '--trust', '--mode', $mode, '--model', $model];

        if (isset($options['session_id'])) {
            if (!\is_string($options['session_id']) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9-]*$/D', $options['session_id'])) {
                throw new InvalidArgumentException('Invalid "session_id" option.');
            }

            $command[] = '--resume';
            $command[] = $options['session_id'];
        }

        return $command;
    }

    private function findBinary(): string
    {
        if (null !== $this->cliBinary) {
            return $this->cliBinary;
        }

        $home = getenv('HOME') ?: getenv('USERPROFILE');
        $binary = (new ExecutableFinder())->find('cursor-agent', null, $home ? [$home.'/.local/bin'] : []);

        if (null === $binary) {
            throw new CliNotFoundException();
        }

        return $binary;
    }
}
