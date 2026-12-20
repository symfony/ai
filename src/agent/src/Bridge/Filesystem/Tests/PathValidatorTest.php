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

use PHPUnit\Framework\Attributes\DataProvider;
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
            [],
            ['txt'],
            [],
        );
        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Extension "txt" is not allowed');

        $validator->validate('sample.txt');
    }

    public function testValidateThrowsWhenExtensionNotInAllowedList()
    {
        $validator = new PathValidator(
            $this->fixturesPath,
            ['md', 'json'],
            [],
            [],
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

        $validator->validate('shell.phtml', false);
    }

    public function testValidateDirectoryContentsThrowsOnDeniedExtension()
    {
        $validator = new PathValidator(
            $this->fixturesPath,
            [],
            ['txt'],
            [],
        );
        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Extension "txt" is not allowed');

        $validator->validateDirectoryContents($this->fixturesPath.'/nested');
    }

    public function testValidateDirectoryContentsThrowsWhenExtensionNotInAllowedList()
    {
        $validator = new PathValidator(
            $this->fixturesPath,
            ['md'],
            [],
            [],
        );
        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Extension "txt" is not in the allowed list');

        $validator->validateDirectoryContents($this->fixturesPath.'/nested');
    }

    public function testValidateThrowsOnFileWithoutExtensionWhenAllowedListIsSet()
    {
        $validator = new PathValidator($this->fixturesPath, ['txt'], [], []);

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Files without an extension are not in the allowed list.');

        $validator->validate('Makefile', false);
    }

    public function testValidateAllowsFileWithoutExtensionWithoutAllowedList()
    {
        $validator = new PathValidator($this->fixturesPath, [], [], []);

        $this->assertSame(realpath($this->fixturesPath).'/Makefile', $validator->validate('Makefile', false));
    }

    public function testValidateDirectoryContentsThrowsOnFileWithoutExtensionWhenAllowedListIsSet()
    {
        $base = $this->createSandbox();
        mkdir($base.'/bin');
        file_put_contents($base.'/bin/console', '');

        $validator = new PathValidator($base, ['txt'], [], []);

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Files without an extension are not in the allowed list.');

        $validator->validateDirectoryContents($base.'/bin');
    }

    #[DataProvider('provideFilenamesEndingWithDotOrSpace')]
    public function testValidateThrowsOnFilenameEndingWithDotOrSpace(string $filename)
    {
        $validator = new PathValidator($this->fixturesPath);

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage(\sprintf('File name "%s" must not end with a dot or a space.', $filename));

        $validator->validate($filename, false);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFilenamesEndingWithDotOrSpace(): iterable
    {
        yield 'dot' => ['shell.php.'];
        yield 'space' => ['shell.php '];
        yield 'dot and space' => ['shell.php. '];
        yield 'text file' => ['notes.txt.'];
    }

    public function testValidateThrowsOnDeniedPattern()
    {
        $validator = new PathValidator(
            $this->fixturesPath,
            [],
            [],
            ['*.txt'],
        );
        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('matches denied pattern');

        $validator->validate('sample.txt');
    }

    public function testValidateThrowsOnDeniedBaseRelativePattern()
    {
        $validator = new PathValidator(
            $this->fixturesPath,
            [],
            [],
            ['nested/*'],
        );
        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Path "nested/file.txt" matches denied pattern "nested/*"');

        $validator->validate('nested/file.txt');
    }

    public function testValidateNewFileThrowsOnDeniedBaseRelativePattern()
    {
        $validator = new PathValidator(
            $this->fixturesPath,
            [],
            [],
            ['nested/*.txt'],
        );
        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Path "nested/newfile.txt" matches denied pattern "nested/*.txt"');

        $validator->validate('nested/newfile.txt', false);
    }

    public function testValidateNonExistentFileWithMustExistFalse()
    {
        $validator = new PathValidator($this->fixturesPath, [], [], []);
        $resolved = $validator->validate('newfile.txt', false);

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
        $resolved = $validator->validateDirectory('newdir', false);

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

            $validator->validateDirectory($sibling, false);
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

        (new PathValidator($base, [], [], []))->validate('live.txt', false);
    }

    public function testValidateThrowsOnDanglingSymlinkWithMustExistFalse()
    {
        $base = $this->createSandbox();
        symlink($base.'/../outside/created.txt', $base.'/dangling.txt');

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Path "dangling.txt" is a symbolic link.');

        (new PathValidator($base, [], [], []))->validate('dangling.txt', false);
    }

    public function testValidateDirectoryThrowsOnSymlinkWithMustExistFalse()
    {
        $base = $this->createSandbox();
        symlink($base.'/../outside', $base.'/linkdir');

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Path "linkdir" is a symbolic link.');

        (new PathValidator($base, [], [], []))->validateDirectory('linkdir', false);
    }

    public function testValidateThrowsOnNewFileBelowSymlinkedDirectory()
    {
        $base = $this->createSandbox();
        symlink($base.'/../outside', $base.'/linkdir');

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('outside the allowed base path');

        (new PathValidator($base, [], [], []))->validate('linkdir/new.txt', false);
    }

    public function testValidateThrowsOnSymlinkInsideBasePathWithMustExistFalse()
    {
        $base = $this->createSandbox();
        file_put_contents($base.'/target.txt', 'target');
        symlink($base.'/target.txt', $base.'/inside.txt');

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Path "inside.txt" is a symbolic link.');

        (new PathValidator($base, [], [], []))->validate('inside.txt', false);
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

        $this->assertSame(realpath($base).'/new.txt', (new PathValidator($base, [], [], []))->validate('new.txt', false));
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
