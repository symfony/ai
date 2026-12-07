<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor\Tests;

trait FakeCliTrait
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/cursor-bridge-test-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->directory.'/*') ?: []);
        rmdir($this->directory);
    }

    private function createFakeCli(): string
    {
        $script = __DIR__.'/Fixtures/cursor-agent.php';

        if ('\\' === \DIRECTORY_SEPARATOR) {
            $binary = $this->directory.'/fake.cmd';
            file_put_contents($binary, \sprintf("@\"%s\" \"%s\" %%*\r\n", \PHP_BINARY, $script));
        } else {
            $binary = $this->directory.'/fake';
            file_put_contents($binary, \sprintf("#!/bin/sh\nexec '%s' '%s' \"\$@\"\n", \PHP_BINARY, $script));
            chmod($binary, 0700);
        }

        return $binary;
    }
}
