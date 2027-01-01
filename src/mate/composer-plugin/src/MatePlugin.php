<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\ComposerPlugin;

use Composer\Composer;
use Composer\EventDispatcher\EventSubscriberInterface;
use Composer\Factory;
use Composer\IO\IOInterface;
use Composer\Plugin\PluginInterface;
use Composer\Script\Event;
use Composer\Script\ScriptEvents;

/**
 * Composer plugin that automatically triggers Mate extension discovery
 * after composer install/update operations.
 *
 * If the project has been initialized (mate/extensions.php exists),
 * runs `<bin-dir>/mate discover` automatically, resolving `bin-dir` from
 * the Composer configuration and falling back to `vendor/bin`. Otherwise,
 * suggests running `<bin-dir>/mate init`.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class MatePlugin implements PluginInterface, EventSubscriberInterface
{
    private IOInterface $io;

    public function activate(Composer $composer, IOInterface $io): void
    {
        $this->io = $io;
    }

    public function deactivate(Composer $composer, IOInterface $io): void
    {
    }

    public function uninstall(Composer $composer, IOInterface $io): void
    {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            ScriptEvents::POST_INSTALL_CMD => 'onPostInstallOrUpdate',
            ScriptEvents::POST_UPDATE_CMD => 'onPostInstallOrUpdate',
        ];
    }

    public function onPostInstallOrUpdate(Event $event): void
    {
        // vendor-dir may lie outside the project and InstalledVersions describes Composer itself in a run.
        $composerFile = Factory::getComposerFile();
        $rootDir = \dirname(realpath($composerFile) ?: $composerFile);
        $extensionsFile = $rootDir.'/mate/extensions.php';
        $binDir = $this->resolveBinDir($event, $rootDir);

        if (!file_exists($extensionsFile)) {
            $relativeBinDir = $this->makeRelativePath($binDir, $rootDir);
            $command = $relativeBinDir.'/mate init';
            $width = max(56, \strlen($command) + 8);
            $title = str_pad('  AI Mate installed! Run the following to get started:  ', $width);
            $border = str_repeat(' ', $width);
            $commandLine = '    <fg=yellow>'.$command.'</>'.str_repeat(' ', $width - \strlen($command) - 4);

            $this->io->write('');
            $this->io->write('<bg=blue;fg=white>'.$border.'</>');
            $this->io->write('<bg=blue;fg=white>'.$title.'</>');
            $this->io->write('<bg=blue;fg=white>'.$border.'</>');
            $this->io->write('<bg=blue;fg=white>'.$commandLine.'</>');
            $this->io->write('<bg=blue;fg=white>'.$border.'</>');
            $this->io->write('');

            return;
        }

        $mateBin = $binDir.'/mate';
        if (!file_exists($mateBin)) {
            return;
        }

        $process = proc_open(
            [\PHP_BINARY, $mateBin, 'discover', '--composer'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $rootDir,
        );

        if (!\is_resource($process)) {
            $this->io->writeError('<warning>AI Mate:</warning> Failed to run extension discovery.');

            return;
        }

        $output = stream_get_contents($pipes[1]);
        $errorOutput = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        if (0 !== $exitCode) {
            $this->io->writeError('<warning>AI Mate:</warning> Extension discovery failed.');
            if ('' !== $errorOutput) {
                $this->io->writeError($errorOutput);
            }

            return;
        }

        if ('' !== $output) {
            $this->io->write($output);
        }
    }

    private function resolveBinDir(Event $event, string $rootDir): string
    {
        try {
            $binDir = $event->getComposer()->getConfig()->get('bin-dir');
        } catch (\TypeError) {
            $binDir = null;
        }

        if (!\is_string($binDir) || '' === $binDir) {
            return $rootDir.'/vendor/bin';
        }

        $binDir = rtrim($binDir, '/\\');
        if (str_starts_with($binDir, '/') || str_starts_with($binDir, '\\') || 1 === preg_match('/^[a-z]:[\\\\\\/]/i', $binDir)) {
            return $binDir;
        }

        return $rootDir.'/'.ltrim($binDir, '/\\');
    }

    private function makeRelativePath(string $path, string $rootDir): string
    {
        $rootDir = rtrim($rootDir, '/\\');
        if (str_starts_with($path, $rootDir.'/') || str_starts_with($path, $rootDir.'\\')) {
            return substr($path, \strlen($rootDir) + 1);
        }

        return $path;
    }
}
