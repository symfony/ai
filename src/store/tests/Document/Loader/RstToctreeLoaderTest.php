<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Tests\Document\Loader;

use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\AI\Store\Document\DocumentInterface;
use Symfony\AI\Store\Document\Loader\RstLoader;
use Symfony\AI\Store\Document\Loader\RstToctreeLoader;
use Symfony\AI\Store\Document\TextDocument;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class RstToctreeLoaderTest extends TestCase
{
    private string $fixturesDir;
    private Filesystem $fs;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->fixturesDir = __DIR__.'/Fixtures/rst';
        $this->fs = new Filesystem();
        $this->tempDir = sys_get_temp_dir().'/rst-toctree-loader-'.uniqid();
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->tempDir);
    }

    public function testLoadRequiresSource()
    {
        $loader = new RstToctreeLoader();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('RstToctreeLoader requires a file path as source, null given.');
        iterator_to_array($loader->load(), false);
    }

    public function testLoadThrowsForNonExistentFile()
    {
        $loader = new RstToctreeLoader();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('File "/nonexistent/file.rst" does not exist.');
        iterator_to_array($loader->load('/nonexistent/file.rst'), false);
    }

    public function testLoadThrowsForEmptySource()
    {
        $loader = new RstToctreeLoader();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('File "" does not exist.');
        iterator_to_array($loader->load(''), false);
    }

    public function testLoadSimpleFlatRst()
    {
        $loader = new RstToctreeLoader();
        $documents = iterator_to_array($loader->load($this->fixturesDir.'/simple.rst'), false);

        $this->assertCount(3, $documents);
        foreach ($documents as $doc) {
            $this->assertInstanceOf(TextDocument::class, $doc);
        }
    }

    public function testLoadSimpleRstSectionTitles()
    {
        $loader = new RstToctreeLoader();
        $documents = iterator_to_array($loader->load($this->fixturesDir.'/simple.rst'), false);

        $titles = \array_map(
            static fn (DocumentInterface $doc): string => $doc->getMetadata()->getTitle() ?? '',
            $documents,
        );

        $this->assertContains('Introduction', $titles);
        $this->assertContains('Getting Started', $titles);
        $this->assertContains('Advanced Usage', $titles);
    }

    public function testLoadSimpleRstMetadataFields()
    {
        $loader = new RstToctreeLoader();
        $documents = iterator_to_array($loader->load($this->fixturesDir.'/simple.rst'), false);

        $source = $this->fixturesDir.'/simple.rst';
        foreach ($documents as $doc) {
            $this->assertSame($source, $doc->getMetadata()->getSource());
            $this->assertSame(0, $doc->getMetadata()->getDepth());
            $this->assertNotNull($doc->getMetadata()->getText());
        }
    }

    public function testLoadSimpleRstSectionContent()
    {
        $loader = new RstToctreeLoader();
        $documents = iterator_to_array($loader->load($this->fixturesDir.'/simple.rst'), false);

        $contentMap = [];
        foreach ($documents as $doc) {
            $title = $doc->getMetadata()->getTitle() ?? '';
            $contentMap[$title] = $doc->getContent();
        }

        $this->assertStringContainsString('overview of the topic', $contentMap['Introduction']);
        $this->assertStringContainsString('get started', $contentMap['Getting Started']);
        $this->assertStringContainsString('advanced features', $contentMap['Advanced Usage']);
    }

    public function testLoadRstWithToctree()
    {
        $loader = new RstToctreeLoader();
        $documents = iterator_to_array($loader->load($this->fixturesDir.'/with_toctree/index.rst'), false);

        // Should have sections from both index.rst and page.rst
        $this->assertGreaterThanOrEqual(2, \count($documents));

        $titles = \array_map(
            static fn (DocumentInterface $doc): string => $doc->getMetadata()->getTitle() ?? '',
            $documents,
        );

        $this->assertContains('Documentation Index', $titles);
        $this->assertContains('Component Overview', $titles);
    }

    public function testLoadToctreeIncreasesSectionDepth()
    {
        $loader = new RstToctreeLoader();
        $documents = iterator_to_array($loader->load($this->fixturesDir.'/with_toctree/index.rst'), false);

        $depthByTitle = [];
        foreach ($documents as $doc) {
            $title = $doc->getMetadata()->getTitle() ?? '';
            $depthByTitle[$title] = $doc->getMetadata()->getDepth();
        }

        // Root file sections at depth 0
        $this->assertSame(0, $depthByTitle['Documentation Index']);

        // Toctree referenced page at depth 1
        $this->assertSame(1, $depthByTitle['Component Overview']);
    }

    public function testLoadToctreePageSectionsHaveCorrectSource()
    {
        $loader = new RstToctreeLoader();
        $documents = iterator_to_array($loader->load($this->fixturesDir.'/with_toctree/index.rst'), false);

        $pageSource = $this->fixturesDir.'/with_toctree/page.rst';
        $pageDocs = array_filter(
            $documents,
            static fn (DocumentInterface $doc): bool => $doc->getMetadata()->getSource() === $pageSource,
        );

        $this->assertNotEmpty($pageDocs);
    }

    public function testLoadSetsTextMetadata()
    {
        $loader = new RstToctreeLoader();
        $documents = iterator_to_array($loader->load($this->fixturesDir.'/simple.rst'), false);

        foreach ($documents as $doc) {
            $this->assertTrue($doc->getMetadata()->hasText());
            $this->assertSame($doc->getContent(), $doc->getMetadata()->getText());
        }
    }

    public function testLoadToctreeWithAbsolutePaths()
    {
        $loader = new RstToctreeLoader();
        $documents = iterator_to_array($loader->load($this->fixturesDir.'/with_absolute_toctree/index.rst'), false);

        $titles = \array_map(
            static fn (DocumentInterface $doc): string => $doc->getMetadata()->getTitle() ?? '',
            $documents,
        );

        $this->assertContains('Main Documentation', $titles);
        $this->assertContains('Getting Started', $titles);
        $this->assertContains('Setup', $titles);
    }

    public function testLoadToctreeAbsolutePathResolvesFromDocRoot()
    {
        $loader = new RstToctreeLoader();
        $documents = iterator_to_array($loader->load($this->fixturesDir.'/with_absolute_toctree/index.rst'), false);

        $depthByTitle = [];
        foreach ($documents as $doc) {
            $title = $doc->getMetadata()->getTitle() ?? '';
            $depthByTitle[$title] = $doc->getMetadata()->getDepth();
        }

        // /guides/setup is referenced via absolute path from a depth-1 file
        $this->assertSame(0, $depthByTitle['Main Documentation']);
        $this->assertSame(1, $depthByTitle['Getting Started']);
        $this->assertSame(2, $depthByTitle['Setup']);
    }

    public function testLoadToctreeWithGlobPattern()
    {
        $loader = new RstToctreeLoader();
        $documents = iterator_to_array($loader->load($this->fixturesDir.'/with_glob_toctree/index.rst'), false);

        $titles = \array_map(
            static fn (DocumentInterface $doc): string => $doc->getMetadata()->getTitle() ?? '',
            $documents,
        );

        $this->assertContains('Topics Index', $titles);
        $this->assertContains('Alpha Topic', $titles);
        $this->assertContains('Beta Topic', $titles);
    }

    public function testLoadToctreeGlobDeduplicatesEntries()
    {
        $loader = new RstToctreeLoader();
        $documents = iterator_to_array($loader->load($this->fixturesDir.'/with_glob_toctree/index.rst'), false);

        // alpha.rst is listed explicitly AND matched by the glob — it should appear only once
        $alphaDocs = array_filter(
            $documents,
            static fn (DocumentInterface $doc): bool => 'Alpha Topic' === $doc->getMetadata()->getTitle(),
        );

        $this->assertCount(1, $alphaDocs);
    }

    public function testLoadToctreeWithTrailingSlashResolvesToIndex()
    {
        $loader = new RstToctreeLoader();
        $documents = iterator_to_array($loader->load($this->fixturesDir.'/with_trailing_slash_toctree/index.rst'), false);

        $titles = \array_map(
            static fn (DocumentInterface $doc): string => $doc->getMetadata()->getTitle() ?? '',
            $documents,
        );

        $this->assertContains('Main Index', $titles);
        $this->assertContains('Components', $titles);
    }

    public function testLoadToctreeThrowsForMissingEntry()
    {
        $tempDir = sys_get_temp_dir().'/rst_missing_test_'.uniqid();
        mkdir($tempDir, 0777, true);
        file_put_contents($tempDir.'/index.rst', "Title\n=====\n\n.. toctree::\n\n   missing_page\n");

        try {
            $loader = new RstToctreeLoader(new RstLoader(), true);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('does not exist');
            iterator_to_array($loader->load($tempDir.'/index.rst'), false);
        } finally {
            unlink($tempDir.'/index.rst');
            rmdir($tempDir);
        }
    }

    public function testLoadToctreeSkipsMissingEntryByDefault()
    {
        $tempDir = sys_get_temp_dir().'/rst_missing_test_'.uniqid();
        mkdir($tempDir, 0777, true);
        file_put_contents($tempDir.'/index.rst', "Title\n=====\n\n.. toctree::\n\n   missing_page\n");

        try {
            $loader = new RstToctreeLoader();
            $documents = iterator_to_array($loader->load($tempDir.'/index.rst'), false);

            $this->assertCount(1, $documents);
        } finally {
            unlink($tempDir.'/index.rst');
            rmdir($tempDir);
        }
    }

    public function testConstructorRejectsNegativeMaxDepth()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The maximum depth must be a non-negative integer or null, -1 given.');
        new RstToctreeLoader(new RstLoader(), false, new NullLogger(), -1);
    }

    public function testMaxDepthZeroLoadsOnlySourceFile()
    {
        $loader = new RstToctreeLoader(new RstLoader(), false, new NullLogger(), 0);
        $documents = iterator_to_array($loader->load($this->fixturesDir.'/with_absolute_toctree/index.rst'), false);

        $titles = \array_map(
            static fn (DocumentInterface $doc): string => $doc->getMetadata()->getTitle() ?? '',
            $documents,
        );

        $this->assertContains('Main Documentation', $titles);
        $this->assertNotContains('Getting Started', $titles);
        $this->assertNotContains('Setup', $titles);
    }

    public function testMaxDepthOneFollowsDirectEntriesOnly()
    {
        $loader = new RstToctreeLoader(new RstLoader(), false, new NullLogger(), 1);
        $documents = iterator_to_array($loader->load($this->fixturesDir.'/with_absolute_toctree/index.rst'), false);

        $titles = \array_map(
            static fn (DocumentInterface $doc): string => $doc->getMetadata()->getTitle() ?? '',
            $documents,
        );

        $this->assertContains('Main Documentation', $titles);
        $this->assertContains('Getting Started', $titles);
        $this->assertNotContains('Setup', $titles);
    }

    public function testNullMaxDepthLoadsEntireTree()
    {
        $loader = new RstToctreeLoader(new RstLoader(), false, new NullLogger(), null);
        $documents = iterator_to_array($loader->load($this->fixturesDir.'/with_absolute_toctree/index.rst'), false);

        $titles = \array_map(
            static fn (DocumentInterface $doc): string => $doc->getMetadata()->getTitle() ?? '',
            $documents,
        );

        $this->assertContains('Main Documentation', $titles);
        $this->assertContains('Getting Started', $titles);
        $this->assertContains('Setup', $titles);
    }

    public function testFollowsToctreeEntryWithMultibyteCharacters()
    {
        $dir = sys_get_temp_dir().'/rst_toctree_'.bin2hex(random_bytes(8));
        mkdir($dir);
        file_put_contents($dir.'/index.rst', "Index\n=====\n\n.. toctree::\n\n    архитектура\n");
        file_put_contents($dir.'/архитектура.rst', "Architecture\n============\n\nText.\n");

        try {
            $documents = iterator_to_array((new RstToctreeLoader(new RstLoader(), true))->load($dir.'/index.rst'), false);

            $this->assertCount(2, $documents);
            $this->assertSame('Architecture', $documents[1]->getMetadata()->getTitle());
        } finally {
            unlink($dir.'/index.rst');
            unlink($dir.'/архитектура.rst');
            rmdir($dir);
        }
    }

    public function testLoadSectionOverflowCreatesMultipleChunks()
    {
        // Create a temporary file with a very long section
        $tempFile = tempnam(sys_get_temp_dir(), 'rst_test_');
        $longText = str_repeat('This is a very long sentence that gets repeated many times. ', 300);
        file_put_contents($tempFile, "Long Section\n============\n\n".$longText);

        try {
            $loader = new RstToctreeLoader();
            $documents = iterator_to_array($loader->load($tempFile), false);

            // The section is longer than 15K chars, so it should be split
            $this->assertGreaterThan(1, \count($documents));

            // All chunks should have the same section title
            foreach ($documents as $doc) {
                $this->assertSame('Long Section', $doc->getMetadata()->getTitle());
            }

            // Overflow chunks should have parent_id set
            foreach ($documents as $doc) {
                $this->assertTrue($doc->getMetadata()->hasParentId());
            }
        } finally {
            unlink($tempFile);
        }
    }

    public function testLoadExcludesCurrentFileFromGlobMatches()
    {
        $this->fs->dumpFile($this->tempDir.'/index.rst', "Index\n=====\n\n.. toctree::\n    :glob:\n\n    *\n    components/index\n");
        $this->fs->dumpFile($this->tempDir.'/intro.rst', "Intro\n=====\n\nIntroduction.\n");
        $this->fs->dumpFile($this->tempDir.'/components/index.rst', "Components\n==========\n\n.. toctree::\n    :glob:\n\n    *\n");
        $this->fs->dumpFile($this->tempDir.'/components/form.rst', "Form\n====\n\nThe Form component.\n");
        $logger = $this->createWarningCollector();

        $documents = $this->loadAtMost(new RstToctreeLoader(new RstLoader(), false, $logger), $this->tempDir.'/index.rst', 10);

        $this->assertSame(['Components', 'Form', 'Index', 'Intro'], $this->titlesOf($documents));
        $this->assertSame([], $logger->warnings);
    }

    public function testLoadSkipsFilesAlreadyLoadedThroughACycle()
    {
        $this->fs->dumpFile($this->tempDir.'/index.rst', "Index\n=====\n\n.. toctree::\n\n    a\n");
        $this->fs->dumpFile($this->tempDir.'/a.rst', "Page A\n======\n\n.. toctree::\n\n    b\n    a\n");
        $this->fs->dumpFile($this->tempDir.'/b.rst', "Page B\n======\n\n.. toctree::\n\n    index\n    ./a\n");
        $logger = $this->createWarningCollector();

        $documents = $this->loadAtMost(new RstToctreeLoader(new RstLoader(), false, $logger), $this->tempDir.'/index.rst', 10);

        $this->assertSame(['Index', 'Page A', 'Page B'], $this->titlesOf($documents));
        $this->assertCount(3, $logger->warnings);
    }

    public function testLoadSkipsEntriesOutsideTheRootDirectory()
    {
        $this->createTreeWithOutsideFiles(".. toctree::\n\n    intro\n    ../outside\n    /../outside\n    ../docs-other/page\n    linked-file\n    linked-dir/page\n");
        $logger = $this->createWarningCollector();

        $loader = new RstToctreeLoader(new RstLoader(), false, $logger);
        $documents = iterator_to_array($loader->load($this->tempDir.'/docs/index.rst'), false);

        $this->assertSame(['Index', 'Intro'], $this->titlesOf($documents));
        $this->assertCount(5, $logger->warnings);
        foreach ($logger->warnings as $warning) {
            $this->assertStringContainsString('not a file inside the documentation root', $warning);
        }
    }

    public function testLoadSkipsGlobMatchesOutsideTheRootDirectory()
    {
        $this->createTreeWithOutsideFiles(".. toctree::\n    :glob:\n\n    intro\n    ../*\n    linked-dir/*\n");
        $logger = $this->createWarningCollector();

        $loader = new RstToctreeLoader(new RstLoader(), false, $logger);
        $documents = iterator_to_array($loader->load($this->tempDir.'/docs/index.rst'), false);

        $this->assertSame(['Index', 'Intro'], $this->titlesOf($documents));
        $this->assertCount(2, $logger->warnings);
    }

    public function testLoadThrowsForEntryOutsideTheRootDirectory()
    {
        $this->createTreeWithOutsideFiles(".. toctree::\n\n    ../outside\n");

        $loader = new RstToctreeLoader(new RstLoader(), true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Toctree entry "../outside" resolved to "'.$this->tempDir.'/docs/../outside.rst" which is not a file inside the documentation root "'.$this->tempDir.'/docs".');
        iterator_to_array($loader->load($this->tempDir.'/docs/index.rst'), false);
    }

    public function testLoadFollowsEntriesResolvingInsideTheRootDirectory()
    {
        $this->fs->dumpFile($this->tempDir.'/docs/index.rst', "Index\n=====\n\n.. toctree::\n\n    guide/index\n    setup-link\n");
        $this->fs->dumpFile($this->tempDir.'/docs/intro.rst', "Intro\n=====\n\nInside the root.\n");
        $this->fs->dumpFile($this->tempDir.'/docs/guide/index.rst', "Guide\n=====\n\n.. toctree::\n\n    ../intro\n");
        $this->fs->dumpFile($this->tempDir.'/docs/guide/setup.rst', "Setup\n=====\n\nInside the root.\n");
        $this->fs->symlink('guide/setup.rst', $this->tempDir.'/docs/setup-link.rst');
        $this->fs->symlink($this->tempDir.'/docs', $this->tempDir.'/docs-link');

        $loader = new RstToctreeLoader(new RstLoader(), true);
        $documents = iterator_to_array($loader->load($this->tempDir.'/docs-link/index.rst'), false);

        $this->assertSame(['Guide', 'Index', 'Intro', 'Setup'], $this->titlesOf($documents));
    }

    /**
     * @return list<DocumentInterface>
     */
    private function loadAtMost(RstToctreeLoader $loader, string $source, int $limit): array
    {
        $documents = [];
        foreach ($loader->load($source) as $document) {
            $documents[] = $document;
            if (\count($documents) >= $limit) {
                break;
            }
        }

        return $documents;
    }

    private function createTreeWithOutsideFiles(string $toctree): void
    {
        $this->fs->dumpFile($this->tempDir.'/outside.rst', "Outside\n=======\n\nOutside the root.\n");
        $this->fs->dumpFile($this->tempDir.'/docs-other/page.rst', "Sibling\n=======\n\nOutside the root.\n");
        $this->fs->dumpFile($this->tempDir.'/docs/intro.rst', "Intro\n=====\n\nInside the root.\n");
        $this->fs->dumpFile($this->tempDir.'/docs/index.rst', "Index\n=====\n\n".$toctree);
        $this->fs->symlink('../outside.rst', $this->tempDir.'/docs/linked-file.rst');
        $this->fs->symlink('../docs-other', $this->tempDir.'/docs/linked-dir');
    }

    /**
     * @return AbstractLogger&object{warnings: list<string>}
     */
    private function createWarningCollector(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /**
             * @var list<string>
             */
            public array $warnings = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if ('warning' === $level) {
                    $this->warnings[] = (string) $message;
                }
            }
        };
    }

    /**
     * @param list<DocumentInterface> $documents
     *
     * @return list<string>
     */
    private function titlesOf(array $documents): array
    {
        $titles = \array_map(
            static fn (DocumentInterface $doc): string => $doc->getMetadata()->getTitle() ?? '',
            $documents,
        );
        sort($titles);

        return $titles;
    }
}
