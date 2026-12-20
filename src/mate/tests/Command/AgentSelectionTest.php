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

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Mate\Agent\AgentInstructionsAggregator;
use Symfony\AI\Mate\Agent\AgentInstructionsMaterializer;
use Symfony\AI\Mate\App;
use Symfony\AI\Mate\Command\InitCommand;
use Symfony\AI\Mate\Container\ContainerFactory;
use Symfony\AI\Mate\Runtime\InvocationPhpVersionProbe;
use Symfony\AI\Mate\Tests\Skill\SkillFixtureTrait;
use Symfony\Component\Console\Command\Command;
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
        $logger = new NullLogger();
        $aggregator = new AgentInstructionsAggregator($this->tempDir, [], $logger);
        $materializer = new AgentInstructionsMaterializer($this->tempDir, $aggregator, $logger);
        $probe = new InvocationPhpVersionProbe(null, static fn (array $command): ?string => null);

        $command = new InitCommand($this->tempDir, $materializer, $probe);
        $tester = new CommandTester($command);

        // Invocation, then agents.
        $tester->setInputs(['vendor/bin/mate', 'claude']);
        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Which coding agents should Mate set up', $tester->getDisplay());

        $config = file_get_contents($this->tempDir.'/mate/config.php');
        $this->assertIsString($config);
        $this->assertStringContainsString("->set('mate.agents', ['claude'])", $config);
    }

    public function testInitDefaultsToBothAgentTargets()
    {
        $logger = new NullLogger();
        $aggregator = new AgentInstructionsAggregator($this->tempDir, [], $logger);
        $materializer = new AgentInstructionsMaterializer($this->tempDir, $aggregator, $logger);
        $probe = new InvocationPhpVersionProbe(null, static fn (array $command): ?string => null);

        $command = new InitCommand($this->tempDir, $materializer, $probe);
        $tester = new CommandTester($command);
        $tester->execute([]);

        $config = file_get_contents($this->tempDir.'/mate/config.php');
        $this->assertIsString($config);
        $this->assertStringContainsString("->set('mate.agents', ['agents', 'claude'])", $config);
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
     * @param list<string> $agents
     */
    private function scaffoldProject(array $agents): void
    {
        file_put_contents($this->tempDir.'/composer.json', json_encode([
            'name' => 'test/project',
            'extra' => [
                'ai-mate' => [
                    'extension' => false,
                    'scan-dirs' => ['mate/src'],
                    'includes' => ['mate/config.php'],
                    'skills' => ['skills'],
                ],
            ],
        ], \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR));

        mkdir($this->tempDir.'/mate', 0755, true);
        mkdir($this->tempDir.'/vendor/composer', 0755, true);
        file_put_contents($this->tempDir.'/vendor/composer/installed.json', json_encode(['packages' => []], \JSON_THROW_ON_ERROR));
        $this->writeConfig($agents);
        $this->createSkill($this->tempDir.'/skills', 'demo', 'Inspect the runtime when the tests fail.');
    }

    /**
     * @param list<string> $agents
     */
    private function writeConfig(array $agents): void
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
