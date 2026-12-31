<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Tests\Skill;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Mate\Agent\AgentSelection;
use Symfony\AI\Mate\Exception\InvalidArgumentException;
use Symfony\AI\Mate\Skill\Linker;
use Symfony\AI\Mate\Skill\Model\DiscoveredSkill;
use Symfony\AI\Mate\Skill\Model\SkillInstallResult;
use Symfony\AI\Mate\Skill\SkillContentHasher;
use Symfony\AI\Mate\Skill\SkillFrontmatter;
use Symfony\AI\Mate\Skill\SkillInstaller;
use Symfony\AI\Mate\Skill\SkillStateRepository;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class SkillInstallerAgentSelectionTest extends TestCase
{
    use SkillFixtureTrait;

    private const BOTH = ['claude', 'agents'];
    private const AGENTS_SKILL = '.agents/skills/mate-demo';
    private const CLAUDE_SKILL = '.claude/skills/mate-demo';

    private string $rootDir;

    protected function setUp(): void
    {
        $this->rootDir = sys_get_temp_dir().'/mate-agents-'.uniqid();
        mkdir($this->rootDir.'/mate', 0777, true);
        $this->createSkill($this->rootDir.'/source', 'demo', 'Use when testing the agent selection.');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->rootDir);
    }

    public function testClaudeOnlyGetsARealCopyAndNoAgentsFolder()
    {
        $this->install(['claude']);

        $this->assertFalse(is_link($this->rootDir.'/'.self::CLAUDE_SKILL));
        $this->assertFileExists($this->rootDir.'/'.self::CLAUDE_SKILL.'/SKILL.md');
        $this->assertDirectoryDoesNotExist($this->rootDir.'/.agents');

        $this->assertSame([], $this->install(['claude'])->updated);
    }

    public function testAgentsOnlyGetsNoClaudeFolder()
    {
        $this->install(['agents']);

        $this->assertFileExists($this->rootDir.'/'.self::AGENTS_SKILL.'/SKILL.md');
        $this->assertDirectoryDoesNotExist($this->rootDir.'/.claude');
        $this->assertSame([], $this->install(['agents'])->updated);
    }

    /**
     * @param list<string> $from
     * @param list<string> $to
     * @param list<string> $present
     * @param list<string> $absent
     */
    #[DataProvider('selectionChanges')]
    public function testChangingTheSelectionMovesTheSkillWithoutReportingItAsRemoved(array $from, array $to, array $present, array $absent)
    {
        $this->install($from);

        $result = $this->install($to);

        $this->assertSame([], $result->removed);
        $this->assertSame(['mate-demo'], $result->updated);
        foreach ($present as $path) {
            $this->assertFileExists($this->rootDir.'/'.$path.'/SKILL.md');
        }
        foreach ($absent as $path) {
            $this->assertDirectoryDoesNotExist($this->rootDir.'/'.$path);
        }
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, list<string>, list<string>}>
     */
    public static function selectionChanges(): iterable
    {
        yield 'both to claude' => [self::BOTH, ['claude'], [self::CLAUDE_SKILL], ['.agents']];
        yield 'both to agents' => [self::BOTH, ['agents'], [self::AGENTS_SKILL], ['.claude']];
        yield 'claude to both' => [['claude'], self::BOTH, [self::AGENTS_SKILL, self::CLAUDE_SKILL], []];
        yield 'agents to claude' => [['agents'], ['claude'], [self::CLAUDE_SKILL], ['.agents']];
    }

    public function testSkillsOfTheUserStayInADeselectedFolder()
    {
        $this->install(self::BOTH);
        $this->createSkill($this->rootDir.'/.agents/skills', 'own', 'Use when testing.');

        $this->install(['claude']);

        $this->assertFileExists($this->rootDir.'/.agents/skills/own/SKILL.md');
        $this->assertDirectoryDoesNotExist($this->rootDir.'/'.self::AGENTS_SKILL);
    }

    public function testDryRunAnnouncesTheCleanupAndWritesNothing()
    {
        $this->install(self::BOTH);

        $result = $this->install(['claude'], true);

        $this->assertSame(['mate-demo'], $result->updated);
        $this->assertSame([], $result->removed);
        $this->assertStringContainsString('.agents/skills/', implode("\n", $result->notices));
        $this->assertFileExists($this->rootDir.'/'.self::AGENTS_SKILL.'/SKILL.md');
        $this->assertTrue(is_link($this->rootDir.'/'.self::CLAUDE_SKILL));
    }

    /**
     * @param list<string> $agents
     */
    #[DataProvider('singleAgents')]
    public function testLinkedSkillFoldersKeepTheSkillWithOneAgent(array $agents, string $linked, string $folder)
    {
        mkdir($this->rootDir.'/'.$folder, 0777, true);
        mkdir(\dirname($this->rootDir.'/'.$linked), 0777, true);
        symlink('../'.$folder, $this->rootDir.'/'.$linked);

        $this->install($agents);
        $result = $this->install($agents);

        $this->assertSame([], $result->removed);
        $this->assertFileExists($this->rootDir.'/'.self::AGENTS_SKILL.'/SKILL.md');
        $this->assertFileExists($this->rootDir.'/'.self::CLAUDE_SKILL.'/SKILL.md');
    }

    /**
     * @return iterable<string, array{list<string>, string, string}>
     */
    public static function singleAgents(): iterable
    {
        foreach (['claude', 'agents'] as $agent) {
            yield $agent.', claude linked to agents' => [[$agent], '.claude/skills', '.agents/skills'];
            yield $agent.', agents linked to claude' => [[$agent], '.agents/skills', '.claude/skills'];
        }
    }

    /**
     * The state after pulling a changed selection.
     */
    #[DataProvider('pulledStateCommands')]
    public function testAMirrorLinkLeftByTheOldSelectionNeverEndsUpDangling(bool $prune)
    {
        $this->install(self::BOTH);
        $repository = new SkillStateRepository($this->rootDir);
        $config = $repository->read();
        $config['vendor/pkg']['skills']['demo']['targets'] = [self::CLAUDE_SKILL];
        $repository->write($config);

        if ($prune) {
            $this->assertSame([], $this->createInstaller(['claude'])->pruneStrays(false));
        } else {
            $this->install(['claude']);
            $this->assertFalse(is_link($this->rootDir.'/'.self::CLAUDE_SKILL));
            $this->assertDirectoryDoesNotExist($this->rootDir.'/.agents');
        }

        $this->assertFileExists($this->rootDir.'/'.self::CLAUDE_SKILL.'/SKILL.md');
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function pulledStateCommands(): iterable
    {
        yield 'install' => [false];
        yield 'prune' => [true];
    }

    #[DataProvider('danglingLinks')]
    public function testInstallsThroughALinkWhoseFolderDoesNotExistYet(string $link, string $target)
    {
        if (!is_dir(\dirname($this->rootDir.'/'.$link))) {
            mkdir(\dirname($this->rootDir.'/'.$link), 0777, true);
        }
        symlink($target, $this->rootDir.'/'.$link);

        $this->install(['claude']);

        $this->assertFileExists($this->rootDir.'/'.self::CLAUDE_SKILL.'/SKILL.md');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function danglingLinks(): iterable
    {
        yield 'skills folder' => ['.claude/skills', '../.agents/skills'];
        yield 'whole folder' => ['.claude', '.agents'];
    }

    public function testKeepsTheFolderBehindALinkWhenTheLastSkillGoes()
    {
        mkdir($this->rootDir.'/.agents/skills', 0777, true);
        mkdir($this->rootDir.'/.claude');
        symlink('../.agents/skills', $this->rootDir.'/.claude/skills');
        $this->install(['claude']);

        $this->createInstaller(['claude'])->install([]);

        $this->assertDirectoryExists($this->rootDir.'/.agents/skills');
    }

    #[DataProvider('invalidSelections')]
    public function testInvalidSelectionIsRejected(mixed $agents)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('mate.agents');

        $this->install($agents);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidSelections(): iterable
    {
        yield 'empty' => [[]];
        yield 'string' => ['claude'];
        yield 'typo' => [['calude']];
    }

    private function createInstaller(mixed $agents): SkillInstaller
    {
        return new SkillInstaller($this->rootDir, new SkillStateRepository($this->rootDir), new SkillFrontmatter(), new SkillContentHasher(), new Linker(), new Filesystem(), new NullLogger(), 'vendor/bin/mate', new AgentSelection($agents));
    }

    private function install(mixed $agents, bool $dryRun = false): SkillInstallResult
    {
        return $this->createInstaller($agents)->install([
            new DiscoveredSkill('vendor/pkg', 'demo', 'mate-demo', 'source/demo', $this->rootDir.'/source/demo', 'Demo'),
        ], $dryRun);
    }
}
