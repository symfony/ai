<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Bridge\Monolog\Tests\Capability;

use HelgeSverre\Toon\DecodeOptions;
use HelgeSverre\Toon\Toon;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Attribute\MateTool;
use Symfony\AI\Mate\Bridge\Monolog\Capability\LogSearchTool;
use Symfony\AI\Mate\Bridge\Monolog\Service\LogParser;
use Symfony\AI\Mate\Bridge\Monolog\Service\LogReader;
use Symfony\AI\Mate\Bridge\Monolog\Tests\AssertsOutputSchemaTrait;
use Symfony\AI\Mate\Discovery\DocBlockParser;
use Symfony\AI\Mate\Discovery\SchemaGenerator;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\AI\Mate\Exception\InvalidArgumentException;

/**
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class LogSearchToolTest extends TestCase
{
    use AssertsOutputSchemaTrait;

    private string $fixturesDir;
    private LogSearchTool $tool;

    protected function setUp(): void
    {
        $this->fixturesDir = \dirname(__DIR__).'/Fixtures';
        $parser = new LogParser();
        $reader = new LogReader($parser, $this->fixturesDir);
        $this->tool = new LogSearchTool($reader);
    }

    public function testSearchByTextTerm()
    {
        $result = $this->decodeUntrusted($this->tool->search('logged in'));

        $this->assertArrayHasKey('entries', $result);
        $this->assertNotEmpty($result['entries']);
        $this->assertCount(1, $result['entries']);
        $this->assertStringContainsString('User logged in', $result['entries'][0]['message']);
    }

    public function testSearchByTextTermReturnsEmptyWhenNotFound()
    {
        $result = $this->decodeUntrusted($this->tool->search('nonexistent search term xyz'), DecodeOptions::lenient());

        $this->assertArrayHasKey('entries', $result);
        $this->assertEmpty($result['entries']);
    }

    public function testSearchByLevel()
    {
        $result = $this->decodeUntrusted($this->tool->search('', false, 'ERROR'));

        $this->assertArrayHasKey('entries', $result);
        $this->assertNotEmpty($result['entries']);

        foreach ($result['entries'] as $entry) {
            $this->assertSame('ERROR', $entry['level']);
        }
    }

    public function testSearchByChannel()
    {
        $result = $this->decodeUntrusted($this->tool->search('', false, null, 'security'));

        $this->assertArrayHasKey('entries', $result);
        $this->assertNotEmpty($result['entries']);

        foreach ($result['entries'] as $entry) {
            $this->assertSame('security', $entry['channel']);
        }
    }

    public function testSearchWithLimit()
    {
        $result = $this->decodeUntrusted($this->tool->search('', false, null, null, null, null, null, 2));

        $this->assertArrayHasKey('entries', $result);
        $this->assertLessThanOrEqual(2, \count($result['entries']));
    }

    public function testSearchReportsExactTotalWhenNotTruncated()
    {
        $result = $this->decodeUntrusted($this->tool->search('', false, 'ERROR'));

        // sample.log + sample.json.log carry exactly 2 ERROR entries (see testReadAllWithLevelFilter)
        $this->assertCount(2, $result['entries']);
        $this->assertSame(2, $result['total_matched']);
        $this->assertFalse($result['truncated']);
    }

    public function testSearchSignalsTruncationWhenPageFillsAtLimit()
    {
        $tempDir = sys_get_temp_dir().'/mate-log-search-tool-test-'.uniqid();
        mkdir($tempDir, 0755, true);

        $lines = [];
        for ($i = 1; $i <= 150; ++$i) {
            $lines[] = \sprintf('[2024-01-01 00:%02d:%02d] app.ERROR: Error number %d [] []', intdiv($i, 60), $i % 60, $i);
        }
        file_put_contents($tempDir.'/app.log', implode("\n", $lines)."\n");

        try {
            $tool = new LogSearchTool(new LogReader(new LogParser(), $tempDir));

            // default limit is 100, the file carries 150 matching entries: reading still
            // stops at limit, total_matched does not reach past it
            $result = $this->decodeUntrusted($tool->search('', false, 'ERROR'));

            $this->assertCount(100, $result['entries']);
            $this->assertSame(100, $result['total_matched'], 'total_matched is the size of the returned page, not an exact total beyond limit');
            $this->assertTrue($result['truncated'], 'truncated signals the page filled up, i.e. more matches may exist');
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    public function testSearchRegex()
    {
        $result = $this->decodeUntrusted($this->tool->search('Database.*failed', true));

        $this->assertArrayHasKey('entries', $result);
        $this->assertNotEmpty($result['entries']);
        $this->assertStringContainsString('Database connection failed', $result['entries'][0]['message']);
    }

    public function testSearchRegexWithDelimiters()
    {
        $result = $this->decodeUntrusted($this->tool->search('/User.*logged/i', true));

        $this->assertArrayHasKey('entries', $result);
        $this->assertNotEmpty($result['entries']);
    }

    public function testSearchRegexByLevel()
    {
        $result = $this->decodeUntrusted($this->tool->search('.*', true, 'WARNING'));

        $this->assertArrayHasKey('entries', $result);
        $this->assertNotEmpty($result['entries']);

        foreach ($result['entries'] as $entry) {
            $this->assertSame('WARNING', $entry['level']);
        }
    }

    public function testSearchContext()
    {
        $result = $this->decodeUntrusted($this->tool->searchContext('user_id', '123'));

        $this->assertArrayHasKey('entries', $result);
        $this->assertNotEmpty($result['entries']);
        $this->assertArrayHasKey('user_id', $result['entries'][0]['context']);
        $this->assertSame(123, $result['entries'][0]['context']['user_id']);
    }

    public function testSearchContextReturnsEmptyWhenKeyNotFound()
    {
        $result = $this->decodeUntrusted($this->tool->searchContext('nonexistent_key', 'value'), DecodeOptions::lenient());

        $this->assertArrayHasKey('entries', $result);
        $this->assertEmpty($result['entries']);
    }

    public function testSearchContextByLevel()
    {
        $result = $this->decodeUntrusted($this->tool->searchContext('error', 'Connection', 'ERROR'));

        $this->assertArrayHasKey('entries', $result);
        $this->assertNotEmpty($result['entries']);
    }

    public function testTail()
    {
        // A checkout gives both fixtures the same mtime, so which one is "newest" would
        // otherwise depend on LogReader's tie-break rule rather than this test's intent.
        touch($this->fixturesDir.'/sample.json.log', time() + 60);

        $result = $this->decodeUntrusted($this->tool->tail(10));

        // tail() reads only the newest file of the context (sample.json.log, 5 entries).
        $this->assertArrayHasKey('entries', $result);
        $this->assertNotEmpty($result['entries']);
        $this->assertLessThanOrEqual(10, \count($result['entries']));
        $this->assertSame(5, $result['total_matched']);
        $this->assertFalse($result['truncated']);
    }

    public function testTailReportsTruncationWhenMatchesExceedLimit()
    {
        $tempDir = sys_get_temp_dir().'/mate-log-search-tool-test-'.uniqid();
        mkdir($tempDir, 0755, true);

        $lines = [];
        for ($i = 1; $i <= 30; ++$i) {
            $lines[] = \sprintf('[2024-01-01 00:%02d:00] app.ERROR: Error number %d [] []', $i, $i);
        }
        file_put_contents($tempDir.'/app.log', implode("\n", $lines)."\n");

        try {
            $tool = new LogSearchTool(new LogReader(new LogParser(), $tempDir));

            $result = $this->decodeUntrusted($tool->tail(10, 'ERROR'));

            $this->assertCount(10, $result['entries']);
            $this->assertSame(30, $result['total_matched']);
            $this->assertTrue($result['truncated']);
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    public function testTailWithLevel()
    {
        $result = $this->decodeUntrusted($this->tool->tail(10, 'INFO'));

        $this->assertArrayHasKey('entries', $result);
        foreach ($result['entries'] as $entry) {
            $this->assertSame('INFO', $entry['level']);
        }
    }

    public function testTailWithChannel()
    {
        $result = $this->decodeUntrusted($this->tool->tail(10, null, null, 'security'));

        $this->assertArrayHasKey('entries', $result);
        $this->assertNotEmpty($result['entries']);
        foreach ($result['entries'] as $entry) {
            $this->assertSame('security', $entry['channel']);
        }
    }

    public function testListFiles()
    {
        $result = $this->decodeUntrusted($this->tool->listFiles());

        $this->assertArrayHasKey('files', $result);
        $this->assertNotEmpty($result['files']);

        foreach ($result['files'] as $file) {
            $this->assertArrayHasKey('name', $file);
            $this->assertArrayHasKey('path', $file);
            $this->assertArrayHasKey('size', $file);
            $this->assertArrayHasKey('modified', $file);
        }
    }

    public function testListChannels()
    {
        $result = $this->decodeUntrusted($this->tool->listChannels());

        $this->assertArrayHasKey('channels', $result);
        $this->assertNotEmpty($result['channels']);
        $this->assertContains('app', $result['channels']);
        $this->assertContains('security', $result['channels']);
    }

    public function testByLevel()
    {
        $result = $this->decodeUntrusted($this->tool->search('', false, 'INFO'));

        $this->assertArrayHasKey('entries', $result);
        $this->assertNotEmpty($result['entries']);

        foreach ($result['entries'] as $entry) {
            $this->assertSame('INFO', $entry['level']);
        }
    }

    public function testByLevelWithLimit()
    {
        $result = $this->decodeUntrusted($this->tool->search('', false, 'INFO', null, null, null, null, 1));

        $this->assertArrayHasKey('entries', $result);
        $this->assertLessThanOrEqual(1, \count($result['entries']));
    }

    public function testSearchReturnsLogEntryArrayStructure()
    {
        $result = $this->decodeUntrusted($this->tool->search('logged'));

        $this->assertArrayHasKey('entries', $result);
        $this->assertNotEmpty($result['entries']);

        $entry = $result['entries'][0];
        $this->assertArrayHasKey('datetime', $entry);
        $this->assertArrayHasKey('channel', $entry);
        $this->assertArrayHasKey('level', $entry);
        $this->assertArrayHasKey('message', $entry);
        $this->assertArrayHasKey('context', $entry);
        $this->assertArrayHasKey('extra', $entry);
        $this->assertArrayHasKey('source_file', $entry);
        $this->assertArrayHasKey('line_number', $entry);
    }

    public function testSearchOmitsKernelContextForSingleLogDirectory()
    {
        $result = $this->decodeUntrusted($this->tool->search('logged'));

        $this->assertArrayNotHasKey('kernel_context', $result['entries'][0]);
    }

    public function testSearchStampsKernelContextForMultipleLogDirectories()
    {
        $tool = $this->createMultiKernelTool();

        $result = $this->decodeUntrusted($tool->search('logged'));

        $this->assertNotEmpty($result['entries']);
        $this->assertSame('website', $result['entries'][0]['kernel_context']);
    }

    public function testSearchFiltersByKernelContext()
    {
        $tool = $this->createMultiKernelTool();

        $result = $this->decodeUntrusted($tool->search('', false, 'ERROR', null, null, null, null, 100, 'admin'));

        $this->assertCount(1, $result['entries']);
        $this->assertSame('admin', $result['entries'][0]['kernel_context']);
        $this->assertStringContainsString('Critical system error', $result['entries'][0]['message']);
    }

    public function testSearchContextFiltersByKernelContext()
    {
        $tool = $this->createMultiKernelTool();

        $result = $this->decodeUntrusted($tool->searchContext('test', 'UserControllerTest', null, null, 100, 'admin'));

        $this->assertCount(2, $result['entries']);
        foreach ($result['entries'] as $entry) {
            $this->assertSame('admin', $entry['kernel_context']);
        }
    }

    public function testListFilesIncludesKernelContextForMultipleLogDirectories()
    {
        $tool = $this->createMultiKernelTool();

        $result = $this->decodeUntrusted($tool->listFiles(null, 'admin'));

        $this->assertCount(2, $result['files']);
        foreach ($result['files'] as $file) {
            $this->assertSame('admin', $file['kernel_context']);
        }
    }

    public function testListChannelsFiltersByKernelContext()
    {
        $tool = $this->createMultiKernelTool();

        $result = $this->decodeUntrusted($tool->listChannels('admin'));

        $this->assertContains('test', $result['channels']);
        $this->assertNotContains('security', $result['channels']);
    }

    public function testTailFiltersByKernelContext()
    {
        $tool = $this->createMultiKernelTool();

        $result = $this->decodeUntrusted($tool->tail(10, null, null, null, 'admin'));

        $this->assertCount(2, $result['entries']);
        foreach ($result['entries'] as $entry) {
            $this->assertSame('admin', $entry['kernel_context']);
        }
    }

    public function testSearchWithoutTermFiltersByLevelOnly()
    {
        // Regression test: an ERROR-level entry whose message never contains the literal
        // word "error" must still be found when filtering by level alone, without a term.
        $result = $this->decodeUntrusted($this->createTermOptionalTool()->search(null, false, 'ERROR'));

        $this->assertArrayHasKey('entries', $result);
        $this->assertCount(1, $result['entries']);
        $this->assertSame('ERROR', $result['entries'][0]['level']);
        $this->assertStringContainsString('No route found', $result['entries'][0]['message']);
    }

    public function testSearchWithoutTermFiltersByChannelOnly()
    {
        $result = $this->decodeUntrusted($this->createTermOptionalTool()->search(null, false, null, 'security'));

        $this->assertArrayHasKey('entries', $result);
        $this->assertCount(1, $result['entries']);
        $this->assertSame('security', $result['entries'][0]['channel']);
    }

    public function testSearchWithoutTermReturnsAllEntriesWithinBounds()
    {
        $result = $this->decodeUntrusted($this->createTermOptionalTool()->search());

        $this->assertArrayHasKey('entries', $result);
        $this->assertCount(3, $result['entries']);
    }

    public function testSearchWithTermStillFiltersByText()
    {
        $result = $this->decodeUntrusted($this->createTermOptionalTool()->search('Deprecated'));

        $this->assertArrayHasKey('entries', $result);
        $this->assertCount(1, $result['entries']);
        $this->assertStringContainsString('Deprecated function called', $result['entries'][0]['message']);
    }

    public function testSearchRegexWithoutTermThrows()
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createTermOptionalTool()->search(null, true);
    }

    public function testSearchSchemaDoesNotRequireTerm()
    {
        $method = new \ReflectionMethod(LogSearchTool::class, 'search');
        $schema = (new SchemaGenerator(new DocBlockParser()))->generate($method);

        $this->assertNotContains('term', $schema['required'] ?? []);
        $this->assertSame(['null', 'string'], $schema['properties']['term']['type']);
    }

    public function testSearchReadsCompressedRotationsAfterThePlainFiles()
    {
        $dir = $this->createDirectoryWithCompressedRotation();

        try {
            $tool = new LogSearchTool(new LogReader(new LogParser(), $dir));

            $result = $this->decodeUntrusted($tool->search('Deploy'));

            $this->assertSame(['dev.log', 'dev-2026-09-26.log.gz'], array_column($result['entries'], 'source_file'));
            $this->assertSame([], $result['skipped_files']);
        } finally {
            $this->removeDirectory($dir);
        }
    }

    public function testSearchContextReadsCompressedRotations()
    {
        $dir = $this->createDirectoryWithCompressedRotation();

        try {
            $tool = new LogSearchTool(new LogReader(new LogParser(), $dir));

            $result = $this->decodeUntrusted($tool->searchContext('user_id', '1187'));

            $this->assertSame(['dev-2026-09-26.log.gz'], array_column($result['entries'], 'source_file'));
        } finally {
            $this->removeDirectory($dir);
        }
    }

    public function testSearchReportsNoSkippedFilesWithoutCompressedRotations()
    {
        $result = $this->decodeUntrusted($this->tool->search('logged in'));

        $this->assertSame([], $result['skipped_files']);
    }

    public function testSearchNamesACompressedRotationItStoppedReadingAtTheCap()
    {
        $dir = $this->createDirectoryWithCompressedRotation();

        try {
            $tool = new LogSearchTool(new LogReader(new LogParser(), $dir, 10));

            $result = $this->decodeUntrusted($tool->search('Deploy'), DecodeOptions::lenient());

            $this->assertSame(['dev.log'], array_column($result['entries'], 'source_file'));
            $this->assertEqualsCanonicalizing(['dev-2026-09-26.log.gz', 'dev.log.1.gz'], $result['skipped_files']);
        } finally {
            $this->removeDirectory($dir);
        }
    }

    public function testListFilesListsCompressedRotations()
    {
        $dir = $this->createDirectoryWithCompressedRotation();

        try {
            $tool = new LogSearchTool(new LogReader(new LogParser(), $dir));

            $result = $this->decodeUntrusted($tool->listFiles());

            $this->assertEqualsCanonicalizing(['dev.log', 'dev-2026-09-26.log.gz', 'dev.log.1.gz'], array_column($result['files'], 'name'));
            $this->assertSame([], $result['skipped_files']);
        } finally {
            $this->removeDirectory($dir);
        }
    }

    public function testSearchMatchesItsOutputSchema()
    {
        $schema = $this->outputSchema('search');

        $this->assertMatchesOutputSchema($schema, $this->decodeUntrusted($this->tool->search('logged in')));
        $this->assertMatchesOutputSchema($schema, $this->decodeUntrusted($this->tool->search('', level: 'ERROR')));
        $this->assertMatchesOutputSchema($schema, $this->decodeUntrusted($this->tool->search('nonexistent search term xyz'), DecodeOptions::lenient()));
        $this->assertMatchesOutputSchema($schema, $this->decodeUntrusted($this->tool->search('logged', limit: 1)));
    }

    public function testSearchMatchesItsOutputSchemaWithKernelContextAndSkippedFiles()
    {
        $schema = $this->outputSchema('search');

        $result = $this->decodeUntrusted($this->createMultiKernelTool()->search('logged'));
        $this->assertArrayHasKey('kernel_context', $result['entries'][0]);
        $this->assertMatchesOutputSchema($schema, $result);

        $dir = $this->createDirectoryWithCompressedRotation();
        try {
            $tool = new LogSearchTool(new LogReader(new LogParser(), $dir));
            $this->assertMatchesOutputSchema($schema, $this->decodeUntrusted($tool->search('')));
        } finally {
            $this->removeDirectory($dir);
        }
    }

    public function testSearchTruncatedMatchesItsOutputSchema()
    {
        $tempDir = sys_get_temp_dir().'/mate-log-search-tool-test-'.uniqid();
        mkdir($tempDir, 0755, true);
        file_put_contents($tempDir.'/app.log', "[2024-01-01 00:00:01] app.ERROR: One {\"user\":1} {\"ip\":\"127.0.0.1\"}\n[2024-01-01 00:00:02] app.ERROR: Two [] []\n");

        try {
            $tool = new LogSearchTool(new LogReader(new LogParser(), $tempDir));
            $result = $this->decodeUntrusted($tool->search('', limit: 2));

            $this->assertTrue($result['truncated']);
            $this->assertMatchesOutputSchema($this->outputSchema('search'), $result);
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    public function testSearchContextMatchesItsOutputSchema()
    {
        $schema = $this->outputSchema('searchContext');

        $this->assertMatchesOutputSchema($schema, $this->decodeUntrusted($this->tool->searchContext('user_id', '123')));
        $this->assertMatchesOutputSchema($schema, $this->decodeUntrusted($this->tool->searchContext('nonexistent_key', 'x'), DecodeOptions::lenient()));
    }

    public function testTailMatchesItsOutputSchema()
    {
        $schema = $this->outputSchema('tail');

        $this->assertMatchesOutputSchema($schema, $this->decodeUntrusted($this->tool->tail()));
        $this->assertMatchesOutputSchema($schema, $this->decodeUntrusted($this->tool->tail(1)));
        $this->assertMatchesOutputSchema($schema, $this->decodeUntrusted($this->createMultiKernelTool()->tail()));
        $this->assertMatchesOutputSchema($schema, $this->decodeUntrusted($this->tool->tail(level: 'EMERGENCY'), DecodeOptions::lenient()));
    }

    public function testListFilesMatchesItsOutputSchema()
    {
        $schema = $this->outputSchema('listFiles');

        $this->assertMatchesOutputSchema($schema, $this->decodeUntrusted($this->tool->listFiles()));
        $this->assertMatchesOutputSchema($schema, $this->decodeUntrusted($this->createMultiKernelTool()->listFiles()));
        $this->assertMatchesOutputSchema($schema, $this->decodeUntrusted($this->tool->listFiles(environment: 'nonexistent'), DecodeOptions::lenient()));
    }

    public function testListChannelsMatchesItsOutputSchema()
    {
        $schema = $this->outputSchema('listChannels');

        $this->assertMatchesOutputSchema($schema, $this->decodeUntrusted($this->tool->listChannels()));
        $this->assertMatchesOutputSchema($schema, $this->decodeUntrusted($this->createMultiKernelTool()->listChannels(kernelContext: 'admin')));
    }

    public function testToolDescriptionsMentionSkippedFiles()
    {
        $reflection = new \ReflectionClass(LogSearchTool::class);

        foreach (['search', 'searchContext', 'listFiles'] as $method) {
            $attribute = $reflection->getMethod($method)->getAttributes()[0]->newInstance();

            $this->assertStringContainsString('skipped_files', $attribute->description ?? '');
        }
    }

    private function createDirectoryWithCompressedRotation(): string
    {
        $dir = sys_get_temp_dir().'/monolog_gz_'.uniqid();
        mkdir($dir);
        file_put_contents($dir.'/dev.log', "[2026-09-27 08:01:00] app.INFO: Deploy finished {\"user_id\":1251} []\n");
        file_put_contents($dir.'/dev-2026-09-26.log.gz', (string) gzencode("[2026-09-26 16:11:00] app.ERROR: Deploy broke {\"user_id\":1187} []\n"));
        file_put_contents($dir.'/dev.log.1.gz', (string) gzencode("[2026-09-25 10:00:00] app.INFO: Older {} []\n"));

        return $dir;
    }

    /**
     * @return array<string, mixed>
     */
    private function outputSchema(string $method): array
    {
        $schema = (new \ReflectionMethod(LogSearchTool::class, $method))->getAttributes(MateTool::class)[0]->newInstance()->outputSchema;

        $this->assertIsArray($schema);

        return $schema;
    }

    private function createMultiKernelTool(): LogSearchTool
    {
        return new LogSearchTool(new LogReader(new LogParser(), [
            'website' => $this->fixturesDir,
            'admin' => $this->fixturesDir.'/logs',
        ]));
    }

    private function createTermOptionalTool(): LogSearchTool
    {
        return new LogSearchTool(new LogReader(new LogParser(), $this->fixturesDir.'/term-optional'));
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir.'/'.$file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

    /**
     * Decodes a tool response that is expected to carry the untrusted-data
     * envelope, asserts the security notice is present, and returns the payload.
     *
     * @return array<string, mixed>
     */
    private function decodeUntrusted(string $response, ?DecodeOptions $options = null): array
    {
        $decoded = null !== $options ? Toon::decode($response, $options) : Toon::decode($response);

        $this->assertIsArray($decoded);
        $this->assertSame(ResponseEncoder::UNTRUSTED_NOTICE, $decoded['_security_notice']);

        return $decoded['untrusted_data'];
    }
}
