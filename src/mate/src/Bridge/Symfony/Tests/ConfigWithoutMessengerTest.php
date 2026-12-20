<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Bridge\Symfony\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class ConfigWithoutMessengerTest extends TestCase
{
    public function testContainerCompilesWithoutSymfonyMessenger()
    {
        $php = (new PhpExecutableFinder())->find();
        $this->assertNotFalse($php);

        $process = new Process([$php, __DIR__.'/Fixtures/compile-without-messenger.php']);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $this->assertSame('compiled', $process->getOutput());
    }
}
