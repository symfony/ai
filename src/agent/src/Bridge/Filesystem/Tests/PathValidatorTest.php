<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\Filesystem\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Bridge\Filesystem\Exception\PathSecurityException;
use Symfony\AI\Agent\Bridge\Filesystem\PathValidator;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;

class PathValidatorTest extends TestCase
{
    private string $fixturesPath;

    /**
     * @var list<string>
     */
    private array $sandboxes = [];

    protected function setUp(): void
    {
        $this->fixturesPath = __DIR__.'/Fixtures';
    }

    protected function tearDown(): void
    {
        (new SymfonyFilesystem())->remove($this->sandboxes);
    }

    public function testValidateExistingFile()
    {
        $validator = new PathValidator($this->fixturesPath, [], [], []);
        $resolved = $validator->validate('sample.txt');

        $this->assertSame(realpath($this->fixturesPath.'/sample.txt'), $resolved);
    }

    public function testValidateNestedFile()
    {
        $validator = new PathValidator($this->fixturesPath, [], [], []);
        $resolved = $validator->validate('nested/file.txt');

        $this->assertSame(realpath($this->fixturesPath.'/nested/file.txt'), $resolved);
    }

    public function testValidateThrowsOnNonExistentFile()
    {
        $validator = new PathValidator($this->fixturesPath);
        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('does not exist');

        $validator->validate('nonexistent.txt');
    }

    public function testValidateThrowsOnPathTraversal()
    {
        $validator = new PathValidator($this->fixturesPath);
        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Path traversal detected');

        $validator->validate('../sample.txt');
    }

    public function testValidateThrowsOnPathOutsideBasePath()
    {
        $validator = new PathValidator($this->fixturesPath);
        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('outside the allowed base path');

        $validator->validate('/etc/passwd');
    }

    public function testValidateThrowsOnDeniedExtension()
    {
        $validator = new PathValidator(
            $this->fixturesPath,
            deniedExtensions: ['txt'],
            deniedPatterns: [],
        );
        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Extension "txt" is not allowed');

        $validator->validate('sample.txt');
    }

    public function testValidateThrowsWhenExtensionNotInAllowedList()
    {
        $validator = new PathValidator(
            $this->fixturesPath,
            allowedExtensions: ['md', 'json'],
            deniedExtensions: [],
            deniedPatterns: [],
        );
        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Extension "txt" is not in the allowed list');

        $validator->validate('sample.txt');
    }

    public function testValidateDeniesPhtmlByDefault()
    {
        $validator = new PathValidator($this->fixturesPath);
        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Extension "phtml" is not allowed');

        $validator->validate('shell.phtml', mustExist: false);
    }

    public function testValidateDirectoryContentsThrowsOnDeniedExtension()
    {
        $validator = new PathValidator(
            $this->fixturesPath,
            deniedExtensions: ['txt'],
            deniedPatterns: [],
        );
        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Extension "txt" is not allowed');

        $validator->validateDirectoryContents($this->fixturesPath.'/nested');
    }

    public function testValidateDirectoryContentsThrowsWhenExtensionNotInAllowedList()
    {
        $validator = new PathValidator(
            $this->fixturesPath,
            allowedExtensions: ['md'],
            deniedExtensions: [],
            deniedPatterns: [],
        );
        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Extension "txt" is not in the allowed list');

        $validator->validateDirectoryContents($this->fixturesPath.'/nested');
    }

    public function testValidateThrowsOnDeniedPattern()
    {
        $validator = new PathValidator(
            $this->fixturesPath,
            deniedExtensions: [],
            deniedPatterns: ['*.txt'],
        );
        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('matches denied pattern');

        $validator->validate('sample.txt');
    }

    public function testValidateThrowsOnDeniedBaseRelativePattern()
    {
        $validator = new PathValidator(
            $this->fixturesPath,
            deniedExtensions: [],
            deniedPatterns: ['nested/*'],
        );
        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Path "nested/file.txt" matches denied pattern "nested/*"');

        $validator->validate('nested/file.txt');
    }

    public function testValidateNewFileThrowsOnDeniedBaseRelativePattern()
    {
        $validator = new PathValidator(
            $this->fixturesPath,
            deniedExtensions: [],
            deniedPatterns: ['nested/*.txt'],
        );
        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Path "nested/newfile.txt" matches denied pattern "nested/*.txt"');

        $validator->validate('nested/newfile.txt', mustExist: false);
    }

    public function testValidateNonExistentFileWithMustExistFalse()
    {
        $validator = new PathValidator($this->fixturesPath, [], [], []);
        $resolved = $validator->validate('newfile.txt', mustExist: false);

        $this->assertSame(realpath($this->fixturesPath).'/newfile.txt', $resolved);
    }

    public function testValidateDirectoryExisting()
    {
        $validator = new PathValidator($this->fixturesPath, [], [], []);
        $resolved = $validator->validateDirectory('nested');

        $this->assertSame(realpath($this->fixturesPath.'/nested'), $resolved);
    }

    public function testValidateDirectoryNonExistentWithMustExistFalse()
    {
        $validator = new PathValidator($this->fixturesPath, [], [], []);
        $resolved = $validator->validateDirectory('newdir', mustExist: false);

        $this->assertSame(realpath($this->fixturesPath).'/newdir', $resolved);
    }

    public function testGetBasePath()
    {
        $validator = new PathValidator($this->fixturesPath);

        $this->assertSame($this->fixturesPath, $validator->getBasePath());
    }

    public function testGetBasePathAnchorsRelativePathToWorkingDirectory()
    {
        $originalWorkingDirectory = getcwd();

        try {
            chdir($this->fixturesPath.'/nested');
            $validator = new PathValidator('..');
            chdir('/');

            $this->assertSame(realpath($this->fixturesPath), $validator->getBasePath());
            $this->assertSame(realpath($this->fixturesPath.'/sample.txt'), $validator->validate('sample.txt'));
        } finally {
            if (false !== $originalWorkingDirectory) {
                chdir($originalWorkingDirectory);
            }
        }
    }

    public function testConstructWithNonExistentBasePath()
    {
        $validator = new PathValidator($this->fixturesPath.'/missing');

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('does not exist');

        $validator->validate('sample.txt');
    }

    public function testValidateThrowsOnSiblingDirectoryWithSharedPrefix()
    {
        $base = sys_get_temp_dir().'/'.uniqid('fsdemo_', true).'/data';
        $sibling = \dirname($base).'/data-private';
        mkdir($base, 0o777, true);
        mkdir($sibling, 0o777, true);
        file_put_contents($sibling.'/secrets.txt', 'SECRET: outside the sandbox');

        try {
            $validator = new PathValidator($base, [], [], []);

            $this->expectException(PathSecurityException::class);
            $this->expectExceptionMessage('outside the allowed base path');

            $validator->validate($sibling.'/secrets.txt');
        } finally {
            @unlink($sibling.'/secrets.txt');
            @rmdir($sibling);
            @rmdir($base);
            @rmdir(\dirname($base));
        }
    }

    public function testValidateDirectoryThrowsOnNonExistentSiblingWithSharedPrefix()
    {
        $base = sys_get_temp_dir().'/'.uniqid('fsdemo_', true).'/data';
        $sibling = \dirname($base).'/datax';
        mkdir($base, 0o777, true);

        try {
            $validator = new PathValidator($base, [], [], []);

            $this->expectException(PathSecurityException::class);
            $this->expectExceptionMessage('outside the allowed base path');

            $validator->validateDirectory($sibling, mustExist: false);
        } finally {
            @rmdir($base);
            @rmdir(\dirname($base));
        }
    }

    public function testValidateThrowsOnLiveSymlinkWithMustExistFalse()
    {
        $base = $this->createSandbox();
        symlink($base.'/../outside/existing.txt', $base.'/live.txt');

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Path "live.txt" is a symbolic link.');

        (new PathValidator($base, [], [], []))->validate('live.txt', mustExist: false);
    }

    public function testValidateThrowsOnDanglingSymlinkWithMustExistFalse()
    {
        $base = $this->createSandbox();
        symlink($base.'/../outside/created.txt', $base.'/dangling.txt');

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Path "dangling.txt" is a symbolic link.');

        (new PathValidator($base, [], [], []))->validate('dangling.txt', mustExist: false);
    }

    public function testValidateDirectoryThrowsOnSymlinkWithMustExistFalse()
    {
        $base = $this->createSandbox();
        symlink($base.'/../outside', $base.'/linkdir');

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Path "linkdir" is a symbolic link.');

        (new PathValidator($base, [], [], []))->validateDirectory('linkdir', mustExist: false);
    }

    public function testValidateThrowsOnNewFileBelowSymlinkedDirectory()
    {
        $base = $this->createSandbox();
        symlink($base.'/../outside', $base.'/linkdir');

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('outside the allowed base path');

        (new PathValidator($base, [], [], []))->validate('linkdir/new.txt', mustExist: false);
    }

    public function testValidateThrowsOnSymlinkInsideBasePathWithMustExistFalse()
    {
        $base = $this->createSandbox();
        file_put_contents($base.'/target.txt', 'target');
        symlink($base.'/target.txt', $base.'/inside.txt');

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Path "inside.txt" is a symbolic link.');

        (new PathValidator($base, [], [], []))->validate('inside.txt', mustExist: false);
    }

    public function testValidateAllowsReadingSymlinkInsideBasePath()
    {
        $base = $this->createSandbox();
        file_put_contents($base.'/target.txt', 'target');
        symlink($base.'/target.txt', $base.'/inside.txt');

        $this->assertSame(realpath($base.'/target.txt'), (new PathValidator($base, [], [], []))->validate('inside.txt'));
    }

    public function testValidateAllowsNewFileWithMustExistFalse()
    {
        $base = $this->createSandbox();

        $this->assertSame(realpath($base).'/new.txt', (new PathValidator($base, [], [], []))->validate('new.txt', mustExist: false));
    }

    /**
     * Creates "base" with a sibling "outside" directory and returns the path of "base".
     */
    private function createSandbox(): string
    {
        $root = sys_get_temp_dir().'/'.uniqid('fsdemo_', true);
        mkdir($root.'/base', 0o777, true);
        mkdir($root.'/outside');
        file_put_contents($root.'/outside/existing.txt', 'outside');
        $this->sandboxes[] = $root;

        return $root.'/base';
    }
}
