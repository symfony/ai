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

        $payloadImages = [];
        if (\is_array($payload) && \is_array($payload['images'] ?? null)) {
            $payloadImages = $payload['images'];
            unset($payload['images']);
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

        $temporaryFiles = [];

        try {
            $imagePaths = $this->resolveImagePaths($payloadImages, $temporaryFiles);
            if ([] !== $imagePaths) {
                $existingImages = match (true) {
                    !isset($options['image']) => [],
                    \is_array($options['image']) => $options['image'],
                    default => [$options['image']],
                };
                $options['image'] = [...$imagePaths, ...$existingImages];
            }

            $command = $this->buildCommand($prompt, $options);

            $this->logger->info('Spawning Codex CLI subprocess.', [
                'command' => implode(' ', \array_map('escapeshellarg', $command)),
                'cwd' => $cwd,
            ]);

            $process = new Process($command, $cwd, $this->environment, null, $this->timeout);
            $process->start();
        } catch (\Throwable $e) {
            self::removeFiles($temporaryFiles);

            throw $e;
        }

        return new RawProcessResult($process, $temporaryFiles);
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
        $hasImageFlag = false;

        foreach ($options as $key => $value) {
            $flag = '--'.str_replace('_', '-', $key);

            if (\is_array($value)) {
                foreach ($value as $item) {
                    if ('image' === $key) {
                        $hasImageFlag = true;
                    }
                    $command[] = $flag;
                    $command[] = (string) $item;
                }
            } elseif (true === $value) {
                $command[] = $flag;
            } elseif (false !== $value) {
                if ('image' === $key) {
                    $hasImageFlag = true;
                }
                $command[] = $flag;
                $command[] = (string) $value;
            }
        }

        // --image accepts multiple values in clap (num_args = 1..), so -- keeps the positional prompt separate.
        if ($hasImageFlag) {
            $command[] = '--';
        }

        $command[] = $prompt;

        return $command;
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

    /**
     * @param list<mixed>  $images
     * @param list<string> $temporaryFiles
     *
     * @return list<string>
     */
    private function resolveImagePaths(array $images, array &$temporaryFiles): array
    {
        $paths = [];
        foreach ($images as $image) {
            if (!\is_array($image)) {
                throw new InvalidArgumentException('Each image entry must be an array with a "path" or base64 "data" and "format".');
            }

            if (\is_string($image['path'] ?? null) && '' !== $image['path']) {
                $paths[] = $image['path'];
                continue;
            }

            if (\is_string($image['data'] ?? null) && \is_string($image['format'] ?? null)) {
                $path = $this->writeTemporaryImage($image['data'], $image['format']);
                $temporaryFiles[] = $path;
                $paths[] = $path;
                continue;
            }

            throw new InvalidArgumentException('Each image entry must contain either a "path" or base64 "data" and "format".');
        }

        return $paths;
    }

    private function writeTemporaryImage(string $base64, string $format): string
    {
        $binary = base64_decode($base64, true);
        if (false === $binary) {
            throw new InvalidArgumentException('Invalid base64 image data.');
        }

        $extension = match (strtolower($format)) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => 'img',
        };

        $path = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'symfony_ai_codex_'.bin2hex(random_bytes(16)).'.'.$extension;
        $handle = @fopen($path, 'x');
        if (false === $handle) {
            throw new RuntimeException(\sprintf('Failed to create temporary image file "%s".', $path));
        }

        try {
            if ('\\' !== \DIRECTORY_SEPARATOR && !@chmod($path, 0600)) {
                throw new RuntimeException(\sprintf('Failed to restrict permissions on temporary image file "%s".', $path));
            }

            $written = fwrite($handle, $binary);
            if (false === $written || \strlen($binary) !== $written) {
                throw new RuntimeException(\sprintf('Failed to write temporary image file "%s".', $path));
            }
        } catch (\Throwable $e) {
            fclose($handle);
            @unlink($path);

            throw $e;
        }

        fclose($handle);

        return $path;
    }

    /**
     * @param list<string> $files
     */
    private static function removeFiles(array $files): void
    {
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}
