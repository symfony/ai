<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\ClaudeCode\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Anthropic\Claude;
use Symfony\AI\Platform\Bridge\ClaudeCode\ClaudeCode;
use Symfony\AI\Platform\Bridge\ClaudeCode\Contract\ClaudeCodeContract;
use Symfony\AI\Platform\Bridge\ClaudeCode\Exception\CliNotFoundException;
use Symfony\AI\Platform\Bridge\ClaudeCode\ModelClient;
use Symfony\AI\Platform\Bridge\ClaudeCode\RawProcessResult;
use Symfony\AI\Platform\Exception\MissingModelSupportException;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ModelClientTest extends TestCase
{
    private static string $binary;

    public static function setUpBeforeClass(): void
    {
        self::$binary = file_exists('/usr/bin/echo') ? '/usr/bin/echo' : '/bin/echo';
    }

    public function testSupportsClaudeCode()
    {
        $client = new ModelClient();

        $this->assertTrue($client->supports(new ClaudeCode('sonnet')));
    }

    public function testDoesNotSupportOtherModels()
    {
        $client = new ModelClient();

        $this->assertFalse($client->supports(new Claude('claude-3-5-sonnet-latest')));
    }

    public function testThrowsExceptionWhenCliNotFound()
    {
        $client = new ModelClient('/non/existent/binary/that/does/not/exist');

        $this->expectException(CliNotFoundException::class);
        $this->expectExceptionMessage('The "claude" CLI binary was not found.');

        $client->buildCommand('Hello');
    }

    public function testBuildCommandWithDefaults()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello, World!');

        $this->assertSame([self::$binary, '--output-format', 'stream-json', '--verbose', '--include-partial-messages', '-p', 'Hello, World!'], $command);
    }

    public function testBuildCommandWithSystemPrompt()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', ['system_prompt' => 'You are a pirate']);

        $this->assertContains('--system-prompt', $command);
        $this->assertContains('You are a pirate', $command);
    }

    public function testBuildCommandWithModel()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', ['model' => 'sonnet']);

        $this->assertContains('--model', $command);
        $this->assertContains('sonnet', $command);
    }

    public function testBuildCommandWithMaxTurns()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', ['max_turns' => 3]);

        $this->assertContains('--max-turns', $command);
        $this->assertContains('3', $command);
    }

    public function testBuildCommandWithPermissionMode()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', ['permission_mode' => 'plan']);

        $this->assertContains('--permission-mode', $command);
        $this->assertContains('plan', $command);
    }

    public function testBuildCommandWithAllowedTools()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', ['allowed_tools' => ['Bash', 'Read']]);

        $this->assertSame(2, \count(array_keys($command, '--allowedTools', true)));
        $this->assertContains('Bash', $command);
        $this->assertContains('Read', $command);
    }

    public function testBuildCommandWithMcpConfig()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', ['mcp_config' => '/path/to/config.json']);

        $this->assertContains('--mcp-config', $command);
        $this->assertContains('/path/to/config.json', $command);
    }

    public function testBuildCommandWithAllOptions()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', [
            'system_prompt' => 'Be helpful',
            'model' => 'opus',
            'max_turns' => 5,
            'permission_mode' => 'plan',
            'allowed_tools' => ['Bash'],
            'mcp_config' => '/path/to/config.json',
        ]);

        $expected = [
            self::$binary,
            '--output-format', 'stream-json', '--verbose', '--include-partial-messages',
            '--system-prompt', 'Be helpful',
            '--model', 'opus',
            '--max-turns', '5',
            '--permission-mode', 'plan',
            '--allowedTools', 'Bash',
            '--mcp-config', '/path/to/config.json',
            '-p', 'Hello',
        ];

        $this->assertSame($expected, $command);
    }

    public function testBuildCommandRestrictsTools()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', ['tools' => ['Bash', 'Read']]);

        $expected = [
            self::$binary,
            '--output-format', 'stream-json', '--verbose', '--include-partial-messages',
            '--tools', 'Bash',
            '--tools', 'Read',
            '-p', 'Hello',
        ];

        $this->assertSame($expected, $command);
    }

    public function testBuildCommandWithEmptyToolsDisablesAllTools()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', ['tools' => []]);

        $expected = [
            self::$binary,
            '--output-format', 'stream-json', '--verbose', '--include-partial-messages',
            '--tools', '',
            '-p', 'Hello',
        ];

        $this->assertSame($expected, $command);
    }

    public function testBuildCommandKeepsToolsAndAllowedToolsSeparate()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', ['tools' => ['Bash', 'Read'], 'allowed_tools' => ['Read']]);

        $expected = [
            self::$binary,
            '--output-format', 'stream-json', '--verbose', '--include-partial-messages',
            '--tools', 'Bash',
            '--tools', 'Read',
            '--allowedTools', 'Read',
            '-p', 'Hello',
        ];

        $this->assertSame($expected, $command);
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

        $command = $client->buildCommand('Hello', ['no_cache' => true]);

        $this->assertContains('--no-cache', $command);
    }

    public function testBuildCommandSkipsBooleanFalse()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('Hello', ['no_cache' => false]);

        $this->assertNotContains('--no-cache', $command);
    }

    public function testRequestReturnsRawProcessResult()
    {
        $client = new ModelClient(self::$binary);
        $model = new ClaudeCode('sonnet');

        $result = $client->request($model, 'Hello');

        $this->assertInstanceOf(RawProcessResult::class, $result);
    }

    public function testRequestPassesModelNameToCommand()
    {
        $client = new ModelClient(self::$binary);
        $model = new ClaudeCode('opus');

        $result = $client->request($model, 'Hello');
        $commandLine = $result->getObject()->getCommandLine();

        $this->assertStringContainsString('--model', $commandLine);
        $this->assertStringContainsString('opus', $commandLine);
    }

    public function testRequestUsesPromptFromNormalizedPayload()
    {
        $client = new ModelClient(self::$binary);
        $model = new ClaudeCode('sonnet');

        $payload = ['prompt' => 'What is PHP?', 'system_prompt' => 'You are helpful.'];

        $result = $client->request($model, $payload);
        $commandLine = $result->getObject()->getCommandLine();

        $this->assertStringContainsString('What is PHP?', $commandLine);
        $this->assertStringContainsString('--system-prompt', $commandLine);
        $this->assertStringContainsString('You are helpful.', $commandLine);
    }

    public function testRequestUsesStringPayloadDirectly()
    {
        $client = new ModelClient(self::$binary);
        $model = new ClaudeCode('sonnet');

        $result = $client->request($model, 'Hello, World!');
        $commandLine = $result->getObject()->getCommandLine();

        $this->assertStringContainsString('Hello, World!', $commandLine);
    }

    public function testRequestWithToolDefinitionsThrowsException()
    {
        $client = new ModelClient(self::$binary);
        $model = new ClaudeCode('sonnet');

        $this->expectException(MissingModelSupportException::class);
        $this->expectExceptionMessage('Model "sonnet" (Symfony\AI\Platform\Bridge\ClaudeCode\ClaudeCode) does not support "tool calling".');

        $client->request($model, 'Hello', ['tools' => self::toolDefinitions($model)]);
    }

    public function testRequestWithToolNamesAndDefinitionsThrowsException()
    {
        $client = new ModelClient(self::$binary);
        $model = new ClaudeCode('sonnet');

        $this->expectException(MissingModelSupportException::class);

        $client->request($model, 'Hello', ['tools' => ['Read', ...self::toolDefinitions($model)]]);
    }

    /**
     * @param list<string> $tools
     */
    #[TestWith([['Read'], "'--tools' 'Read'"])]
    #[TestWith([[], "'--tools' \"\""])]
    public function testRequestPassesBuiltInToolNames(array $tools, string $expectedFlag)
    {
        $client = new ModelClient(self::$binary);

        $result = $client->request(new ClaudeCode('sonnet'), 'Hello', ['tools' => $tools]);

        $this->assertStringContainsString($expectedFlag, $result->getObject()->getCommandLine());
    }

    public function testRequestDoesNotPassHttpOptionsAsFlags()
    {
        $client = new ModelClient(self::$binary);
        $model = new ClaudeCode('sonnet');

        $result = $client->request($model, 'Hello', ['http_options' => ['max_duration' => 30]]);
        $commandLine = $result->getObject()->getCommandLine();

        $this->assertStringNotContainsString('--http-options', $commandLine);
    }

    public function testBuildCommandOmitsPromptArgumentForStreamJsonInput()
    {
        $client = new ModelClient(self::$binary);

        $command = $client->buildCommand('ignored', ['input_format' => 'stream-json']);

        $this->assertSame([
            self::$binary,
            '--output-format', 'stream-json', '--verbose', '--include-partial-messages',
            '--input-format', 'stream-json',
            '-p',
        ], $command);
    }

    public function testRequestSendsImagesAndPdfsAsStreamJsonOnStdin()
    {
        $script = tempnam(sys_get_temp_dir(), 'symfony_ai_claude_test_');
        $this->assertIsString($script);

        $php = \PHP_BINARY;
        file_put_contents($script, <<<PHP
            #!{$php}
            <?php
            \$stdin = stream_get_contents(\STDIN);
            echo json_encode([
                'type' => 'result',
                'result' => json_encode(['argv' => array_slice(\$argv, 1), 'stdin' => \$stdin]),
            ]).\PHP_EOL;
            PHP);
        chmod($script, 0755);

        try {
            $model = new ClaudeCode('sonnet');
            $payload = ClaudeCodeContract::create()->createRequestPayload($model, new MessageBag(
                Message::forSystem('Be brief.'),
                Message::ofUser(
                    new Document('pdf-bytes', 'application/pdf'),
                    'Compare this document with the image.',
                    new Image('png-bytes', 'image/png'),
                ),
            ));

            $client = new ModelClient($script);
            $data = $client->request($model, $payload)->getData();
            $captured = json_decode($data['result'], true, 512, \JSON_THROW_ON_ERROR);

            $this->assertContains('--input-format', $captured['argv']);
            $this->assertContains('stream-json', $captured['argv']);
            $this->assertContains('--system-prompt', $captured['argv']);
            $this->assertContains('Be brief.', $captured['argv']);
            $this->assertSame('-p', $captured['argv'][\count($captured['argv']) - 1]);
            $this->assertNotContains('--content', $captured['argv']);

            $stdinPayload = json_decode(trim($captured['stdin']), true, 512, \JSON_THROW_ON_ERROR);
            $this->assertSame([
                'type' => 'user',
                'message' => [
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'document',
                            'source' => [
                                'type' => 'base64',
                                'media_type' => 'application/pdf',
                                'data' => base64_encode('pdf-bytes'),
                            ],
                        ],
                        ['type' => 'text', 'text' => 'Compare this document with the image.'],
                        [
                            'type' => 'image',
                            'source' => [
                                'type' => 'base64',
                                'media_type' => 'image/png',
                                'data' => base64_encode('png-bytes'),
                            ],
                        ],
                    ],
                ],
            ], $stdinPayload);
        } finally {
            unlink($script);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function toolDefinitions(ClaudeCode $model): array
    {
        return ClaudeCodeContract::create()->createToolOption([
            new Tool(new ExecutionReference(self::class), 'clock', 'Provides the current date and time.'),
        ], $model);
    }
}
