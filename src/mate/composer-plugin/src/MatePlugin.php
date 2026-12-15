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
 * runs `mate discover` automatically. Otherwise, suggests
 * running `mate init`.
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
        $binDir = $this->resolveBinDir($event->getComposer(), $rootDir);
        $mateBin = $binDir.'/mate';
        $extensionsFile = $rootDir.'/mate/extensions.php';

        if (!file_exists($extensionsFile)) {
            $displayBin = $this->relativePath($mateBin, $rootDir);
            $this->io->write('');
            $this->io->write('<bg=blue;fg=white>                                                        </>');
            $this->io->write('<bg=blue;fg=white>  AI Mate installed! Run the following to get started:  </>');
            $this->io->write('<bg=blue;fg=white>                                                        </>');
            $this->io->write('<bg=blue;fg=white>    <fg=yellow>'.$displayBin.' init</>                              </>');
            $this->io->write('<bg=blue;fg=white>                                                        </>');
            $this->io->write('');

            return;
        }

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

    private function resolveBinDir(Composer $composer, string $rootDir): string
    {
        $configuredBinDir = $this->readConfiguredBinDir($rootDir);

        try {
            $binDir = $composer->getConfig()->get('bin-dir');
        } catch (\Throwable) {
            $binDir = null;
        }

        if (!\is_string($binDir) || '' === trim($binDir)) {
            $binDir = $configuredBinDir ?? 'vendor/bin';
        } elseif ('vendor/bin' === trim(str_replace('\\', '/', $binDir), '/') && null !== $configuredBinDir) {
            $binDir = $configuredBinDir;
        }

        $binDir = rtrim(str_replace('\\', '/', trim($binDir)), '/');

        if (str_starts_with($binDir, '/') || 1 === preg_match('/^[a-z]:\//i', $binDir)) {
            return $binDir;
        }

        return rtrim(str_replace('\\', '/', $rootDir), '/').'/'.$binDir;
    }

    private function readConfiguredBinDir(string $rootDir): ?string
    {
        $composerJsonPath = $rootDir.'/composer.json';
        if (!is_file($composerJsonPath)) {
            return null;
        }

        $content = @file_get_contents($composerJsonPath);
        $composerJson = false === $content ? null : json_decode($content, true);
        if (!\is_array($composerJson)) {
            return null;
        }

        $config = \is_array($composerJson['config'] ?? null) ? $composerJson['config'] : [];

        $binDir = $config['bin-dir'] ?? null;
        if (\is_string($binDir) && '' !== trim($binDir)) {
            return trim($binDir);
        }

        $vendorDir = $config['vendor-dir'] ?? null;
        if (\is_string($vendorDir) && '' !== trim($vendorDir)) {
            return rtrim(trim($vendorDir), '/\\').'/bin';
        }

        return null;
    }

    private function relativePath(string $path, string $rootDir): string
    {
        $normalizedPath = str_replace('\\', '/', $path);
        $normalizedRoot = rtrim(str_replace('\\', '/', $rootDir), '/').'/';

        if (str_starts_with($normalizedPath, $normalizedRoot)) {
            return substr($normalizedPath, \strlen($normalizedRoot));
        }

        return $normalizedPath;
    }
}
