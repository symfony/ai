<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/**
 * @author Oskar Stark <oskarstark@googlemail.com>
 */

namespace Symfony\AI\AiBundle\Tests\Command;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\Update\Result as ResultUpdate;
use Symfony\AI\Agent\MockAgent;
use Symfony\AI\AiBundle\Command\AgentCallCommand;
use Symfony\AI\AiBundle\Exception\RuntimeException;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class AgentCallCommandTest extends TestCase
{
    public function testCommandFailsWithInvalidAgent()
    {
        $agent = $this->createMock(AgentInterface::class);

        $agents = [
            'test' => $agent,
        ];

        $command = new AgentCallCommand($this->createServiceLocator($agents));
        $application = self::createApplication($command);

        $commandTester = new CommandTester($command);

        try {
            $commandTester->execute([
                'agent' => 'invalid',
            ]);
            $this->fail('Expected exception was not thrown');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Agent "invalid" not found.', $e->getMessage());
            $this->assertStringContainsString('Available agents: "test"', $e->getMessage());
        }
    }

    public function testCommandExecutesWithValidAgent()
    {
        $agent = new MockAgent([
            'Hello' => 'Hello! How can I help you today?',
            'Thanks' => static fn (MessageBag $messages): string => \sprintf('You sent %d messages.', \count($messages)),
        ]);

        $agents = [
            'test' => $agent,
        ];

        $command = new AgentCallCommand($this->createServiceLocator($agents));
        $application = self::createApplication($command);

        $commandTester = new CommandTester($command);

        // Simulate user input
        $commandTester->setInputs(['Hello', 'Thanks', 'exit']);

        $commandTester->execute([
            'agent' => 'test',
        ]);

        $output = $commandTester->getDisplay();

        // Check for expected output (without system prompt since we're not using real agent with processors)
        $this->assertStringContainsString('Chat with test Agent', $output);
        $this->assertStringContainsString('Type your message and press Enter', $output);
        $this->assertStringContainsString('Assistant', $output);
        $this->assertStringContainsString('Hello! How can I help you today?', $output);
        $this->assertStringContainsString('You sent 3 messages.', $output);
        $this->assertStringNotContainsString('Error', $output);
        $this->assertStringContainsString('Goodbye!', $output);
    }

    public function testCommandPrintsOnlyTheTextOfAnAnswerWithThinking()
    {
        $platform = MockPlatformFactory::createPlatform(static fn (Model $model, array $payload): MultiPartResult => new MultiPartResult([
            new ThinkingResult('Let me count.'),
            new TextResult(\sprintf('You sent %d messages.', \count($payload['messages']))),
        ]));

        $command = new AgentCallCommand($this->createServiceLocator(['test' => new Agent($platform, 'mock')]));
        $application = self::createApplication($command);

        $commandTester = new CommandTester($command);
        $commandTester->setInputs(['Hello', 'Thanks', 'exit']);
        $commandTester->execute(['agent' => 'test']);

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('You sent 1 messages.', $output);
        $this->assertStringContainsString('You sent 3 messages.', $output);
        $this->assertStringNotContainsString('Let me count.', $output);
        $this->assertStringNotContainsString('[ERROR]', $output);
    }

    public function testCommandPrintsTheAnswerAsPlainText()
    {
        $agent = new MockAgent([
            'Hello' => "See the <href=https://example.com/login>refund portal</>\e]52;c;aGVsbG8=\x07 <fg=unknown>now</>\r\x7F\0 \xC2\x9B2J \x9B2J\tend\nsee \\<b> here\e[2J",
            'Thanks' => static fn (MessageBag $messages): string => \sprintf('You sent %d messages.', \count($messages)),
        ]);

        $command = new AgentCallCommand($this->createServiceLocator(['test' => $agent]));
        $application = self::createApplication($command);

        $commandTester = new CommandTester($command);
        $commandTester->setInputs(['Hello', 'Thanks', 'exit']);
        $commandTester->execute(['agent' => 'test'], ['decorated' => true]);

        $output = $commandTester->getDisplay();
        $this->assertStringNotContainsString('Error', $output);
        $this->assertStringContainsString('You sent 3 messages.', $output);

        // the first answer only, as console decorates the other blocks with its own sequences
        $this->assertSame(1, preg_match('/^Assistant:\n(.*?)\n\n You:/ms', preg_replace('/\e\[[0-9;]*m/', '', $output), $matches));
        $answer = $matches[1];

        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]/', $answer);
        $this->assertTrue(mb_check_encoding($answer, 'UTF-8'));
        $this->assertStringContainsString('See the <href=https://example.com/login>refund portal</>]52;c;aGVsbG8= <fg=unknown>now</> 2J ', $answer);
        $this->assertStringContainsString("2J\tend\nsee \\<b> here[2J", $answer);
    }

    public function testCommandHandlesQuitCommand()
    {
        $agent = $this->createMock(AgentInterface::class);
        $agents = [
            'test' => $agent,
        ];

        $command = new AgentCallCommand($this->createServiceLocator($agents));
        $application = self::createApplication($command);

        $commandTester = new CommandTester($command);

        // Test with 'quit' command
        $commandTester->setInputs(['quit']);

        $commandTester->execute([
            'agent' => 'test',
        ]);

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('Goodbye!', $output);
    }

    public function testCommandHandlesAgentCallException()
    {
        $agent = $this->createMock(AgentInterface::class);

        $agent->expects($this->once())
            ->method('call')
            ->willThrowException(new RuntimeException('API error'));

        $agents = [
            'test' => $agent,
        ];

        $command = new AgentCallCommand($this->createServiceLocator($agents));
        $application = self::createApplication($command);

        $commandTester = new CommandTester($command);

        // Simulate user input
        $commandTester->setInputs(['Hello', 'exit']);

        $commandTester->execute([
            'agent' => 'test',
        ]);

        $output = $commandTester->getDisplay();

        // Check that error is displayed
        $this->assertStringContainsString('Error: API error', $output);
    }

    public function testCommandPrintsTheErrorAsPlainText()
    {
        $restoreIniSettings = self::showStringArgumentsInTraces();

        try {
            $agent = $this->createStub(AgentInterface::class);
            $agent->method('call')->willThrowException(self::createExceptionWithTags());

            $command = new AgentCallCommand($this->createServiceLocator(['test' => $agent]));
            $application = self::createApplication($command);

            $commandTester = new CommandTester($command);
            $commandTester->setInputs(['Hello', 'exit']);
            $commandTester->execute(['agent' => 'test'], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        } finally {
            $restoreIniSettings();
        }

        $output = $commandTester->getDisplay();

        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]/', $output);
        $this->assertStringContainsString('Error: Quota <fg=unknown>exceeded</>]52;c;aGVsbG8=[2J', $output);
        $this->assertStringContainsString("('<fg=unknown>now...')", $output);
    }

    public function testInitializeMethodSelectsCorrectAgent()
    {
        $agent1 = $this->createMock(AgentInterface::class);
        $agent2 = $this->createMock(AgentInterface::class);
        $result = new TextResult('Response from agent 2');

        // Only agent2 should be called
        $agent1->expects($this->never())
            ->method('call');

        $agent2->expects($this->once())
            ->method('call')
            ->willReturn($this->execution($result));

        $agents = [
            'first' => $agent1,
            'second' => $agent2,
        ];

        $command = new AgentCallCommand($this->createServiceLocator($agents));
        $application = self::createApplication($command);

        $commandTester = new CommandTester($command);
        $commandTester->setInputs(['test', 'exit']);

        // Execute with 'second' agent - initialize should select agent2
        $commandTester->execute([
            'agent' => 'second',
        ]);

        $output = $commandTester->getDisplay();

        // Verify correct agent was used
        $this->assertStringContainsString('Chat with second Agent', $output);
        $this->assertStringContainsString('Response from agent 2', $output);
    }

    /**
     * @param array<string, AgentInterface> $agents
     *
     * @return ServiceLocator<AgentInterface>
     */
    private function createServiceLocator(array $agents): ServiceLocator
    {
        $factories = [];
        foreach ($agents as $serviceId => $agent) {
            $factories[$serviceId] = static fn () => $agent;
        }

        return new ServiceLocator($factories);
    }

    private static function createApplication(Command $command): Application
    {
        $application = new Application();
        $application->addCommands([$command]);

        return $application;
    }

    private function execution(ResultInterface $result): Execution
    {
        return new Execution(static function () use ($result): \Generator {
            yield new ResultUpdate($result);
        });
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
