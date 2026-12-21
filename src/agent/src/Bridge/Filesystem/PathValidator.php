<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\Filesystem;

use Symfony\AI\Agent\Bridge\Filesystem\Exception\PathSecurityException;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;

/**
 * Validates paths against security constraints.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class PathValidator
{
    public const DEFAULT_DENIED_EXTENSIONS = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'pht', 'phtml', 'phar', 'sh', 'exe', 'bat'];
    public const DEFAULT_DENIED_PATTERNS = ['.*', '*.env*'];

    private readonly string $basePath;

    /**
     * @param list<string> $allowedExtensions Extensions that are allowed (e.g., ['txt', 'md']). When set, files without an extension are denied. Empty means all allowed.
     * @param list<string> $deniedExtensions  Extensions that are denied (e.g., ['php', 'exe']).
     * @param list<string> $deniedPatterns    Glob patterns for files to deny (e.g., ['.*', '*.env*', '.git/*']), matched against the base-relative path and each of its ancestor directories.
     */
    public function __construct(
        string $basePath,
        private readonly array $allowedExtensions = [],
        private readonly array $deniedExtensions = self::DEFAULT_DENIED_EXTENSIONS,
        private readonly array $deniedPatterns = self::DEFAULT_DENIED_PATTERNS,
    ) {
        $workingDirectory = getcwd();

        // Anchor a relative base path, as the tool itself can move the working directory
        if (Path::isRelative($basePath) && false !== $workingDirectory) {
            $basePath = Path::makeAbsolute($basePath, $workingDirectory);
        }

        $this->basePath = $basePath;
    }

    /**
     * Validates a path and returns the real, resolved path.
     *
     * @throws PathSecurityException If the path is invalid or violates security constraints
     */
    public function validate(string $path, bool $mustExist = true): string
    {
        // Before resolving, so the answer does not depend on whether the path exists
        $this->assertExtensionAllowed($path);

        $resolvedPath = $this->resolvePath($path, $mustExist);

        $this->assertWithinBasePath($path, $resolvedPath);
        $this->assertExtensionAllowed($resolvedPath);
        $this->assertNotDeniedPattern($this->makeRelative($resolvedPath));

        return $resolvedPath;
    }

    /**
     * Validates a path for a directory.
     *
     * @throws PathSecurityException If the path is invalid or violates security constraints
     */
    public function validateDirectory(string $path, bool $mustExist = true): string
    {
        $resolvedPath = $this->resolvePath($path, $mustExist);

        $this->assertWithinBasePath($path, $resolvedPath);
        $this->assertNotDeniedPattern($this->makeRelative($resolvedPath));

        return $resolvedPath;
    }

    /**
     * Validates that no path inside an already validated directory matches a denied pattern or extension, also when relocated to an already validated destination.
     *
     * @throws PathSecurityException If a contained path violates security constraints
     */
    public function validateDirectoryContents(string $directory, ?string $destination = null): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $prefixes = [$this->makeRelative($directory)];

        if (null !== $destination) {
            $prefixes[] = $this->makeRelative($destination);
        }

        $finder = new Finder();
        $finder->in($directory)
            ->ignoreDotFiles(false)
            ->ignoreVCS(false);

        // Ancestors are visited by the finder as well, so each entry only needs its own name and path checked
        foreach ($finder as $item) {
            $relativePathname = str_replace(\DIRECTORY_SEPARATOR, '/', $item->getRelativePathname());

            if ($item->isFile()) {
                $this->assertExtensionAllowed($item->getFilename());
            }

            foreach ($prefixes as $prefix) {
                $relativePath = ltrim($prefix.'/'.$relativePathname, '/');
                $this->assertNotDenied($relativePath, $relativePath, $item->getFilename());
            }
        }
    }

    public function getBasePath(): string
    {
        return $this->basePath;
    }

    private function resolvePath(string $path, bool $mustExist): string
    {
        // Handle absolute paths by checking if they're within base path
        if (str_starts_with($path, '/')) {
            $fullPath = $path;
        } else {
            $fullPath = $this->basePath.'/'.$path;
        }

        // Check for path traversal attempts in the input
        if (str_contains($path, '..')) {
            throw new PathSecurityException(\sprintf('Path traversal detected in "%s".', $path));
        }

        $fullPath = Path::canonicalize($fullPath);

        // Writers refuse a final symlink below, so it is not followed here
        $location = $mustExist ? $this->resolveLocation($fullPath) : $this->resolveLocation(\dirname($fullPath)).'/'.basename($fullPath);

        // Decide on where the path lands before checking that it exists, so the answer does not depend on it
        $this->assertAllowedLocation($path, $fullPath, $location);

        if ($mustExist) {
            $realPath = realpath($fullPath);

            if (false === $realPath) {
                throw new PathSecurityException(\sprintf('Path "%s" does not exist.', $path));
            }

            return $realPath;
        }

        // Writers follow a final symlink, so one pointing out of the base path would be written through
        if (is_link($fullPath)) {
            throw new PathSecurityException(\sprintf('Path "%s" is a symbolic link.', $path));
        }

        // For non-existing paths, resolve the parent and construct the full path
        $parentDir = \dirname($fullPath);
        $basename = basename($fullPath);
        $realParent = realpath($parentDir);

        if (false === $realParent) {
            throw new PathSecurityException(\sprintf('Parent directory of "%s" does not exist.', $path));
        }

        return $realParent.'/'.$basename;
    }

    private function assertAllowedLocation(string $path, string $fullPath, string $location): void
    {
        // A path spelled below the configured base path or below its real path is checked as spelled too
        foreach ([$this->basePath, $this->getRealBasePath()] as $basePath) {
            $basePath = Path::canonicalize($basePath);

            if (Path::isBasePath($basePath, $fullPath)) {
                $this->assertNotDeniedPattern(substr($fullPath, \strlen(rtrim($basePath, '/')) + 1));

                break;
            }
        }

        $this->assertWithinBasePath($path, $location);
        $this->assertNotDeniedPattern($this->makeRelative($location));
    }

    /**
     * Gives the real path of the longest existing part of a path, followed by the rest of it.
     */
    private function resolveLocation(string $fullPath): string
    {
        $current = $fullPath;
        $rest = '';

        while (false === $realPath = realpath($current)) {
            $parent = \dirname($current);

            if ($parent === $current) {
                return $fullPath;
            }

            $rest = '/'.basename($current).$rest;
            $current = $parent;
        }

        return $realPath.$rest;
    }

    private function assertWithinBasePath(string $path, string $resolvedPath): void
    {
        $base = $this->getRealBasePath();
        $candidate = $resolvedPath;

        // On Windows, realpath() yields backslashes while non-existing paths are
        // assembled with "/", and the filesystem is case-insensitive. Normalize both
        // so the directory boundary is detected reliably. On Unix the backslash is a
        // valid filename character, so it must be left untouched there.
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $base = strtolower(str_replace('\\', '/', $base));
            $candidate = strtolower(str_replace('\\', '/', $candidate));
        }

        $base = rtrim($base, '/');

        if ($candidate !== $base && !str_starts_with($candidate, $base.'/')) {
            throw new PathSecurityException(\sprintf('Path "%s" is outside the allowed base path.', $path));
        }
    }

    private function assertExtensionAllowed(string $path): void
    {
        $filename = basename($path);

        // Windows strips trailing dots and spaces, so "index.php." would be created as "index.php"
        if (str_ends_with($filename, '.') || str_ends_with($filename, ' ')) {
            throw new PathSecurityException(\sprintf('File name "%s" must not end with a dot or a space.', $filename));
        }

        $extension = strtolower(pathinfo($path, \PATHINFO_EXTENSION));

        if ('' === $extension) {
            if ([] !== $this->allowedExtensions) {
                throw new PathSecurityException('Files without an extension are not in the allowed list.');
            }

            return;
        }

        // Check allowed extensions (if configured)
        if ([] !== $this->allowedExtensions && !\in_array($extension, $this->allowedExtensions, true)) {
            throw new PathSecurityException(\sprintf('Extension "%s" is not in the allowed list.', $extension));
        }

        // Check denied extensions
        if (\in_array($extension, $this->deniedExtensions, true)) {
            throw new PathSecurityException(\sprintf('Extension "%s" is not allowed.', $extension));
        }
    }

    private function assertNotDeniedPattern(string $relativePath): void
    {
        if ('' === $relativePath) {
            return;
        }

        $segments = explode('/', $relativePath);

        // The path itself and each of its ancestor directories
        foreach ($segments as $i => $segment) {
            $this->assertNotDenied($relativePath, implode('/', \array_slice($segments, 0, $i + 1)), $segment);
        }
    }

    private function assertNotDenied(string $relativePath, string $candidate, string $name): void
    {
        foreach ($this->deniedPatterns as $pattern) {
            if (fnmatch($pattern, $name) || fnmatch($pattern, $candidate, \FNM_PATHNAME)) {
                throw new PathSecurityException(\sprintf('Path "%s" matches denied pattern "%s".', $relativePath, $pattern));
            }
        }
    }

    private function makeRelative(string $path): string
    {
        return Path::makeRelative($path, $this->getRealBasePath());
    }

    private function getRealBasePath(): string
    {
        $realBasePath = realpath($this->basePath);

        if (false === $realBasePath) {
            throw new PathSecurityException('The base path of the filesystem does not exist.');
        }

        return $realBasePath;
    }
}
