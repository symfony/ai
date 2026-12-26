<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Mate\Agent\AgentInstructionsAggregator;
use Symfony\AI\Mate\Agent\AgentInstructionsMaterializer;
use Symfony\AI\Mate\App;
use Symfony\AI\Mate\Command\InitCommand;
use Symfony\AI\Mate\Container\ContainerFactory;
use Symfony\AI\Mate\Exception\ContainerCompilationException;
use Symfony\AI\Mate\Runtime\InvocationPhpVersionProbe;
use Symfony\AI\Mate\Tests\Skill\SkillFixtureTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @author Symfony Community
 */
final class AgentSelectionTest extends TestCase
{
    use SkillFixtureTrait;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir().'/mate-agent-selection-'.uniqid();
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testInitAsksForAgentsAndStoresTheAnswerInConfig()
    {
        $tester = $this->initTester();
        $tester->setInputs(['vendor/bin/mate', 'claude']);
        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Which coding agents should Mate set up', $tester->getDisplay());

        $config = file_get_contents($this->tempDir.'/mate/config.php');
        $this->assertIsString($config);
        $this->assertStringContainsString("->set('mate.agents', ['claude'])", $config);
    }

    public function testInitAsksAgainAfterInvalidTargets()
    {
        $tester = $this->initTester();
        $tester->setInputs(['vendor/bin/mate', 'calude', 'claude, cursor', 'claude']);
        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame(3, substr_count($tester->getDisplay(), 'Which coding agents should Mate set up?'));
        $this->assertStringContainsString('The "mate.agents" parameter', $tester->getDisplay());

        $config = file_get_contents($this->tempDir.'/mate/config.php');
        $this->assertIsString($config);
        $this->assertStringContainsString("->set('mate.agents', ['claude'])", $config);
    }

    public function testInitWithInvalidTargetAndNoFurtherInputDoesNotWriteConfig()
    {
        $tester = $this->initTester();
        $tester->setInputs(['vendor/bin/mate', 'calude']);

        $this->expectException(MissingInputException::class);

        try {
            $tester->execute([]);
        } finally {
            $this->assertFileDoesNotExist($this->tempDir.'/mate/config.php');
        }
    }

    public function testInitDefaultsToBothAgentTargetsForBlankAnswer()
    {
        $tester = $this->initTester();
        $tester->setInputs(['vendor/bin/mate', '']);
        $tester->execute([]);

        $config = file_get_contents($this->tempDir.'/mate/config.php');
        $this->assertIsString($config);
        $this->assertStringContainsString("->set('mate.agents', ['agents', 'claude'])", $config);
    }

    public function testNonInteractiveInitDefaultsToBothAgentTargets()
    {
        $tester = $this->initTester();
        $tester->execute([], ['interactive' => false]);

        $this->assertStringNotContainsString('Which coding agents should Mate set up?', $tester->getDisplay());

        $config = file_get_contents($this->tempDir.'/mate/config.php');
        $this->assertIsString($config);
        $this->assertStringContainsString("->set('mate.agents', ['agents', 'claude'])", $config);
    }

    public function testInitKeepsExistingAgentSelection()
    {
        $this->scaffoldProject(['claude']);
        $config = file_get_contents($this->tempDir.'/mate/config.php');
        $this->assertIsString($config);

        $tester = new CommandTester($this->command('init'));
        $tester->setInputs(['no']);
        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringNotContainsString('Which coding agents should Mate set up?', $tester->getDisplay());
        $this->assertStringEqualsFile($this->tempDir.'/mate/config.php', $config);
    }

    public function testDiscoverDefaultsToBothTargetsWhenConfigDoesNotSetThem()
    {
        $this->scaffoldProject();

        $tester = new CommandTester($this->discoverCommand());
        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertFileExists($this->tempDir.'/.agents/skills/mate-demo/SKILL.md');
        $this->assertFileExists($this->tempDir.'/.claude/skills/mate-demo/SKILL.md');
    }

    #[DataProvider('invalidAgentSelections')]
    public function testDiscoverRejectsInvalidConfiguredAgentTargets(mixed $agents)
    {
        $this->scaffoldProject(['agents']);
        $this->writeConfig($agents);

        $this->expectException(ContainerCompilationException::class);
        $this->expectExceptionMessage('The "mate.agents" parameter must be a non-empty list containing only "agents" and "claude".');

        try {
            (new CommandTester($this->discoverCommand()))->execute([]);
        } finally {
            $this->assertDirectoryDoesNotExist($this->tempDir.'/.agents');
            $this->assertDirectoryDoesNotExist($this->tempDir.'/.claude');
        }
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidAgentSelections(): iterable
    {
        yield 'typo' => [['calude']];
        yield 'valid and invalid' => [['agents', 'calude']];
        yield 'alias' => [['codex']];
        yield 'associative array' => [['claude' => true]];
        yield 'comma-separated entry' => [['agents,claude']];
        yield 'empty list' => [[]];
        yield 'plain string' => ['claude'];
        yield 'null' => [null];
    }

    public function testDiscoverInstallsSkillsOnlyForClaudeWhenOnlyClaudeIsConfigured()
    {
        $this->scaffoldProject(['claude']);

        $tester = new CommandTester($this->discoverCommand());
        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertDirectoryExists($this->tempDir.'/.claude/skills/mate-demo');
        $this->assertFileExists($this->tempDir.'/.claude/skills/mate-demo/SKILL.md');
        $this->assertDirectoryDoesNotExist($this->tempDir.'/.agents/skills/mate-demo');
        $this->assertDirectoryDoesNotExist($this->tempDir.'/.agents');
    }

    public function testDiscoverDoesNotMirrorSkillsIntoClaudeWhenClaudeIsNotConfigured()
    {
        $this->scaffoldProject(['agents']);

        $tester = new CommandTester($this->discoverCommand());
        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertDirectoryExists($this->tempDir.'/.agents/skills/mate-demo');
        $this->assertFileExists($this->tempDir.'/.agents/skills/mate-demo/SKILL.md');
        $this->assertDirectoryDoesNotExist($this->tempDir.'/.claude/skills/mate-demo');
        $this->assertDirectoryDoesNotExist($this->tempDir.'/.claude');
    }

    #[DataProvider('linkedSkillLayouts')]
    public function testDiscoverKeepsSkillsInLinkedFoldersWithASingleTarget(string $agent, string $realDirectory, string $linkedDirectory)
    {
        $this->scaffoldProject([$agent]);
        mkdir($this->tempDir.'/'.$realDirectory.'/skills/mate-stale', 0755, true);
        mkdir($this->tempDir.'/'.$realDirectory.'/skills/user-skill', 0755, true);
        mkdir($this->tempDir.'/'.$linkedDirectory, 0755, true);
        symlink('../'.$realDirectory.'/skills', $this->tempDir.'/'.$linkedDirectory.'/skills');

        $tester = new CommandTester($this->discoverCommand());
        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertFileExists($this->tempDir.'/.agents/skills/mate-demo/SKILL.md');
        $this->assertFileExists($this->tempDir.'/.claude/skills/mate-demo/SKILL.md');
        $this->assertDirectoryDoesNotExist($this->tempDir.'/'.$realDirectory.'/skills/mate-stale');
        $this->assertDirectoryExists($this->tempDir.'/'.$realDirectory.'/skills/user-skill');
        $this->assertTrue(is_link($this->tempDir.'/'.$linkedDirectory.'/skills'));

        $expectedTargets = ['.'.$agent.'/skills/mate-demo'];
        $config = include $this->tempDir.'/mate/extensions.php';
        $this->assertIsArray($config);
        $this->assertSame($expectedTargets, $config['_custom']['skills']['demo']['targets']);

        $second = new CommandTester($this->discoverCommand());
        $second->execute([]);

        $this->assertSame(Command::SUCCESS, $second->getStatusCode());
        $this->assertFileExists($this->tempDir.'/.agents/skills/mate-demo/SKILL.md');
        $this->assertFileExists($this->tempDir.'/.claude/skills/mate-demo/SKILL.md');
        $this->assertStringNotContainsString('Removed', $second->getDisplay());
        $this->assertStringNotContainsString('Installed', $second->getDisplay());

        $validate = new CommandTester($this->command('skills:validate'));
        $validate->execute([]);
        $this->assertSame(Command::SUCCESS, $validate->getStatusCode());
        $this->assertStringContainsString('All 1 skill(s) are valid.', $validate->getDisplay());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function linkedSkillLayouts(): iterable
    {
        yield 'agents, Claude links to agents' => ['agents', '.agents', '.claude'];
        yield 'Claude, Claude links to agents' => ['claude', '.agents', '.claude'];
        yield 'agents, agents links to Claude' => ['agents', '.claude', '.agents'];
        yield 'Claude, agents links to Claude' => ['claude', '.claude', '.agents'];
    }

    public function testDiscoverSwitchesSkillTargetsWhenTheConfiguredAgentsChange()
    {
        $this->scaffoldProject(['agents', 'claude']);

        (new CommandTester($this->command('discover')))->execute([]);
        $this->assertTrue(is_link($this->tempDir.'/.claude/skills/mate-demo'));

        $this->writeConfig(['claude']);
        (new CommandTester($this->command('discover')))->execute([]);

        $this->assertDirectoryDoesNotExist($this->tempDir.'/.agents/skills/mate-demo');
        $this->assertDirectoryExists($this->tempDir.'/.claude/skills/mate-demo');
        $this->assertFalse(is_link($this->tempDir.'/.claude/skills/mate-demo'));
        $this->assertFileExists($this->tempDir.'/.claude/skills/mate-demo/SKILL.md');

        $config = include $this->tempDir.'/mate/extensions.php';
        $this->assertIsArray($config);
        $this->assertSame(['.claude/skills/mate-demo'], $config['_custom']['skills']['demo']['targets']);

        $validateTester = new CommandTester($this->command('skills:validate'));
        $validateTester->execute([]);
        $this->assertSame(Command::SUCCESS, $validateTester->getStatusCode());
        $this->assertStringContainsString('All 1 skill(s) are valid.', $validateTester->getDisplay());
    }

    /**
     * @param array<array-key, mixed>|null $agents
     */
    private function scaffoldProject(?array $agents = null): void
    {
        file_put_contents($this->tempDir.'/composer.json', json_encode([
            'name' => 'test/project',
            'extra' => [
                'ai-mate' => [
                    'extension' => false,
                    'scan-dirs' => ['mate/src'],
                    'includes' => null === $agents ? [] : ['mate/config.php'],
                    'skills' => ['skills'],
                ],
            ],
        ], \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR));

        mkdir($this->tempDir.'/mate', 0755, true);
        mkdir($this->tempDir.'/vendor/composer', 0755, true);
        file_put_contents($this->tempDir.'/vendor/composer/installed.json', json_encode(['packages' => []], \JSON_THROW_ON_ERROR));
        if (null !== $agents) {
            $this->writeConfig($agents);
        }
        $this->createSkill($this->tempDir.'/skills', 'demo', 'Inspect the runtime when the tests fail.');
    }

    private function writeConfig(mixed $agents): void
    {
        $agentsExport = var_export($agents, true);
        file_put_contents($this->tempDir.'/mate/config.php', <<<PHP
            <?php

            use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

            return static function (ContainerConfigurator \$container): void {
                \$container->parameters()
                    ->set('mate.agents', {$agentsExport})
                    ->set('mate.php_version', null)
                ;
            };
            PHP);
    }

    private function initTester(): CommandTester
    {
        $logger = new NullLogger();
        $aggregator = new AgentInstructionsAggregator($this->tempDir, [], $logger);
        $materializer = new AgentInstructionsMaterializer($this->tempDir, $aggregator, $logger);
        $probe = new InvocationPhpVersionProbe(null, static fn (array $command): ?string => null);

        return new CommandTester(new InitCommand($this->tempDir, $materializer, $probe));
    }

    private function command(string $name): Command
    {
        $container = (new ContainerFactory($this->tempDir))->create();
        $application = App::build($container);
        $command = $application->find($name);

        return $command;
    }

    private function discoverCommand(): Command
    {
        return $this->command('discover');
    }
}
