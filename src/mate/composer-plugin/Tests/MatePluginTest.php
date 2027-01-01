<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\ComposerPlugin\Tests;

use Composer\Script\ScriptEvents;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\ComposerPlugin\MatePlugin;

/**
 * Each scenario runs in a fresh PHP subprocess, because the root depends on cwd, COMPOSER and the autoloader.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class MatePluginTest extends TestCase
{
    public function testSubscribedEvents()
    {
        $events = MatePlugin::getSubscribedEvents();

        $this->assertArrayHasKey(ScriptEvents::POST_INSTALL_CMD, $events);
        $this->assertArrayHasKey(ScriptEvents::POST_UPDATE_CMD, $events);
        $this->assertSame('onPostInstallOrUpdate', $events[ScriptEvents::POST_INSTALL_CMD]);
        $this->assertSame('onPostInstallOrUpdate', $events[ScriptEvents::POST_UPDATE_CMD]);
    }

    public function testSuggestsInitWhenExtensionsFileDoesNotExist()
    {
        $fixtureRoot = $this->createFixtureProject();

        try {
            $output = $this->runPluginInFixture($fixtureRoot, $fixtureRoot);

            $this->assertStringContainsString('vendor/bin/mate init', $output);
        } finally {
            $this->removeDirectory($fixtureRoot);
        }
    }

    public function testSkipsWhenMateBinaryDoesNotExist()
    {
        $fixtureRoot = $this->createFixtureProject();

        try {
            mkdir($fixtureRoot.'/mate', 0755, true);
            file_put_contents($fixtureRoot.'/mate/extensions.php', "<?php\nreturn [];\n");

            $output = $this->runPluginInFixture($fixtureRoot, $fixtureRoot);

            $this->assertStringNotContainsString('MATE-DISCOVER-RAN', $output);
            $this->assertStringNotContainsString('vendor/bin/mate init', $output);
        } finally {
            $this->removeDirectory($fixtureRoot);
        }
    }

    public function testRunsDiscoverFromConfiguredBinDir()
    {
        $fixtureRoot = $this->createFixtureProject(['bin-dir' => 'bin']);

        try {
            mkdir($fixtureRoot.'/mate', 0755, true);
            if (!is_dir($fixtureRoot.'/bin')) {
                mkdir($fixtureRoot.'/bin', 0755, true);
            }
            file_put_contents($fixtureRoot.'/mate/extensions.php', "<?php\nreturn [];\n");
            file_put_contents($fixtureRoot.'/bin/mate', "#!/usr/bin/env php\n<?php\necho 'MATE-DISCOVER-RAN';\n");

            $output = $this->runPluginInFixture($fixtureRoot, $fixtureRoot);

            $this->assertStringContainsString('MATE-DISCOVER-RAN', $output);
        } finally {
            $this->removeDirectory($fixtureRoot);
        }
    }

    public function testSuggestsInitWithConfiguredBinDir()
    {
        $fixtureRoot = $this->createFixtureProject(['bin-dir' => 'bin']);

        try {
            $output = $this->runPluginInFixture($fixtureRoot, $fixtureRoot);

            $this->assertStringContainsString('bin/mate init', $output);
            $this->assertStringNotContainsString('vendor/bin/mate init', $output);
        } finally {
            $this->removeDirectory($fixtureRoot);
        }
    }

    /**
     * Inside a Composer run InstalledVersions describes Composer, so the root must come from the working directory.
     */
    public function testResolvesRootWhenAutoloaderBelongsToAnotherPackage()
    {
        $hostRoot = $this->createFixtureProject();
        $projectRoot = $this->createInitializedProject();

        try {
            $output = $this->runPluginInFixture($hostRoot, $projectRoot);

            $this->assertStringContainsString('MATE-DISCOVER-RAN', $output);
            $this->assertStringNotContainsString('vendor/bin/mate init', $output);
        } finally {
            $this->removeDirectory($hostRoot);
            $this->removeDirectory($projectRoot);
        }
    }

    /**
     * The COMPOSER env var can point outside the working directory, and the root follows that file.
     */
    public function testResolvesRootFromComposerEnvironmentVariable()
    {
        $hostRoot = $this->createFixtureProject();
        $projectRoot = $this->createInitializedProject();

        try {
            $unrelatedCwd = $hostRoot.'/nested/unrelated/cwd';
            mkdir($unrelatedCwd, 0755, true);

            $output = $this->runPluginInFixture($hostRoot, $unrelatedCwd, $projectRoot.'/composer.json');

            $this->assertStringContainsString('MATE-DISCOVER-RAN', $output);
            $this->assertStringNotContainsString('vendor/bin/mate init', $output);
        } finally {
            $this->removeDirectory($hostRoot);
            $this->removeDirectory($projectRoot);
        }
    }

    /**
     * The plugin only looks for mate/extensions.php and vendor/bin/mate under the root.
     */
    private function createInitializedProject(): string
    {
        $projectRoot = sys_get_temp_dir().'/mate-plugin-project-'.uniqid();
        mkdir($projectRoot.'/mate', 0755, true);
        mkdir($projectRoot.'/vendor/bin', 0755, true);

        file_put_contents($projectRoot.'/composer.json', json_encode(['name' => 'fixture/mate-plugin-project']));
        file_put_contents($projectRoot.'/mate/extensions.php', "<?php\nreturn [];\n");
        file_put_contents($projectRoot.'/vendor/bin/mate', "#!/usr/bin/env php\n<?php\necho 'MATE-DISCOVER-RAN';\n");

        return $projectRoot;
    }

    /**
     * Requires only composer/composer, so the fixture's own autoloader is the one InstalledVersions sees.
     *
     * @param array<string, mixed> $config
     */
    private function createFixtureProject(array $config = []): string
    {
        $fixtureRoot = sys_get_temp_dir().'/mate-plugin-test-'.uniqid();
        mkdir($fixtureRoot, 0755, true);

        $composerJson = [
            'name' => 'fixture/mate-plugin-root-detection',
            'require' => ['composer/composer' => '^2'],
        ];
        if ([] !== $config) {
            $composerJson['config'] = $config;
        }
        file_put_contents($fixtureRoot.'/composer.json', json_encode($composerJson));

        $process = proc_open(
            ['composer', 'install', '--no-interaction', '--no-progress', '--no-scripts', '-q'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $fixtureRoot,
        );
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if (0 !== $exitCode) {
            $this->removeDirectory($fixtureRoot);
            $this->fail('Could not install the composer/composer fixture dependency.');
        }

        return $fixtureRoot;
    }

    private function runPluginInFixture(string $fixtureRoot, string $cwd, ?string $composerFile = null): string
    {
        $runner = $fixtureRoot.'/run-plugin.php';
        $pluginSource = realpath(__DIR__.'/../src/MatePlugin.php');

        file_put_contents($runner, <<<PHP
            <?php
            require '{$fixtureRoot}/vendor/autoload.php';
            require '{$pluginSource}';

            \$io = new Composer\IO\BufferIO();
            \$composer = new Composer\Composer();
            \$composerFile = getenv('COMPOSER') ?: 'composer.json';
            \$rootDir = dirname(realpath(\$composerFile) ?: \$composerFile);
            \$composerConfig = json_decode(file_get_contents(\$composerFile), true)['config'] ?? [];
            \$config = new Composer\Config(false, \$rootDir);
            \$config->merge(['config' => \$composerConfig]);
            \$composer->setConfig(\$config);
            \$plugin = new Symfony\AI\Mate\ComposerPlugin\MatePlugin();
            \$plugin->activate(\$composer, \$io);
            \$plugin->onPostInstallOrUpdate(new Composer\Script\Event('post-install-cmd', \$composer, \$io));

            echo \$io->getOutput();
            PHP);

        $env = getenv();
        unset($env['COMPOSER']);
        if (null !== $composerFile) {
            $env['COMPOSER'] = $composerFile;
        }

        $process = proc_open(
            [\PHP_BINARY, $runner],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
            $env,
        );

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return $output;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }

        rmdir($dir);
    }
}
