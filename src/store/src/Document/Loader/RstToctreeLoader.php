<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Document\Loader;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Store\Document\DocumentInterface;
use Symfony\AI\Store\Document\LoaderInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\RuntimeException;

/**
 * Loads RST documentation files by following toctree directives and splitting at section boundaries.
 *
 * Files already loaded are skipped.
 * Toctree entries resolving outside the directory of the source file are skipped.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class RstToctreeLoader implements LoaderInterface
{
    public function __construct(
        private RstLoader $rstLoader = new RstLoader(),
        private bool $throwOnMissingEntry = false,
        private LoggerInterface $logger = new NullLogger(),
        private ?int $maxDepth = null,
    ) {
        if (null !== $maxDepth && $maxDepth < 0) {
            throw new InvalidArgumentException(\sprintf('The maximum depth must be a non-negative integer or null, %d given.', $maxDepth));
        }
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return iterable<DocumentInterface>
     */
    public function load(?string $source = null, array $options = []): iterable
    {
        if (null === $source) {
            throw new InvalidArgumentException('RstToctreeLoader requires a file path as source, null given.');
        }

        $rootDir = \dirname($source);
        $realRootDir = realpath($rootDir);
        if (false === $realRootDir) {
            throw new RuntimeException(\sprintf('File "%s" does not exist.', $source));
        }

        $loadedFiles = [];

        yield from $this->processFile($source, 0, $rootDir, $realRootDir, $loadedFiles);
    }

    /**
     * @param array<string, true> $loadedFiles real paths of the files already loaded
     *
     * @return iterable<DocumentInterface>
     */
    private function processFile(string $path, int $depth, string $rootDir, string $realRootDir, array &$loadedFiles): iterable
    {
        if (!file_exists($path) || false === $realPath = realpath($path)) {
            throw new RuntimeException(\sprintf('File "%s" does not exist.', $path));
        }

        if (isset($loadedFiles[$realPath])) {
            $this->logger->warning('Skipping toctree entry resolved to "{path}" which is already loaded.', [
                'path' => $path,
            ]);

            return;
        }

        $loadedFiles[$realPath] = true;

        $content = file_get_contents($path);

        if (false === $content) {
            throw new RuntimeException(\sprintf('Could not read file "%s".', $path));
        }

        yield from $this->rstLoader->loadContent($content, $path, ['depth' => $depth]);

        if (null !== $this->maxDepth && $depth >= $this->maxDepth) {
            return;
        }

        foreach ($this->parseToctreeEntries($content, \dirname($path), $realPath, $rootDir, $realRootDir) as $entryPath) {
            yield from $this->processFile($entryPath, $depth + 1, $rootDir, $realRootDir, $loadedFiles);
        }
    }

    /**
     * @return list<string>
     */
    private function parseToctreeEntries(string $content, string $baseDir, string $realPath, string $rootDir, string $realRootDir): array
    {
        $lines = preg_split('/\r\n|\n|\r/', $content);
        $count = \count($lines);
        $entries = [];
        $i = 0;

        while ($i < $count) {
            if (preg_match('/^(\s*)\.\. toctree::/i', $lines[$i], $match)) {
                $directiveIndent = \strlen($match[1]);
                ++$i;

                // Read directive body (lines indented more than the directive)
                while ($i < $count) {
                    $line = $lines[$i];

                    if ('' === trim($line)) {
                        ++$i;
                        continue;
                    }

                    $lineIndent = \strlen($line) - \strlen(ltrim($line));

                    if ($lineIndent <= $directiveIndent) {
                        // End of directive body
                        break;
                    }

                    $trimmed = trim($line);

                    // Skip directive options (e.g., :maxdepth:, :caption:)
                    if (!str_starts_with($trimmed, ':')) {
                        // Handle "Title <entry>" format
                        if (preg_match('/^.*<(.+?)>$/', $trimmed, $entryMatch)) {
                            $entryPath = trim($entryMatch[1]);
                        } else {
                            $entryPath = $trimmed;
                        }

                        // Absolute paths (starting with /) resolve from doc root
                        if (str_starts_with($entryPath, '/')) {
                            $dir = $rootDir;
                            $entryPath = ltrim($entryPath, '/');
                        } else {
                            $dir = $baseDir;
                        }

                        if (str_ends_with($entryPath, '.rst')) {
                            $pattern = $dir.'/'.$entryPath;
                        } elseif (str_ends_with($entryPath, '/')) {
                            $pattern = $dir.'/'.$entryPath.'index.rst';
                        } else {
                            $pattern = $dir.'/'.$entryPath.'.rst';
                        }

                        // Expand glob patterns (e.g. "setup/*")
                        if (str_contains($entryPath, '*') || str_contains($entryPath, '?')) {
                            $globbed = glob($pattern);
                            if (false !== $globbed) {
                                sort($globbed);
                                foreach ($globbed as $globPath) {
                                    // Like Sphinx, a glob never matches the document it is in
                                    if (realpath($globPath) === $realPath) {
                                        continue;
                                    }

                                    if (!$this->isFileInsideRoot($globPath, $realRootDir)) {
                                        $this->rejectEntryOutsideRoot($entryPath, $globPath, $rootDir);
                                        continue;
                                    }

                                    if (!\in_array($globPath, $entries, true)) {
                                        $entries[] = $globPath;
                                    }
                                }
                            }
                        } else {
                            if (!file_exists($pattern)) {
                                if ($this->throwOnMissingEntry) {
                                    throw new RuntimeException(\sprintf('Toctree entry "%s" resolved to "%s" which does not exist.', $entryPath, $pattern));
                                }

                                $this->logger->warning('Skipping toctree entry "{entry}" — resolved to "{path}" which does not exist.', [
                                    'entry' => $entryPath,
                                    'path' => $pattern,
                                ]);

                                ++$i;
                                continue;
                            }

                            if (!$this->isFileInsideRoot($pattern, $realRootDir)) {
                                $this->rejectEntryOutsideRoot($entryPath, $pattern, $rootDir);

                                ++$i;
                                continue;
                            }

                            if (!\in_array($pattern, $entries, true)) {
                                $entries[] = $pattern;
                            }
                        }
                    }

                    ++$i;
                }

                continue;
            }

            ++$i;
        }

        return $entries;
    }

    private function isFileInsideRoot(string $path, string $realRootDir): bool
    {
        $realPath = realpath($path);

        return false !== $realPath
            && is_file($realPath)
            && str_starts_with($realPath, rtrim($realRootDir, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR);
    }

    private function rejectEntryOutsideRoot(string $entryPath, string $path, string $rootDir): void
    {
        if ($this->throwOnMissingEntry) {
            throw new RuntimeException(\sprintf('Toctree entry "%s" resolved to "%s" which is not a file inside the documentation root "%s".', $entryPath, $path, $rootDir));
        }

        $this->logger->warning('Skipping toctree entry "{entry}" — resolved to "{path}" which is not a file inside the documentation root "{root}".', [
            'entry' => $entryPath,
            'path' => $path,
            'root' => $rootDir,
        ]);
    }
}
