<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class MateBinaryTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/mate-binary-test-'.uniqid();
        mkdir($this->projectDir.'/vendor', 0755, true);
        mkdir($this->projectDir.'/mate', 0755, true);

        // The binary derives the project root from the autoloader it finds, so the
        // project needs its own autoloader that hands over to the one of this package.
        file_put_contents(
            $this->projectDir.'/vendor/autoload.php',
            '<?php require '.var_export(\dirname(__DIR__, 2).'/vendor/autoload.php', true).';'
        );
        file_put_contents($this->projectDir.'/mate/extensions.php', "<?php\nreturn [;\n");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    public function testDiscoverInComposerModeSucceedsWhenTheContainerCannotBoot()
    {
        $process = $this->runMate(['discover', '--composer']);

        $this->assertSame(0, $process->getExitCode());
        $this->assertStringContainsString('Extension discovery failed', $process->getErrorOutput());
    }

    public function testDiscoverWithoutComposerModeFailsWhenTheContainerCannotBoot()
    {
        $process = $this->runMate(['discover']);

        $this->assertNotSame(0, $process->getExitCode());
    }

    public function testOtherCommandsFailWhenTheContainerCannotBoot()
    {
        $process = $this->runMate(['tools:list', '--composer']);

        $this->assertNotSame(0, $process->getExitCode());
    }

    /**
     * @param list<string> $arguments
     */
    private function runMate(array $arguments): Process
    {
        $process = new Process([\PHP_BINARY, \dirname(__DIR__, 2).'/bin/mate.php', ...$arguments], $this->projectDir);
        $process->run();

        return $process;
    }
}
