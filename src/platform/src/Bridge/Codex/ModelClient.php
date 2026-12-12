<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Codex;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Bridge\Codex\Exception\CliNotFoundException;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\MissingModelSupportException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Spawns the Codex CLI as a subprocess and returns the result.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class ModelClient implements ModelClientInterface
{
    /**
     * @param array<string, string> $environment
     */
    public function __construct(
        private readonly ?string $cliBinary = null,
        private readonly ?string $workingDirectory = null,
        private readonly ?float $timeout = 300,
        private readonly array $environment = [],
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function supports(Model $model): bool
    {
        return $model instanceof Codex;
    }

    public function request(Model $model, array|string $payload, array $options = []): RawResultInterface
    {
        // the CLI only runs its built-in tools, it cannot call tools of the application
        if (\is_array($options['tools'] ?? null) && [] !== array_filter($options['tools'], static fn (mixed $tool): bool => !\is_string($tool))) {
            throw MissingModelSupportException::forToolCalling($model);
        }

        unset($options[PlatformOptions::HTTP_OPTIONS]);

        if (!isset($options['model'])) {
            $options['model'] = $model->getName();
        }

        $prompt = $this->extractPrompt($payload);

        // Merge payload fields (e.g. system_prompt from the normalizer) into
        // options, giving explicit options priority.
        if (\is_array($payload)) {
            $options = array_merge($payload, $options);
            unset($options['prompt']);
        }

        // Codex CLI has no --system-prompt flag, prepend to prompt instead.
        if (isset($options['system_prompt']) && '' !== $options['system_prompt']) {
            $prompt = \sprintf("[System]\n%s\n\n[User]\n%s", $options['system_prompt'], $prompt);
        }

        $cwd = $options['cwd'] ?? $this->workingDirectory;
        unset($options['cwd'], $options['stream'], $options['system_prompt']);

        if (!isset($options['sandbox'])) {
            $options['sandbox'] = 'read-only';
        }

        $schemaPath = null;
        if (isset($options['response_format'])) {
            if (isset($options['output_schema'])) {
                throw new InvalidArgumentException('Set either "response_format" or "output_schema", not both.');
            }

            $options['output_schema'] = $schemaPath = $this->createSchemaFile($options['response_format']);
            unset($options['response_format']);
        }

        try {
            $command = $this->buildCommand($prompt, $options);

            $this->logger->info('Spawning Codex CLI subprocess.', [
                'command' => implode(' ', array_map('escapeshellarg', $command)),
                'cwd' => $cwd,
            ]);

            $process = new Process($command, $cwd, $this->environment, null, $this->timeout);
            $process->start();
        } catch (\Throwable $exception) {
            if (null !== $schemaPath) {
                @unlink($schemaPath);
            }

            throw $exception;
        }

        return new RawProcessResult($process, $schemaPath);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return string[]
     */
    public function buildCommand(string $prompt, array $options = []): array
    {
        if (isset($options['ask_for_approval'])) {
            @trigger_error('The "ask_for_approval" option is ignored by "codex exec" and has no effect; remove it or use "dangerously_bypass_approvals_and_sandbox" to bypass approvals.', \E_USER_DEPRECATED);
            unset($options['ask_for_approval']);
        }

        if ([] !== ($options['tools'] ?? []) || [] !== ($options['allowed_tools'] ?? [])) {
            throw new InvalidArgumentException('The "tools" and "allowed_tools" options are not supported, "codex exec" has no option to restrict its tools.');
        }
        unset($options['tools'], $options['allowed_tools']);

        $command = [$this->getCliBinary(), 'exec', '--json'];

        foreach ($options as $key => $value) {
            $flag = '--'.str_replace('_', '-', $key);

            if (\is_array($value)) {
                foreach ($value as $item) {
                    $command[] = $flag;
                    $command[] = (string) $item;
                }
            } elseif (true === $value) {
                $command[] = $flag;
            } elseif (false !== $value) {
                $command[] = $flag;
                $command[] = (string) $value;
            }
        }

        $command[] = $prompt;

        return $command;
    }

    private function createSchemaFile(mixed $responseFormat): string
    {
        $format = \is_array($responseFormat) ? ($responseFormat['json_schema'] ?? null) : null;
        $schema = \is_array($format) ? ($format['schema'] ?? null) : null;
        if (!\is_array($schema)) {
            throw new InvalidArgumentException('Codex CLI requires a JSON Schema in "response_format".');
        }

        $json = json_encode($schema, \JSON_THROW_ON_ERROR);
        $path = @tempnam(sys_get_temp_dir(), 'symfony-ai-codex-');
        if (false === $path) {
            throw new RuntimeException('Cannot create a temporary JSON Schema file for Codex CLI.');
        }

        if (\strlen($json) !== @file_put_contents($path, $json)) {
            @unlink($path);

            throw new RuntimeException('Cannot write the JSON Schema file for Codex CLI.');
        }

        return $path;
    }

    private function getCliBinary(): string
    {
        $binary = $this->cliBinary ?? (new ExecutableFinder())->find('codex');

        if (null === $binary || !is_executable($binary)) {
            throw new CliNotFoundException();
        }

        return $binary;
    }

    /**
     * @param array<string|int, mixed>|string $payload
     */
    private function extractPrompt(array|string $payload): string
    {
        if (\is_string($payload)) {
            return $payload;
        }

        return (string) ($payload['prompt'] ?? json_encode($payload, \JSON_THROW_ON_ERROR));
    }
}
