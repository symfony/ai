<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Tests\Command;

use HelgeSverre\Toon\Toon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Mate\Command\ResourcesReadCommand;
use Symfony\AI\Mate\Discovery\CapabilityRegistry;
use Symfony\AI\Mate\Discovery\ReflectionDiscoverer;
use Symfony\AI\Mate\Invocation\HandlerInvoker;
use Symfony\AI\Mate\Invocation\ResourceReader;
use Symfony\AI\Mate\Tests\Command\Fixtures\SampleResources;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class ResourcesReadCommandTest extends TestCase
{
    public function testReadStaticResource()
    {
        $tester = new CommandTester($this->createCommand());

        $tester->execute([
            'uri' => 'sample://greeting',
        ]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $output = $tester->getDisplay();
        $this->assertStringContainsString('Reading Resource: sample://greeting', $output);
        $this->assertStringContainsString('Hello from the Mate test fixture!', $output);
    }

    public function testReadTemplatedResource()
    {
        $tester = new CommandTester($this->createCommand());

        $tester->execute([
            'uri' => 'sample://echo/world',
        ]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $output = $tester->getDisplay();
        $this->assertStringContainsString('Reading Resource: sample://echo/world', $output);
        $this->assertStringContainsString('echo: world', $output);
    }

    public function testReadPrintsTheTextAsPlainText()
    {
        $tester = new CommandTester($this->createCommand());

        $tester->execute(['uri' => 'sample://log'], ['decorated' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());

        // without the style of the title and the labels
        $display = preg_replace('/\e\[[0-9;]*m/', '', $tester->getDisplay());

        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]/', $display);
        $this->assertStringContainsString(" Upload of <error>invoice</error>]52;c;aGVsbG8= failed[2J\nin C:\\<tmp>\tdone", $display);
    }

    public function testReadPrintsTheMetadataAsPlainText()
    {
        $tester = new CommandTester($this->createCommand());

        $tester->execute(['uri' => 'sample://described'], ['decorated' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());

        // without the style of the title, the labels and the definition list
        $display = preg_replace('/\e\[[0-9;]*m/', '', $tester->getDisplay());

        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]/', $display);
        $this->assertMatchesRegularExpression('/^ Name: sample-<error>described<\/error>\[2J$/m', $display);
        $this->assertMatchesRegularExpression('/^ Metadata of <error>an extension<\/error>\[2J$/m', $display);
        $this->assertMatchesRegularExpression('/ URI +sample:\/\/described\/<error>x<\/error>\[2J /', $display);
        $this->assertMatchesRegularExpression('/ MIME Type +text\/<error>x<\/error>\[2J /', $display);
    }

    public function testReadPrintsTheErrorWithoutControlCharacters()
    {
        $tester = new CommandTester($this->createCommand());

        $tester->execute(['uri' => 'sample://broken'], ['decorated' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());

        // without the style and the padding of the error
        $display = preg_replace('/\e\[[0-9;]*[CmX]/', '', $tester->getDisplay());

        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]/', $display);
        $this->assertStringContainsString('Error: Upload of <error>invoice</error>]52;c;aGVsbG8= failed[2J', $display);
    }

    /**
     * @return iterable<string, array{string, \Closure(string): mixed}>
     */
    public static function provideMachineReadableFormats(): iterable
    {
        yield 'json' => ['json', static fn (string $output): mixed => json_decode($output, true, flags: \JSON_THROW_ON_ERROR)];
        yield 'toon' => ['toon', static fn (string $output): mixed => Toon::decode($output)];
    }

    /**
     * @param \Closure(string): mixed $decode
     */
    #[DataProvider('provideMachineReadableFormats')]
    public function testMachineReadableFormatsKeepTheTextUnchanged(string $format, \Closure $decode)
    {
        $tester = new CommandTester($this->createCommand());

        $tester->execute(['uri' => 'sample://log', '--format' => $format]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame((new SampleResources())->getLog(), $decode($tester->getDisplay())[0]['text']);
    }

    public function testReadWithJsonFormat()
    {
        $tester = new CommandTester($this->createCommand());

        $tester->execute([
            'uri' => 'sample://greeting',
            '--format' => 'json',
        ]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $output = $tester->getDisplay();

        $this->assertStringNotContainsString('Reading Resource:', $output);

        $contents = json_decode($output, true);
        $this->assertIsArray($contents);
        $this->assertCount(1, $contents);
        $this->assertSame('sample://greeting', $contents[0]['uri']);
        $this->assertSame('text/plain', $contents[0]['mimeType']);
        $this->assertSame('Hello from the Mate test fixture!', $contents[0]['text']);
    }

    /**
     * An encoded body has to arrive as structure, not as a JSON document escaped inside a JSON
     * string, which the caller would have to parse a second time.
     */
    public function testReadWithJsonFormatUnwrapsAnEncodedBody()
    {
        $tester = new CommandTester($this->createCommand());

        $tester->execute([
            'uri' => 'sample://payload',
            '--format' => 'json',
        ]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());

        $contents = json_decode($tester->getDisplay(), true);
        $this->assertIsArray($contents);
        $this->assertSame(['answer' => 42, 'nested' => ['ok' => true]], $contents[0]['text']);
    }

    public function testUnknownFormatIsRejected()
    {
        $tester = new CommandTester($this->createCommand());

        $tester->execute([
            'uri' => 'sample://greeting',
            '--format' => 'xml',
        ]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Unknown output format "xml"', $tester->getDisplay());
    }

    public function testReadWithToonFormat()
    {
        $tester = new CommandTester($this->createCommand());

        $tester->execute([
            'uri' => 'sample://greeting',
            '--format' => 'toon',
        ]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $output = $tester->getDisplay();

        $contents = Toon::decode($output);
        $this->assertIsArray($contents);
        $this->assertSame('sample://greeting', $contents[0]['uri']);
        $this->assertSame('Hello from the Mate test fixture!', $contents[0]['text']);
    }

    public function testReadWithUnknownUri()
    {
        $tester = new CommandTester($this->createCommand());

        $tester->execute([
            'uri' => 'unknown://does-not-exist',
        ]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $output = $tester->getDisplay();
        $this->assertStringContainsString('Resource "unknown://does-not-exist" not found', $output);
    }

    public function testPickKeepsOnlyTheRequestedPaths()
    {
        $tester = new CommandTester($this->createCommand());

        $tester->execute(['uri' => 'sample://payload', '--pick' => ['nested.ok'], '--format' => 'json']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $json = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame(['nested.ok' => true], $json[0]['text']);
    }

    public function testPickWithPrettyFormatPrintsThePickedJson()
    {
        $tester = new CommandTester($this->createCommand());

        $tester->execute(['uri' => 'sample://payload', '--pick' => ['answer']]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('answer', $tester->getDisplay());
        $this->assertStringNotContainsString('nested', $tester->getDisplay());
    }

    public function testPickReportsPathsWithoutAValue()
    {
        $tester = new CommandTester($this->createCommand());

        $tester->execute(['uri' => 'sample://payload', '--pick' => ['answer', 'missing.path'], '--format' => 'json'], ['capture_stderr_separately' => true]);

        $json = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame(['answer' => 42, 'missing.path' => null], $json[0]['text']);
        $this->assertStringContainsString('Paths without a value: missing.path', $tester->getErrorOutput());
    }

    public function testPickOnPlainTextIsIgnoredWithAWarning()
    {
        $tester = new CommandTester($this->createCommand());

        $tester->execute(['uri' => 'sample://greeting', '--pick' => ['x'], '--format' => 'json'], ['capture_stderr_separately' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Hello from the Mate test fixture!', $tester->getDisplay());
        $this->assertStringContainsString('has no structured content', $tester->getErrorOutput());
    }

    public function testInvalidPickPathFails()
    {
        $tester = new CommandTester($this->createCommand());

        $tester->execute(['uri' => 'sample://payload', '--pick' => ['a..b']]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Invalid path "a..b"', $tester->getDisplay());
    }

    private function createCommand(): ResourcesReadCommand
    {
        $rootDir = __DIR__.'/../..';
        $extensions = [
            '_custom' => ['dirs' => ['tests/Command/Fixtures'], 'includes' => []],
        ];

        $logger = new NullLogger();
        $discoverer = new ReflectionDiscoverer($logger);
        $registry = new CapabilityRegistry($rootDir, $extensions, [], $discoverer, $logger);

        $container = new ContainerBuilder();
        $container->set(SampleResources::class, new SampleResources());

        $reader = new ResourceReader($registry, new HandlerInvoker($container));

        return new class($reader) extends ResourcesReadCommand {
            protected function isToonFormatAvailable(): bool
            {
                return true;
            }
        };
    }
}
