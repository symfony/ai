<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\AiBundle\Tests\Command;

use PHPUnit\Framework\TestCase;
use Symfony\AI\AiBundle\Command\PlatformInvokeCommand;
use Symfony\AI\AiBundle\Exception\InvalidArgumentException;
use Symfony\AI\AiBundle\Exception\RuntimeException;
use Symfony\AI\Platform\PlainConverter;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class PlatformInvokeCommandTest extends TestCase
{
    public function testExecuteSuccessfully()
    {
        $textResult = new TextResult('Hello! How can I assist you?');
        $rawResult = new InMemoryRawResult([]);
        $promise = new DeferredResult(new PlainConverter($textResult), $rawResult);

        $platform = $this->createMock(PlatformInterface::class);
        $platform->method('invoke')
            ->with('gpt-4o-mini', $this->anything())
            ->willReturn($promise);

        $platforms = $this->createMock(ServiceLocator::class);
        $platforms->method('getProvidedServices')->willReturn(['openai' => 'service_class']);
        $platforms->method('has')->with('openai')->willReturn(true);
        $platforms->method('get')->with('openai')->willReturn($platform);

        $command = new PlatformInvokeCommand($platforms);
        $commandTester = new CommandTester($command);

        $exitCode = $commandTester->execute([
            'platform' => 'openai',
            'model' => 'gpt-4o-mini',
            'message' => 'Hello!',
        ]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Response:', $commandTester->getDisplay());
        $this->assertStringContainsString('Hello! How can I assist you?', $commandTester->getDisplay());
    }

    public function testExecutePrintsTheAnswerAsPlainText()
    {
        $commandTester = $this->executeWithAnswer("See the <href=https://example.com/login>refund portal</>\e]52;c;aGVsbG8=\x07\r\x7F\0 \xC2\x9B2J \x9B2J\tend\nC:\\docs\\\nsee \\<b> <info>here</info>\e[2J");

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());

        // without the style of the "Response:" label
        $display = preg_replace('/\e\[[0-9;]*m/', '', $commandTester->getDisplay());

        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]/', $display);
        $this->assertTrue(mb_check_encoding($display, 'UTF-8'));
        $this->assertStringContainsString('Response: See the <href=https://example.com/login>refund portal</>]52;c;aGVsbG8= 2J ', $display);
        $this->assertStringContainsString("2J\tend\nC:\\docs\\\nsee \\<b> <info>here</info>[2J", $display);
    }

    public function testExecutePrintsOnlyTheTextOfAnAnswerWithThinking()
    {
        $commandTester = $this->executeWithAnswer(new MultiPartResult([
            new ThinkingResult('France has one capital.'),
            new TextResult('Paris.'),
        ]));

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringContainsString(' Paris.', $commandTester->getDisplay());
        $this->assertStringNotContainsString('France has one capital.', $commandTester->getDisplay());
    }

    public function testExecuteFailsWhenTheAnswerHasNoText()
    {
        $commandTester = $this->executeWithAnswer(new ThinkingResult('France has one capital.'));

        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
        $this->assertStringContainsString('Unexpected response type', $commandTester->getDisplay());
        $this->assertStringNotContainsString('France has one capital.', $commandTester->getDisplay());
    }

    public function testExecuteSucceedsWhenTheAnswerContainsAnUnknownStyle()
    {
        $commandTester = $this->executeWithAnswer('Shipping <fg=unknown>info</>');

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringContainsString(' Shipping <fg=unknown>info</>', $commandTester->getDisplay());
    }

    public function testExecutePrintsTheErrorAsPlainText()
    {
        $restoreIniSettings = self::showStringArgumentsInTraces();

        try {
            $platform = $this->createStub(PlatformInterface::class);
            $platform->method('invoke')->willThrowException(self::createExceptionWithTags());

            $commandTester = new CommandTester(new PlatformInvokeCommand(new ServiceLocator([
                'openai' => static fn (): PlatformInterface => $platform,
            ])));
            $commandTester->execute([
                'platform' => 'openai',
                'model' => 'gpt-4o-mini',
                'message' => 'Hello!',
            ], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        } finally {
            $restoreIniSettings();
        }

        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());

        $output = $commandTester->getDisplay();

        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]/', $output);
        $this->assertStringContainsString('Error: Quota <fg=unknown>exceeded</>]52;c;aGVsbG8=[2J', $output);
        $this->assertStringContainsString("('<fg=unknown>now...')", $output);
    }

    public function testExecuteWithNonExistentPlatform()
    {
        $platforms = $this->createMock(ServiceLocator::class);
        $platforms->method('getProvidedServices')->willReturn(['openai' => 'service_class']);
        $platforms->method('has')->with('invalid')->willReturn(false);

        $command = new PlatformInvokeCommand($platforms);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Platform "invalid" not found. Available platforms: "openai"');

        $commandTester = new CommandTester($command);
        $commandTester->execute([
            'platform' => 'invalid',
            'model' => 'gpt-4o-mini',
            'message' => 'Test message',
        ]);
    }

    public function testExecuteInteractivelyPromptsForMissingArguments()
    {
        $textResult = new TextResult('Hello! How can I assist you?');
        $rawResult = new InMemoryRawResult([]);
        $promise = new DeferredResult(new PlainConverter($textResult), $rawResult);

        $platform = $this->createMock(PlatformInterface::class);
        $platform->method('invoke')
            ->with('gpt-4o-mini', $this->anything())
            ->willReturn($promise);

        $platforms = $this->createMock(ServiceLocator::class);
        $platforms->method('getProvidedServices')->willReturn(['openai' => 'service_class', 'anthropic' => 'service_class']);
        $platforms->method('has')->with('openai')->willReturn(true);
        $platforms->method('get')->with('openai')->willReturn($platform);

        $command = new PlatformInvokeCommand($platforms);
        $commandTester = new CommandTester($command);

        $commandTester->setInputs(['openai', 'gpt-4o-mini', 'Hello!']);

        $exitCode = $commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $commandTester->getDisplay();
        $this->assertStringContainsString('Select a platform', $display);
        $this->assertStringContainsString('Which model do you want to use?', $display);
        $this->assertStringContainsString('Enter the message to send', $display);
        $this->assertStringContainsString('Hello! How can I assist you?', $display);
    }

    private function executeWithAnswer(string|ResultInterface $answer): CommandTester
    {
        $result = \is_string($answer) ? new TextResult($answer) : $answer;

        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturn(new DeferredResult(new PlainConverter($result), new InMemoryRawResult([])));

        $commandTester = new CommandTester(new PlatformInvokeCommand(new ServiceLocator([
            'openai' => static fn (): PlatformInterface => $platform,
        ])));
        $commandTester->execute([
            'platform' => 'openai',
            'model' => 'gpt-4o-mini',
            'message' => 'Hello!',
        ], ['decorated' => true]);

        return $commandTester;
    }

    private static function createExceptionWithTags(): RuntimeException
    {
        // the argument shows up in the trace
        return (static fn (string $answer): RuntimeException => new RuntimeException("Quota <fg=unknown>exceeded</>\e]52;c;aGVsbG8=\x07\e[2J"))('<fg=unknown>now</>');
    }

    /**
     * Like the development php.ini.
     *
     * @return \Closure(): void the function that restores the previous settings
     */
    private static function showStringArgumentsInTraces(): \Closure
    {
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        $stringParamMaxLength = ini_set('zend.exception_string_param_max_len', '15');

        return static function () use ($ignoreArgs, $stringParamMaxLength): void {
            ini_set('zend.exception_ignore_args', $ignoreArgs);
            ini_set('zend.exception_string_param_max_len', $stringParamMaxLength);
        };
    }
}
