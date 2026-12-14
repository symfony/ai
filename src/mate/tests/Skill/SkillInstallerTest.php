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

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Mate\Skill\Linker;
use Symfony\AI\Mate\Skill\LinkerInterface;
use Symfony\AI\Mate\Skill\Model\DiscoveredSkill;
use Symfony\AI\Mate\Skill\SkillContentHasher;
use Symfony\AI\Mate\Skill\SkillDiscovery;
use Symfony\AI\Mate\Skill\SkillFrontmatter;
use Symfony\AI\Mate\Skill\SkillInstaller;
use Symfony\AI\Mate\Skill\SkillStateRepository;
use Symfony\AI\Mate\Tests\Skill\Double\FailingLinker;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class SkillInstallerTest extends TestCase
{
    use SkillFixtureTrait;

    private string $rootDir;

    protected function setUp(): void
    {
        $this->rootDir = sys_get_temp_dir().'/mate-skill-installer-'.uniqid();
        mkdir($this->rootDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->rootDir);
    }

    public function testManagedSkillIsCopiedAndRecordsFacts()
    {
        $this->createSkill($this->rootDir.'/vendor/vendor/pkg-a/skills', 'system-information', 'Inspect the runtime environment when diagnosing a version-specific problem.');

        $result = $this->installer()->install($this->discover());

        $this->assertSame(['mate-system-information'], $result->installed);
        $this->assertSame(['mate-system-information'], $result->active);
        $this->assertSame(['mate-system-information' => 'managed'], $result->states);

        $agentsSkill = $this->rootDir.'/.agents/skills/mate-system-information';
        $this->assertDirectoryExists($agentsSkill);
        $this->assertFalse(is_link($agentsSkill), 'The canonical copy must be a real directory, never a symlink into vendor/.');

        $mirror = $this->rootDir.'/.claude/skills/mate-system-information';
        $this->assertTrue(is_link($mirror));
        $this->assertSame('../../.agents/skills/mate-system-information', readlink($mirror));

        $state = $this->state('vendor/pkg-a', 'system-information');
        $this->assertSame('managed', $state['state']);
        $this->assertSame('vendor/vendor/pkg-a/skills/system-information', $state['source']);
        $this->assertStringStartsWith('sha256:', (string) $state['source_hash']);
        $this->assertStringStartsWith('sha256:', (string) $state['hash']);
        $this->assertSame([
            '.agents/skills/mate-system-information',
            '.claude/skills/mate-system-information',
        ], $state['targets']);
    }

    public function testFrontmatterNameIsRewrittenToInstalledName()
    {
        $this->createSkill($this->rootDir.'/vendor/vendor/pkg-a/skills', 'system-information', 'Inspect the runtime environment when diagnosing a version-specific problem.');

        $this->installer()->install($this->discover());

        $content = file_get_contents($this->rootDir.'/.agents/skills/mate-system-information/SKILL.md');
        $this->assertIsString($content);
        $this->assertStringContainsString('name: mate-system-information', $content);

        // The vendor source is never touched.
        $source = file_get_contents($this->rootDir.'/vendor/vendor/pkg-a/skills/system-information/SKILL.md');
        $this->assertIsString($source);
        $this->assertStringContainsString('name: system-information', $source);
    }

    public function testReinstallIsIdempotent()
    {
        $this->createSkill($this->rootDir.'/vendor/vendor/pkg-a/skills', 'system-information', 'Inspect the runtime environment when diagnosing a version-specific problem.');

        $this->installer()->install($this->discover());
        $afterFirst = file_get_contents($this->rootDir.'/mate/extensions.php');

        $second = $this->installer()->install($this->discover());

        $this->assertSame([], $second->installed);
        $this->assertSame([], $second->removed);
        $this->assertSame(['mate-system-information'], $second->active);
        $this->assertSame($afterFirst, file_get_contents($this->rootDir.'/mate/extensions.php'));
    }

    public function testHandEditedTargetIsRebuilt()
    {
        $this->createSkill($this->rootDir.'/vendor/vendor/pkg-a/skills', 'system-information', 'Inspect the runtime environment when diagnosing a version-specific problem.', 'ORIGINAL');
        $this->installer()->install($this->discover());

        $installedFile = $this->rootDir.'/.agents/skills/mate-system-information/SKILL.md';
        file_put_contents($installedFile, "---\nname: mate-system-information\ndescription: tampered\n---\n\nTAMPERED");

        $this->installer()->install($this->discover());

        $content = file_get_contents($installedFile);
        $this->assertIsString($content);
        $this->assertStringContainsString('ORIGINAL', $content);
        $this->assertStringNotContainsString('TAMPERED', $content);
    }

    public function testSourceChangeTriggersRebuild()
    {
        $skillsDir = $this->rootDir.'/vendor/vendor/pkg-a/skills';
        $this->createSkill($skillsDir, 'system-information', 'Inspect the runtime environment when diagnosing a version-specific problem.', 'FIRST');
        $this->installer()->install($this->discover());
        $firstHash = $this->state('vendor/pkg-a', 'system-information')['source_hash'];

        $this->createSkill($skillsDir, 'system-information', 'Inspect the runtime environment when diagnosing a version-specific problem.', 'SECOND');
        $this->installer()->install($this->discover());

        $content = file_get_contents($this->rootDir.'/.agents/skills/mate-system-information/SKILL.md');
        $this->assertIsString($content);
        $this->assertStringContainsString('SECOND', $content);
        $this->assertNotSame($firstHash, $this->state('vendor/pkg-a', 'system-information')['source_hash']);
    }

    public function testClaudeMirrorFallsBackToCopyWhenLinkerFails()
    {
        $this->createSkill($this->rootDir.'/vendor/vendor/pkg-a/skills', 'system-information', 'Inspect the runtime environment when diagnosing a version-specific problem.');

        $result = $this->installer(new FailingLinker())->install($this->discover());

        $mirror = $this->rootDir.'/.claude/skills/mate-system-information';
        $this->assertFalse(is_link($mirror));
        $this->assertDirectoryExists($mirror);
        $this->assertFileExists($mirror.'/SKILL.md');
        $this->assertCount(1, $result->notices);
        $this->assertStringContainsString('symlinks are unavailable', $result->notices[0]);
    }

    public function testMirrorPointingElsewhereIsRelinked()
    {
        $this->createSkill($this->rootDir.'/vendor/vendor/pkg-a/skills', 'system-information', 'Inspect the runtime environment when diagnosing a version-specific problem.');
        $this->installer()->install($this->discover());

        mkdir($this->rootDir.'/elsewhere', 0777, true);
        $mirror = $this->rootDir.'/.claude/skills/mate-system-information';
        unlink($mirror);
        symlink('../../elsewhere', $mirror);

        $this->installer()->install($this->discover());

        $this->assertSame('../../.agents/skills/mate-system-information', readlink($mirror));
    }

    /**
     * Projects link .claude/skills to .agents/skills so both agents read one folder. Mirroring there
     * deleted the copy and left a link pointing at itself, which an earlier install may have left behind.
     */
    public function testClaudeSkillsLinkedToAgentsSkillsKeepsTheCopy()
    {
        $this->createSkill($this->rootDir.'/vendor/vendor/pkg-a/skills', 'system-information', 'Inspect the runtime environment when diagnosing a version-specific problem.');
        mkdir($this->rootDir.'/.agents/skills', 0777, true);
        mkdir($this->rootDir.'/.claude', 0777, true);
        symlink('../.agents/skills', $this->rootDir.'/.claude/skills');
        symlink('../../.agents/skills/mate-system-information', $this->rootDir.'/.agents/skills/mate-system-information');

        $installer = $this->installer();
        $installer->install($this->discover());

        $agentsSkill = $this->rootDir.'/.agents/skills/mate-system-information';
        $this->assertFalse(is_link($agentsSkill));
        $this->assertFileExists($agentsSkill.'/SKILL.md');
        $this->assertStringStartsWith('sha256:', (string) $this->state('vendor/pkg-a', 'system-information')['hash']);
        $this->assertSame('linked', $installer->mirrorState('mate-system-information'));

        $this->assertSame([], $this->installer()->install($this->discover())->updated);
    }

    public function testVanishedSkillIsAutoPruned()
    {
        $this->createSkill($this->rootDir.'/vendor/vendor/pkg-a/skills', 'system-information', 'Inspect the runtime environment when diagnosing a version-specific problem.');
        $this->installer()->install($this->discover());

        $this->removeDirectory($this->rootDir.'/vendor/vendor/pkg-a');

        $result = $this->installer()->install($this->discover());

        $this->assertSame(['mate-system-information'], $result->removed);
        $this->assertSame([], $result->active);
        $this->assertDirectoryDoesNotExist($this->rootDir.'/.agents/skills/mate-system-information');
        $this->assertFalse(is_link($this->rootDir.'/.claude/skills/mate-system-information'));

        $config = (new SkillStateRepository($this->rootDir))->read();
        $this->assertArrayNotHasKey('skills', $config['vendor/pkg-a'] ?? []);
    }

    public function testDisabledSkillRemovesTargetsAndRecordsDisabledState()
    {
        $this->createSkill($this->rootDir.'/vendor/vendor/pkg-a/skills', 'system-information', 'Inspect the runtime environment when diagnosing a version-specific problem.');
        $this->installer()->install($this->discover());

        (new SkillStateRepository($this->rootDir))->setEnabled('vendor/pkg-a', 'system-information', false);

        $result = $this->installer()->install($this->discover());

        $this->assertSame([], $result->active);
        $this->assertDirectoryDoesNotExist($this->rootDir.'/.agents/skills/mate-system-information');
        $this->assertFalse(is_link($this->rootDir.'/.claude/skills/mate-system-information'));

        $state = $this->state('vendor/pkg-a', 'system-information');
        $this->assertSame('disabled', $state['state']);
        $this->assertSame([], $state['targets']);
        $this->assertNull($state['hash']);
    }

    public function testDisabledExtensionKeepsSkillOutOfGeneratedFolders()
    {
        $this->createSkill($this->rootDir.'/vendor/vendor/pkg-a/skills', 'system-information', 'Inspect the runtime environment when diagnosing a version-specific problem.');
        (new SkillStateRepository($this->rootDir))->write(['vendor/pkg-a' => ['enabled' => false]]);

        $result = $this->installer()->install($this->discover());

        $this->assertSame([], $result->active);
        $this->assertDirectoryDoesNotExist($this->rootDir.'/.agents/skills/mate-system-information');
    }

    public function testOverrideBuildsFromUserCopyAndLeavesItUntouched()
    {
        $this->createSkill($this->rootDir.'/vendor/vendor/pkg-a/skills', 'system-information', 'Inspect the vendor skill when diagnosing a version-specific problem.', 'VENDOR CONTENT');
        $this->createSkill($this->rootDir.'/mate/skills', 'system-information', 'Inspect the overridden skill when diagnosing a version-specific problem.', 'OVERRIDE CONTENT');
        (new SkillStateRepository($this->rootDir))->setMode('vendor/pkg-a', 'system-information', 'override');

        $result = $this->installer()->install($this->discover());

        $this->assertSame(['mate-system-information'], $result->active);
        $this->assertSame(['mate-system-information' => 'override'], $result->states);

        $generated = file_get_contents($this->rootDir.'/.agents/skills/mate-system-information/SKILL.md');
        $this->assertIsString($generated);
        $this->assertStringContainsString('OVERRIDE CONTENT', $generated);
        $this->assertStringNotContainsString('VENDOR CONTENT', $generated);

        // The override source is user-owned and must never be rewritten by the installer.
        $override = file_get_contents($this->rootDir.'/mate/skills/system-information/SKILL.md');
        $this->assertIsString($override);
        $this->assertStringContainsString('name: system-information', $override);

        $state = $this->state('vendor/pkg-a', 'system-information');
        $this->assertSame('override', $state['state']);
        $this->assertSame('mate/skills/system-information', $state['source']);
    }

    public function testOverrideWithMissingUserCopyIsSkipped()
    {
        $this->createSkill($this->rootDir.'/vendor/vendor/pkg-a/skills', 'system-information', 'Inspect the vendor skill when diagnosing a version-specific problem.');
        (new SkillStateRepository($this->rootDir))->setMode('vendor/pkg-a', 'system-information', 'override');

        $result = $this->installer()->install($this->discover());

        $this->assertArrayHasKey('mate-system-information', $result->skipped);
        $this->assertSame([], $result->active);
    }

    public function testGitignoreIsLeftAlone()
    {
        $this->createSkill($this->rootDir.'/vendor/vendor/pkg-a/skills', 'system-information', 'Inspect the runtime environment when diagnosing a version-specific problem.');
        file_put_contents($this->rootDir.'/.gitignore', "/vendor/\n");

        $this->installer()->install($this->discover());

        // The generated folders are plain copies and meant to be committed, so nothing is ignored.
        $this->assertSame("/vendor/\n", file_get_contents($this->rootDir.'/.gitignore'));
    }

    public function testStraysArePrunedOnInstall()
    {
        $this->createSkill($this->rootDir.'/vendor/vendor/pkg-a/skills', 'system-information', 'Inspect the runtime environment when diagnosing a version-specific problem.');
        mkdir($this->rootDir.'/.agents/skills/mate-left-over', 0777, true);
        mkdir($this->rootDir.'/.agents/skills/my-own-skill', 0777, true);

        $result = $this->installer()->install($this->discover());

        $this->assertContains('mate-left-over', $result->removed);
        $this->assertDirectoryDoesNotExist($this->rootDir.'/.agents/skills/mate-left-over');
        $this->assertDirectoryExists($this->rootDir.'/.agents/skills/my-own-skill');
    }

    /**
     * A skill that changes hands stays the same skill to the user, so the half of the entry they
     * own has to follow it. Otherwise moving a skill into the extension that declares its tools
     * would quietly re-enable one the user had disabled.
     */
    public function testMovingASkillToAnotherPackageKeepsTheUsersIntent()
    {
        $this->createSkill($this->rootDir.'/vendor/vendor/pkg-a/skills', 'system-information', 'Inspect the runtime environment when diagnosing a version-specific problem.');
        $this->installer()->install($this->discover());

        $repository = new SkillStateRepository($this->rootDir);
        $config = $repository->read();
        $config['vendor/pkg-a']['skills']['system-information']['enabled'] = false;
        $repository->write($config);
        $this->installer()->install($this->discover());

        $this->assertDirectoryDoesNotExist($this->rootDir.'/.agents/skills/mate-system-information');

        // The skill now ships from another package, as it does when it moves to the bridge that
        // declares its tools.
        mkdir($this->rootDir.'/vendor/vendor/pkg-b', 0777, true);
        rename($this->rootDir.'/vendor/vendor/pkg-a/skills', $this->rootDir.'/vendor/vendor/pkg-b/skills');

        $result = $this->installer()->install($this->discoverFromPkgB());

        $this->assertSame([], $result->installed, 'A skill the user disabled must not come back because its package changed.');
        $this->assertDirectoryDoesNotExist($this->rootDir.'/.agents/skills/mate-system-information');

        // A fresh repository: read() caches, so the instance used above still holds the old state.
        $config = (new SkillStateRepository($this->rootDir))->read();
        $this->assertArrayNotHasKey('skills', $config['vendor/pkg-a']);
        $this->assertFalse($config['vendor/pkg-b']['skills']['system-information']['enabled']);
    }

    public function testASkillFromANewPackageIsEnabledByDefault()
    {
        $this->createSkill($this->rootDir.'/vendor/vendor/pkg-b/skills', 'system-information', 'Inspect the runtime environment when diagnosing a version-specific problem.');

        $result = $this->installer()->install($this->discoverFromPkgB());

        $this->assertSame(['mate-system-information'], $result->installed);
    }

    public function testMaterializesTheInvocationIntoTheInstalledSkill()
    {
        $this->writeSourceSkill('demo', 'Run `##MATE_INVOCATION## tools:list` and then `vendor/bin/mate tools:call x`.');

        $this->installer(null, 'ddev exec vendor/bin/mate')->install($this->discover());

        $installed = (string) file_get_contents($this->rootDir.'/.agents/skills/mate-demo/SKILL.md');
        $this->assertStringContainsString('`ddev exec vendor/bin/mate tools:list`', $installed);
        $this->assertStringNotContainsString('##MATE_INVOCATION##', $installed);

        $this->assertStringContainsString('`ddev exec vendor/bin/mate tools:call x`', $installed);
    }

    public function testLeavesCommandsThatAlreadyNameTheirOwnSetupAlone()
    {
        $body = "Run `ddev exec vendor/bin/mate tools:list`, `./vendor/bin/mate tools:list` or `php vendor/bin/mate tools:list`.\n\n```\n$ vendor/bin/mate tools:list && vendor/bin/mate tools:call x\n```";
        $this->writeSourceSkill('demo', $body);

        $this->installer(null, 'ddev exec vendor/bin/mate')->install($this->discover());

        $installed = (string) file_get_contents($this->rootDir.'/.agents/skills/mate-demo/SKILL.md');
        $this->assertStringContainsString('`ddev exec vendor/bin/mate tools:list`, `./vendor/bin/mate tools:list` or `php vendor/bin/mate tools:list`', $installed);
        $this->assertStringContainsString('$ ddev exec vendor/bin/mate tools:list && ddev exec vendor/bin/mate tools:call x', $installed);
    }

    public function testLeavesPathsAndScriptsAlone()
    {
        $body = <<<'MD'
The binary lives at `vendor/bin/mate`.

["vendor/bin/mate", "tools:list"]
MATE="vendor/bin/mate"
[ -x "vendor/bin/mate" ]
ddev exec bash -c "vendor/bin/mate tools:list"
ddev exec \
  vendor/bin/mate tools:list
MD;
        $this->writeSourceSkill('demo', $body);
        $script = $this->sourceSkillDir('demo').'/scripts/run.sh';
        mkdir(\dirname($script));
        file_put_contents($script, "vendor/bin/mate tools:list\n");

        $this->installer(null, 'ddev exec vendor/bin/mate')->install($this->discover());

        $installedDir = $this->rootDir.'/.agents/skills/mate-demo';
        $this->assertStringContainsString($body, (string) file_get_contents($installedDir.'/SKILL.md'));
        $this->assertSame("vendor/bin/mate tools:list\n", file_get_contents($installedDir.'/scripts/run.sh'));
    }

    public function testReplacesThePlaceholderInScripts()
    {
        $this->writeSourceSkill('demo', 'See the script.');
        $script = $this->sourceSkillDir('demo').'/run.sh';
        file_put_contents($script, "##MATE_INVOCATION## tools:list\n");

        $this->installer(null, 'ddev exec vendor/bin/mate')->install($this->discover());

        $this->assertSame("ddev exec vendor/bin/mate tools:list\n", file_get_contents($this->rootDir.'/.agents/skills/mate-demo/run.sh'));
    }

    public function testMaterializesTheInvocationIntoEveryFileOfTheSkill()
    {
        $this->writeSourceSkill('demo', 'See reference.md.');
        file_put_contents($this->sourceSkillDir('demo').'/reference.md', "Run `##MATE_INVOCATION## tools:list`.\n");

        $this->installer(null, 'symfony php vendor/bin/mate')->install($this->discover());

        $reference = (string) file_get_contents($this->rootDir.'/.agents/skills/mate-demo/reference.md');
        $this->assertStringContainsString('`symfony php vendor/bin/mate tools:list`', $reference);
    }

    public function testChangingTheInvocationRebuildsTheInstalledSkill()
    {
        $this->writeSourceSkill('demo', 'Run `##MATE_INVOCATION## tools:list`.');

        $skills = $this->discover();
        $this->installer(null, 'vendor/bin/mate')->install($skills);

        $result = $this->installer(null, 'ddev exec vendor/bin/mate')->install($skills);

        $installed = (string) file_get_contents($this->rootDir.'/.agents/skills/mate-demo/SKILL.md');
        $this->assertStringContainsString('`ddev exec vendor/bin/mate tools:list`', $installed);
        $this->assertSame(['mate-demo'], $result->updated);
    }

    public function testReinstallingWithTheSameInvocationChangesNothing()
    {
        $this->writeSourceSkill('demo', 'Run `##MATE_INVOCATION## tools:list`.');

        $skills = $this->discover();
        $this->installer(null, 'ddev exec vendor/bin/mate')->install($skills);

        $result = $this->installer(null, 'ddev exec vendor/bin/mate')->install($skills);

        $this->assertSame([], $result->updated);
    }

    /**
     * @return array<string, mixed>
     */
    private function state(string $package, string $name): array
    {
        $config = (new SkillStateRepository($this->rootDir))->read();

        return $config[$package]['skills'][$name];
    }

    /**
     * @return list<DiscoveredSkill>
     */
    private function discover(): array
    {
        $discovery = new SkillDiscovery($this->rootDir, new SkillFrontmatter(), new NullLogger());

        return $discovery->discover([
            'vendor/pkg-a' => ['dirs' => [], 'includes' => [], 'skills' => ['vendor/vendor/pkg-a/skills']],
        ]);
    }

    /**
     * @return list<DiscoveredSkill>
     */
    private function discoverFromPkgB(): array
    {
        $discovery = new SkillDiscovery($this->rootDir, new SkillFrontmatter(), new NullLogger());

        return $discovery->discover([
            'vendor/pkg-b' => ['dirs' => [], 'includes' => [], 'skills' => ['vendor/vendor/pkg-b/skills']],
        ]);
    }

    private function sourceSkillDir(string $name): string
    {
        return $this->rootDir.'/vendor/vendor/pkg-a/skills/'.$name;
    }

    private function writeSourceSkill(string $name, string $body): void
    {
        $dir = $this->sourceSkillDir($name);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        file_put_contents($dir.'/SKILL.md', "---\nname: ".$name."\ndescription: >-\n  A skill used to check that the project's invocation reaches the installed copy.\n---\n\n# Demo\n\n".$body."\n");
    }

    private function installer(?LinkerInterface $linker = null, string $invocation = 'vendor/bin/mate'): SkillInstaller
    {
        return new SkillInstaller(
            $this->rootDir,
            new SkillStateRepository($this->rootDir),
            new SkillFrontmatter(),
            new SkillContentHasher(),
            $linker ?? new Linker(),
            new Filesystem(),
            new NullLogger(),
            $invocation,
        );
    }
}
