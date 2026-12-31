<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\ClaudeCode;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Bridge\ClaudeCode\Exception\CliNotFoundException;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\MissingModelSupportException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Spawns the Claude Code CLI as a subprocess and returns the result.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ModelClient implements ModelClientInterface
{
    /**
     * @var array<string, string>
     */
    private const OPTION_FLAG_MAP = [
        'allowed_tools' => '--allowedTools',
    ];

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
        return $model instanceof ClaudeCode;
    }

    public function request(Model $model, array|string $payload, array $options = []): RawResultInterface
    {
        // the CLI only runs its built-in tools, given by name, it cannot call tools of the application
        if (\is_array($options['tools'] ?? null) && [] !== array_filter($options['tools'], static fn (mixed $tool): bool => !\is_string($tool))) {
            throw MissingModelSupportException::forToolCalling($model);
        }

        unset($options[PlatformOptions::HTTP_OPTIONS]);

        if (!isset($options['model'])) {
            $options['model'] = $model->getName();
        }

        $stdin = null;
        if (\is_array($payload) && \is_array($payload['content'] ?? null) && [] !== $payload['content']) {
            $stdin = json_encode([
                'type' => 'user',
                'message' => [
                    'role' => 'user',
                    'content' => $payload['content'],
                ],
            ], \JSON_THROW_ON_ERROR)."\n";
            unset($payload['content']);
        }

        $prompt = $this->extractPrompt($payload);

        // Merge payload fields (e.g. system_prompt from the normalizer) into
        // options, giving explicit options priority.
        if (\is_array($payload)) {
            $options = array_merge($payload, $options);
            unset($options['prompt']);
        }

        if (null !== $stdin) {
            $options['input_format'] = 'stream-json';
        }

        $cwd = $options['cwd'] ?? $this->workingDirectory;
        unset($options['cwd'], $options['stream']);
        $command = $this->buildCommand($prompt, $options);

        $this->logger->info('Spawning Claude Code CLI subprocess.', [
            'command' => implode(' ', \array_map('escapeshellarg', $command)),
            'cwd' => $cwd,
        ]);

        $process = new Process($command, $cwd, $this->environment, $stdin, $this->timeout);
        $process->start();

        return new RawProcessResult($process);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return string[]
     */
    public function buildCommand(string $prompt, array $options = []): array
    {
        if (isset($options[PlatformSubscriber::RESPONSE_FORMAT])) {
            $format = $options[PlatformSubscriber::RESPONSE_FORMAT];
            $schema = \is_array($format) && 'json_schema' === ($format['type'] ?? null) && \is_array($format['json_schema'] ?? null)
                ? ($format['json_schema']['schema'] ?? null)
                : null;
            if (!\is_array($schema) && !$schema instanceof \stdClass) {
                throw new InvalidArgumentException('Claude Code expects a JSON Schema in the "response_format" option.');
            }

            if (isset($options['json_schema']) && false !== $options['json_schema']) {
                throw new InvalidArgumentException('Specify either "response_format" or "json_schema" for Claude Code.');
            }

            $options['json_schema'] = json_encode($schema, \JSON_THROW_ON_ERROR);
        }
        unset($options[PlatformSubscriber::RESPONSE_FORMAT]);

        $command = [$this->getCliBinary(), '--output-format', 'stream-json', '--verbose', '--include-partial-messages'];

        foreach ($options as $key => $value) {
            $flag = self::OPTION_FLAG_MAP[$key] ?? '--'.str_replace('_', '-', $key);

            // an empty tool list, also passed by an Agent exposing no tools, disables all built-in tools
            if ('tools' === $key && [] === $value) {
                $command[] = $flag;
                $command[] = '';
            } elseif (\is_array($value)) {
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

        $command[] = '-p';
        if ('stream-json' !== ($options['input_format'] ?? null)) {
            $command[] = $prompt;
        }

        return $command;
    }

    private function getCliBinary(): string
    {
        $binary = $this->cliBinary ?? (new ExecutableFinder())->find('claude');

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
