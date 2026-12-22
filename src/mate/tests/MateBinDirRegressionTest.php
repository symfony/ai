<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Mate\Agent\AgentInstructionsAggregator;
use Symfony\AI\Mate\Agent\AgentInstructionsMaterializer;
use Symfony\AI\Mate\Command\InitCommand;
use Symfony\AI\Mate\Container\ContainerFactory;
use Symfony\AI\Mate\Exception\HandlerNotWiredException;
use Symfony\AI\Mate\Invocation\HandlerInvoker;
use Symfony\AI\Mate\Runtime\InvocationPhpVersionProbe;
use Symfony\AI\Mate\Skill\Linker;
use Symfony\AI\Mate\Skill\Model\DiscoveredSkill;
use Symfony\AI\Mate\Skill\SkillContentHasher;
use Symfony\AI\Mate\Skill\SkillDiscovery;
use Symfony\AI\Mate\Skill\SkillFrontmatter;
use Symfony\AI\Mate\Skill\SkillInstaller;
use Symfony\AI\Mate\Skill\SkillStateRepository;
use Symfony\AI\Mate\Tests\Skill\SkillFixtureTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class MateBinDirRegressionTest extends TestCase
{
    use SkillFixtureTrait;

    private string $rootDir;

    protected function setUp(): void
    {
        $this->rootDir = sys_get_temp_dir().'/mate-bin-dir-regression-'.bin2hex(random_bytes(6));
        mkdir($this->rootDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->rootDir);
    }

    public function testDefaultInvocationUsesTheComposerBinDir()
    {
        file_put_contents($this->rootDir.'/composer.json', json_encode([
            'name' => 'acme/app',
            'config' => ['bin-dir' => 'bin'],
        ]));

        $container = (new ContainerFactory($this->rootDir))->create();

        $this->assertSame('bin/mate', $container->getParameter('mate.invocation'));
    }

    public function testGeneratedInstructionsUseTheConfiguredInvocation()
    {
        mkdir($this->rootDir.'/vendor/acme/ext', 0777, true);
        file_put_contents(
            $this->rootDir.'/vendor/acme/ext/INSTRUCTIONS.md',
            "# Acme\n\nRun `##MATE_INVOCATION## tools:call acme` and `vendor/bin/mate tools:list`.",
        );

        $logger = new NullLogger();
        $aggregator = new AgentInstructionsAggregator(
            $this->rootDir,
            ['acme/ext' => ['dirs' => [], 'includes' => [], 'skills' => [], 'instructions' => 'INSTRUCTIONS.md']],
            $logger,
            'bin/mate',
        );
        $materializer = new AgentInstructionsMaterializer($this->rootDir, $aggregator, $logger, 'bin/mate');

        $materializer->materializeForExtensions([
            'acme/ext' => ['dirs' => [], 'includes' => [], 'skills' => [], 'instructions' => 'INSTRUCTIONS.md'],
        ]);

        $instructions = (string) file_get_contents($this->rootDir.'/mate/AGENT_INSTRUCTIONS.md');
        $this->assertStringNotContainsString('vendor/bin/mate', $instructions);
        $this->assertStringContainsString('bin/mate tools:call acme', $instructions);
        $this->assertStringNotContainsString('##MATE_INVOCATION##', $instructions);

        $agents = (string) file_get_contents($this->rootDir.'/AGENTS.md');
        $this->assertStringNotContainsString('vendor/bin/mate', $agents);
        $this->assertStringContainsString('the binary lives at `bin/mate`', $agents);
    }

    public function testInitScaffoldsTheComposerBinDirInvocationIntoInstructions()
    {
        file_put_contents($this->rootDir.'/composer.json', json_encode([
            'name' => 'acme/app',
            'config' => ['bin-dir' => 'bin'],
        ]));

        $logger = new NullLogger();
        $aggregator = new AgentInstructionsAggregator($this->rootDir, [], $logger);
        $materializer = new AgentInstructionsMaterializer($this->rootDir, $aggregator, $logger, 'bin/mate');
        $probe = new InvocationPhpVersionProbe(null, static fn (array $command): ?string => null);
        $command = new InitCommand($this->rootDir, $materializer, $probe, 'bin/mate');
        $tester = new CommandTester($command);

        $tester->execute([]);

        $instructions = (string) file_get_contents($this->rootDir.'/mate/AGENT_INSTRUCTIONS.md');
        $this->assertStringNotContainsString('vendor/bin/mate', $instructions);
        $this->assertStringContainsString('bin/mate tools:list', $instructions);

        $config = (string) file_get_contents($this->rootDir.'/mate/config.php');
        $this->assertStringContainsString("'bin/mate'", $config);

        $agents = (string) file_get_contents($this->rootDir.'/AGENTS.md');
        $this->assertStringNotContainsString('vendor/bin/mate', $agents);
        $this->assertStringContainsString('bin/mate', $agents);
    }

    public function testHandlerInvokerErrorUsesTheConfiguredInvocation()
    {
        $container = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new \Symfony\AI\Mate\Exception\RuntimeException('Not found.');
            }

            public function has(string $id): bool
            {
                return false;
            }
        };
        $handler = new class {
            public function run(): void
            {
            }
        };

        $invoker = new HandlerInvoker($container, null, 'bin/mate');

        try {
            $invoker->call($handler::class, 'run', []);
            $this->fail('An unwired handler must throw.');
        } catch (HandlerNotWiredException $e) {
            $this->assertStringContainsString('Run "bin/mate discover"', $e->getMessage());
            $this->assertStringNotContainsString('vendor/bin/mate', $e->getMessage());
        }
    }

    public function testSkillInstallerRewritesCrossReferencesToInstalledNames()
    {
        $skillsDir = $this->rootDir.'/vendor/vendor/pkg-a/skills';
        $this->createSkill($skillsDir, 'system-information', 'Inspect versions when diagnosing dependencies.');
        $this->createSkill($skillsDir, 'php-environment-check', 'Check the PHP runtime when a tool fails.');
        file_put_contents(
            $skillsDir.'/system-information/SKILL.md',
            <<<'MD'
---
name: system-information
description: Use php-environment-check for the runtime itself.
---

See the `php-environment-check` skill and the already prefixed `mate-php-environment-check` skill.
MD,
        );

        $logger = new NullLogger();
        $frontmatter = new SkillFrontmatter();
        $installed = (new SkillInstaller(
            $this->rootDir,
            new SkillStateRepository($this->rootDir),
            $frontmatter,
            new SkillContentHasher(),
            new Linker(),
            new Filesystem(),
            $logger,
        ))->install($this->discoverSkills($skillsDir));

        $this->assertSame(['mate-php-environment-check', 'mate-system-information'], $installed->installed);

        $installedFile = (string) file_get_contents($this->rootDir.'/.agents/skills/mate-system-information/SKILL.md');
        $this->assertDoesNotMatchRegularExpression('/(?<![A-Za-z0-9_-])php-environment-check(?![A-Za-z0-9_-])/', $installedFile);
        $this->assertStringContainsString('mate-php-environment-check', $installedFile);
        $this->assertStringNotContainsString('mate-mate-php-environment-check', $installedFile);
    }

    public function testShippedSkillsReferenceOtherSkillsByInstalledName()
    {
        $skillsDirs = [
            __DIR__.'/../skills',
            __DIR__.'/../src/Bridge/Symfony/skills',
            __DIR__.'/../src/Bridge/Monolog/skills',
        ];

        $slugs = [];
        $files = [];
        foreach ($skillsDirs as $dir) {
            foreach (glob($dir.'/*', \GLOB_ONLYDIR) ?: [] as $skillDir) {
                $slug = basename($skillDir);
                $slugs[] = $slug;
                $file = $skillDir.'/SKILL.md';
                if (is_file($file)) {
                    $files[$slug] = $file;
                }
            }
        }

        $violations = [];
        foreach ($files as $slug => $file) {
            $content = (string) file_get_contents($file);
            $content = preg_replace('/^name:\s*.*$/m', '', $content, 1) ?? $content;
            foreach ($slugs as $candidate) {
                if (1 === preg_match('/(?<![A-Za-z0-9_-])'.preg_quote($candidate, '/').'(?![A-Za-z0-9_-])/', $content)) {
                    $violations[] = $slug.' references '.$candidate;
                }
            }
        }

        $this->assertSame([], $violations);
    }

    /**
     * @return list<DiscoveredSkill>
     */
    private function discoverSkills(string $skillsDir): array
    {
        $discovery = new SkillDiscovery($this->rootDir, new SkillFrontmatter(), new NullLogger());

        return $discovery->discover([
            'vendor/pkg-a' => [
                'dirs' => [],
                'includes' => [],
                'skills' => [substr($skillsDir, \strlen($this->rootDir) + 1)],
            ],
        ]);
    }
}
