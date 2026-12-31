<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Codex\Tests;

use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Codex\Codex;
use Symfony\AI\Platform\Bridge\Codex\Contract\CodexContract;
use Symfony\AI\Platform\Bridge\Codex\Exception\CliNotFoundException;
use Symfony\AI\Platform\Bridge\Codex\ModelClient;
use Symfony\AI\Platform\Bridge\Codex\RawProcessResult;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\MissingModelSupportException;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

/**
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class ModelClientTest extends TestCase
{
    private static string $binary;

    public static function setUpBeforeClass(): void
    {
        self::$binary = file_exists('/usr/bin/echo') ? '/usr/bin/echo' : '/bin/echo';
    }

    public function testSupportsCodex()
    {
        $client = new ModelClient();

        $this->assertTrue($client->supports(new Codex('gpt-5-codex')));
    }

    public function testDoesNotSupportOtherModels()
    {
        $client = new ModelClient();

        $this->assertFalse($client->supports(new Model('sonnet')));
    }

    public function testThrowsExceptionWhenCliNotFound()
    {
        $client = new ModelClient('/non/existent/binary/that/does/not/exist');

        $this->expectException(CliNotFoundException::class);
        $this->expectExceptionMessage('The "codex" CLI binary was not found.');

        $client->buildCommand('Hello');
    }

    public function testBuildCommandWithDefaults()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello, World!');

        $this->assertSame([self::$binary, 'exec', '--json', 'Hello, World!'], $command);
    }

    public function testBuildCommandWithModel()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', ['model' => 'gpt-5-codex']);

        $this->assertContains('--model', $command);
        $this->assertContains('gpt-5-codex', $command);
    }

    public function testBuildCommandWithSandbox()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', ['sandbox' => 'workspace-write']);

        $this->assertContains('--sandbox', $command);
        $this->assertContains('workspace-write', $command);
    }

    public function testBuildCommandWithImage()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', ['image' => '/path/to/image.png']);

        $this->assertSame([
            self::$binary,
            'exec', '--json',
            '--image', '/path/to/image.png',
            '--', 'Hello',
        ], $command);
    }

    public function testBuildCommandWithAllowedToolsThrowsException()
    {
        $client = new ModelClient(self::$binary);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "tools" and "allowed_tools" options are not supported, "codex exec" has no option to restrict its tools.');

        $client->buildCommand('Hello', ['allowed_tools' => ['Bash', 'Read']]);
    }

    public function testBuildCommandWithAllOptions()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', [
            'model' => 'gpt-5-codex',
            'sandbox' => 'workspace-write',
        ]);

        $expected = [
            self::$binary,
            'exec', '--json',
            '--model', 'gpt-5-codex',
            '--sandbox', 'workspace-write',
            'Hello',
        ];

        $this->assertSame($expected, $command);
    }

    #[IgnoreDeprecations]
    public function testBuildCommandTriggersDeprecationForAskForApproval()
    {
        $client = new ModelClient(self::$binary);

        $this->expectUserDeprecationMessageMatches('/ask_for_approval/');

        $command = $client->buildCommand('Hello', ['ask_for_approval' => 'on-request']);

        $this->assertNotContains('--ask-for-approval', $command);
        $this->assertSame([self::$binary, 'exec', '--json', 'Hello'], $command);
    }

    public function testBuildCommandWithDangerouslyBypassApprovalsAndSandbox()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', [
            'dangerously_bypass_approvals_and_sandbox' => true,
        ]);

        $this->assertSame([
            self::$binary,
            'exec', '--json',
            '--dangerously-bypass-approvals-and-sandbox',
            'Hello',
        ], $command);
    }

    public function testBuildCommandWithToolNamesThrowsException()
    {
        $client = new ModelClient(self::$binary);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "tools" and "allowed_tools" options are not supported, "codex exec" has no option to restrict its tools.');

        $client->buildCommand('Hello', ['tools' => ['Bash', 'Read']]);
    }

    public function testBuildCommandPassesUnknownOptionsAsFlags()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', ['custom_flag' => 'value']);

        $this->assertContains('--custom-flag', $command);
        $this->assertContains('value', $command);
    }

    public function testBuildCommandHandlesBooleanTrueAsFlag()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', ['search' => true]);

        $this->assertContains('--search', $command);
    }

    public function testBuildCommandSkipsBooleanFalse()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', ['search' => false]);

        $this->assertNotContains('--search', $command);
    }

    public function testRequestReturnsRawProcessResult()
    {
        $client = new ModelClient(self::$binary);
        $model = new Codex('gpt-5-codex');

        $result = $client->request($model, 'Hello');

        $this->assertInstanceOf(RawProcessResult::class, $result);
    }

    public function testRequestPassesModelNameToCommand()
    {
        $client = new ModelClient(self::$binary);
        $model = new Codex('gpt-5-codex');

        $result = $client->request($model, 'Hello');
        $commandLine = $result->getObject()->getCommandLine();

        $this->assertStringContainsString('--model', $commandLine);
        $this->assertStringContainsString('gpt-5-codex', $commandLine);
    }

    public function testRequestUsesPromptFromNormalizedPayload()
    {
        $client = new ModelClient(self::$binary);
        $model = new Codex('gpt-5-codex');

        $payload = ['prompt' => 'What is PHP?', 'system_prompt' => 'You are helpful.'];

        $result = $client->request($model, $payload);
        $commandLine = $result->getObject()->getCommandLine();

        $this->assertStringContainsString('What is PHP?', $commandLine);
        $this->assertStringContainsString('You are helpful.', $commandLine);
    }

    public function testRequestUsesStringPayloadDirectly()
    {
        $client = new ModelClient(self::$binary);
        $model = new Codex('gpt-5-codex');

        $result = $client->request($model, 'Hello, World!');
        $commandLine = $result->getObject()->getCommandLine();

        $this->assertStringContainsString('Hello, World!', $commandLine);
    }

    public function testRequestAddsDefaultSandbox()
    {
        $client = new ModelClient(self::$binary);
        $model = new Codex('gpt-5-codex');

        $result = $client->request($model, 'Hello');
        $commandLine = $result->getObject()->getCommandLine();

        $this->assertStringContainsString('--sandbox', $commandLine);
        $this->assertStringContainsString('read-only', $commandLine);
    }

    public function testRequestPrependsSystemPromptToPrompt()
    {
        $client = new ModelClient(self::$binary);
        $model = new Codex('gpt-5-codex');

        $payload = ['prompt' => 'What is PHP?', 'system_prompt' => 'You are a pirate.'];
        $result = $client->request($model, $payload);
        $commandLine = $result->getObject()->getCommandLine();

        $this->assertStringContainsString('[System]', $commandLine);
        $this->assertStringContainsString('You are a pirate.', $commandLine);
        $this->assertStringContainsString('[User]', $commandLine);
        $this->assertStringContainsString('What is PHP?', $commandLine);
        // system_prompt should not be passed as a flag
        $this->assertStringNotContainsString('--system-prompt', $commandLine);
    }

    public function testRequestWithToolDefinitionsThrowsException()
    {
        $client = new ModelClient(self::$binary);
        $model = new Codex('gpt-5-codex');

        $this->expectException(MissingModelSupportException::class);
        $this->expectExceptionMessage('Model "gpt-5-codex" (Symfony\AI\Platform\Bridge\Codex\Codex) does not support "tool calling".');

        $client->request($model, 'Hello', ['tools' => self::toolDefinitions($model)]);
    }

    public function testRequestWithToolNamesAndDefinitionsThrowsMissingModelSupportException()
    {
        $client = new ModelClient(self::$binary);
        $model = new Codex('gpt-5-codex');

        $this->expectException(MissingModelSupportException::class);

        $client->request($model, 'Hello', ['tools' => ['Read', ...self::toolDefinitions($model)]]);
    }

    public function testRequestDoesNotPassHttpOptionsAsFlags()
    {
        $client = new ModelClient(self::$binary);
        $model = new Codex('gpt-5-codex');

        $result = $client->request($model, 'Hello', ['http_options' => ['max_duration' => 30]]);
        $commandLine = $result->getObject()->getCommandLine();

        $this->assertStringNotContainsString('--http-options', $commandLine);
    }

    public function testRequestPassesLocalImageFileAndKeepsItOnDisk()
    {
        $imageFile = tempnam(sys_get_temp_dir(), 'symfony_ai_codex_local_');
        $script = tempnam(sys_get_temp_dir(), 'symfony_ai_codex_test_');
        $this->assertIsString($imageFile);
        $this->assertIsString($script);

        file_put_contents($imageFile, "\x89PNG\r\n\x1a\nfake");
        $php = \PHP_BINARY;
        file_put_contents($script, <<<PHP
            #!{$php}
            <?php
            echo json_encode(['type' => 'turn.started']).\PHP_EOL;
            echo json_encode(['type' => 'item.completed', 'item' => ['type' => 'agent_message', 'text' => json_encode(array_slice(\$argv, 1))]]).\PHP_EOL;
            echo json_encode(['type' => 'turn.completed']).\PHP_EOL;
            PHP);
        chmod($script, 0755);

        try {
            $model = new Codex('gpt-5.4');
            $payload = CodexContract::create()->createRequestPayload($model, new MessageBag(
                Message::ofUser('What is in this image?', Image::fromFile($imageFile)),
            ));

            $client = new ModelClient($script);
            $data = $client->request($model, $payload)->getData();
            $args = json_decode($data['item']['text'], true, 512, \JSON_THROW_ON_ERROR);

            $imageIndex = array_search('--image', $args, true);
            $this->assertIsInt($imageIndex);
            $this->assertSame(realpath($imageFile), $args[$imageIndex + 1]);
            $this->assertSame('--', $args[\count($args) - 2]);
            $this->assertSame('What is in this image?', $args[\count($args) - 1]);
            $this->assertFileExists($imageFile);
        } finally {
            unlink($script);
            unlink($imageFile);
        }
    }

    public function testRequestWritesTemporaryImageForBinaryInputAndCleansUpAfterCompletion()
    {
        $script = tempnam(sys_get_temp_dir(), 'symfony_ai_codex_test_');
        $this->assertIsString($script);

        $php = \PHP_BINARY;
        file_put_contents($script, <<<PHP
            #!{$php}
            <?php
            \$args = array_slice(\$argv, 1);
            \$images = [];
            for (\$i = 0; \$i < \count(\$args); ++\$i) {
                if ('--image' === \$args[\$i] && isset(\$args[\$i + 1])) {
                    \$path = \$args[++\$i];
                    \$images[] = [
                        'path' => \$path,
                        'content' => is_file(\$path) ? file_get_contents(\$path) : null,
                        'perms' => is_file(\$path) ? (fileperms(\$path) & 0777) : null,
                    ];
                }
            }
            echo json_encode(['type' => 'turn.started']).\PHP_EOL;
            echo json_encode(['type' => 'item.completed', 'item' => ['type' => 'agent_message', 'text' => json_encode(['args' => \$args, 'images' => \$images])]]).\PHP_EOL;
            echo json_encode(['type' => 'turn.completed']).\PHP_EOL;
            PHP);
        chmod($script, 0755);

        try {
            $model = new Codex('gpt-5.4');
            $payload = CodexContract::create()->createRequestPayload($model, new MessageBag(
                Message::ofUser('Compare these', new Image('png-bytes', 'image/png')),
            ));

            $client = new ModelClient($script);
            $data = $client->request($model, $payload, ['image' => '/explicit/image.jpg'])->getData();
            $captured = json_decode($data['item']['text'], true, 512, \JSON_THROW_ON_ERROR);

            $this->assertCount(2, $captured['images']);
            $tempPath = $captured['images'][0]['path'];
            $this->assertStringEndsWith('.png', $tempPath);
            $this->assertSame('png-bytes', $captured['images'][0]['content']);
            if ('\\' !== \DIRECTORY_SEPARATOR) {
                $this->assertSame(0600, $captured['images'][0]['perms']);
            }
            $this->assertSame('/explicit/image.jpg', $captured['images'][1]['path']);
            $this->assertFileDoesNotExist($tempPath);
        } finally {
            unlink($script);
        }
    }

    public function testRequestCleansUpTemporaryFilesWhenBuildCommandFails()
    {
        $before = glob(sys_get_temp_dir().\DIRECTORY_SEPARATOR.'symfony_ai_codex_*.png') ?: [];

        $model = new Codex('gpt-5.4');
        $payload = CodexContract::create()->createRequestPayload($model, new MessageBag(
            Message::ofUser('Check this', new Image('png-bytes', 'image/png')),
        ));

        $client = new ModelClient(self::$binary);

        try {
            $client->request($model, $payload, ['tools' => ['Read']]);
            $this->fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException) {
        }

        $after = glob(sys_get_temp_dir().\DIRECTORY_SEPARATOR.'symfony_ai_codex_*.png') ?: [];
        $this->assertSame($before, $after);
    }

    public function testRequestThrowsOnMalformedImageEntry()
    {
        $client = new ModelClient(self::$binary);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Each image entry must contain either a "path" or base64 "data" and "format".');

        $client->request(new Codex('gpt-5.4'), ['prompt' => 'Check this', 'images' => [['invalid' => true]]]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function toolDefinitions(Codex $model): array
    {
        return CodexContract::create()->createToolOption([
            new Tool(new ExecutionReference(self::class), 'clock', 'Provides the current date and time.'),
        ], $model);
    }
}
