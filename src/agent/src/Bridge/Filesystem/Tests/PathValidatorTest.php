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

    #[DataProvider('provideOutsidePaths')]
    public function testValidateThrowsOnPathOutsideBasePathWhetherItExistsOrNot(string $outsidePath, bool $mustExist)
    {
        $base = $this->createSandbox();
        symlink(\dirname($base).'/outside/existing.txt', \dirname($base).'/outside/link.txt');
        $path = \dirname($base).'/'.$outsidePath;

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage(\sprintf('Path "%s" is outside the allowed base path.', $path));

        (new PathValidator($base, [], [], []))->validate($path, $mustExist);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideOutsidePaths(): iterable
    {
        yield 'existing file' => ['outside/existing.txt', true];
        yield 'missing file' => ['outside/missing.txt', true];
        yield 'new file' => ['outside/new.txt', false];
        yield 'new file in missing directory' => ['outside/missing/new.txt', false];
        yield 'symbolic link' => ['outside/link.txt', false];
    }

    #[DataProvider('provideDeniedPaths')]
    public function testValidateThrowsOnDeniedPathWhetherItExistsOrNot(string $path, bool $mustExist, string $pattern)
    {
        $base = $this->createSandbox();
        file_put_contents($base.'/.env', 'SECRET=1');
        mkdir($base.'/private');
        file_put_contents($base.'/private/existing.txt', 'secret');
        symlink($base.'/private/existing.txt', $base.'/private/link.txt');

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage(\sprintf('Path "%s" matches denied pattern "%s".', $path, $pattern));

        (new PathValidator($base, [], [], ['.*', 'private/*']))->validate($path, $mustExist);
    }

    /**
     * @return iterable<string, array{string, bool, string}>
     */
    public static function provideDeniedPaths(): iterable
    {
        yield 'existing dotfile' => ['.env', true, '.*'];
        yield 'missing dotfile' => ['.env.local', true, '.*'];
        yield 'existing file' => ['private/existing.txt', true, 'private/*'];
        yield 'missing file' => ['private/missing.txt', true, 'private/*'];
        yield 'new file in missing directory' => ['private/missing/new.txt', false, 'private/*'];
        yield 'symbolic link' => ['private/link.txt', false, 'private/*'];
    }

    public function testValidateAcceptsAbsolutePathsThroughAnotherLinkToTheBasePath()
    {
        $base = $this->createSandbox();
        file_put_contents($base.'/file.txt', 'content');
        symlink($base, \dirname($base).'/link');

        $validator = new PathValidator($base, [], [], []);

        $this->assertSame(realpath($base.'/file.txt'), $validator->validate(\dirname($base).'/link/file.txt'));
        $this->assertSame(realpath($base).'/new.txt', $validator->validate(\dirname($base).'/link/new.txt', false));
    }

    #[DataProvider('provideDeniedPathsThroughAnotherLinkToTheBasePath')]
    public function testValidateThrowsOnDeniedPathThroughAnotherLinkToTheBasePathWhetherItExistsOrNot(string $name)
    {
        $base = $this->createSandbox();
        file_put_contents($base.'/.env', 'SECRET=1');
        symlink($base, \dirname($base).'/link');

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage(\sprintf('Path "%s" matches denied pattern ".*".', $name));

        (new PathValidator($base, [], [], ['.*']))->validate(\dirname($base).'/link/'.$name);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideDeniedPathsThroughAnotherLinkToTheBasePath(): iterable
    {
        yield 'existing dotfile' => ['.env'];
        yield 'missing dotfile' => ['.env.local'];
    }

    #[DataProvider('providePathsBelowALinkLeavingTheBasePath')]
    public function testValidateThrowsOnPathBelowALinkLeavingTheBasePathWhetherItExistsOrNot(string $path, bool $mustExist, bool $directory)
    {
        $base = $this->createSandbox();
        mkdir(\dirname($base).'/outside/directory');
        symlink(\dirname($base).'/outside', $base.'/link');

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage(\sprintf('Path "%s" is outside the allowed base path.', $path));

        $validator = new PathValidator($base, [], [], []);

        if ($directory) {
            $validator->validateDirectory($path, $mustExist);
        } else {
            $validator->validate($path, $mustExist);
        }
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function providePathsBelowALinkLeavingTheBasePath(): iterable
    {
        yield 'existing file' => ['link/existing.txt', true, false];
        yield 'missing file' => ['link/missing.txt', true, false];
        yield 'existing directory' => ['link/directory', true, true];
        yield 'missing directory' => ['link/missing', true, true];
        yield 'new file' => ['link/new.txt', false, false];
        yield 'new file in existing directory' => ['link/directory/new.txt', false, false];
        yield 'new file in missing directory' => ['link/missing/new.txt', false, false];
    }

    #[DataProvider('provideFilesWithDeniedExtension')]
    public function testValidateThrowsOnDeniedExtensionWhetherTheFileExistsOrNot(string $path)
    {
        $base = $this->createSandbox();
        file_put_contents($base.'/existing.php', '<?php');

        $this->expectException(PathSecurityException::class);
        $this->expectExceptionMessage('Extension "php" is not allowed.');

        (new PathValidator($base))->validate($path);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFilesWithDeniedExtension(): iterable
    {
        yield 'existing file' => ['existing.php'];
        yield 'missing file' => ['missing.php'];
    }

    public function testValidateAcceptsAbsolutePathsBelowTheBasePathAndItsRealPath()
    {
        $base = $this->createSandbox();
        file_put_contents($base.'/file.txt', 'content');
        symlink($base, \dirname($base).'/link');

        $validator = new PathValidator(\dirname($base).'/link', [], [], []);

        $this->assertSame(realpath($base.'/file.txt'), $validator->validate(\dirname($base).'/link/file.txt'));
        $this->assertSame(realpath($base.'/file.txt'), $validator->validate(realpath($base).'/file.txt'));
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
