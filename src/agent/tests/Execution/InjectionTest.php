<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\Execution;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\CancellationInterface;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Execution\PendingInjections;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Agent\MockAgent;
use Symfony\AI\Agent\MultiAgent\Handoff;
use Symfony\AI\Agent\MultiAgent\Handoff\Decision;
use Symfony\AI\Agent\MultiAgent\MultiAgent;
use Symfony\AI\Agent\Speech\SpeechConfiguration;
use Symfony\AI\Agent\SpeechAgent;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRoundExecuted;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\Agent\TraceableAgent;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Stopwatch\Stopwatch;

final class InjectionTest extends TestCase
{
    private ?ExecutionInterface $running = null;

    public function testMessagesStayPendingUntilTheirConversationIsConfirmed()
    {
        $message = Message::ofUser('use the staging database');
        $injections = new PendingInjections();
        $injections->add($message);
        $injections->add($message);
        $this->assertSame([$message], $injections->getMissingIn(new MessageBag()));

        $conversation = new MessageBag($message);
        $this->assertSame([], $injections->getMissingIn($conversation));
        $this->assertSame([$message], $injections->getPending());

        $injections->confirm($conversation);
        $this->assertSame([], $injections->getPending());

        $injections->add($message);
        $this->assertSame([], $injections->getPending());
    }

    public function testMessageInjectedDuringToolCallsReachesTheNextModelRequest()
    {
        $requests = [];
        $platform = MockPlatformFactory::createPlatform(static function ($model, $input) use (&$requests) {
            $requests[] = $input;

            return 1 === \count($requests)
                ? new ToolCallResult([new ToolCall('call_1', 'lookup')])
                : new TextResult('done');
        });

        $toolbox = $this->toolbox(function (): void {
            // the user types while the tool runs
            self::assertTrue($this->running?->inject('use the staging database'));
        });

        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', $toolbox);
        $execution = $this->running = $agent->call(new MessageBag(Message::ofUser('check the users')));
        $this->assertInstanceOf(Execution::class, $execution);

        $stages = [];
        foreach ($execution as $update) {
            if ($update instanceof Progress) {
                $stages[] = $update->getStage();
            }
        }

        $this->assertSame('done', $execution->getResult()->getContent());
        $this->assertSame([Progress::STAGE_MODEL_REQUEST, Progress::STAGE_TOOL_CALL, Progress::STAGE_TOOL_RESULT, Progress::STAGE_INJECTION, Progress::STAGE_MODEL_REQUEST], $stages);
        $this->assertCount(2, $requests);
        $this->assertSame(['user', 'assistant', 'tool', 'user'], self::roles($requests[1]));
        $this->assertSame(['user', 'assistant', 'tool', 'user', 'assistant'], self::roles($execution->getMessages()));
        $this->assertSame([], $execution->getPendingMessages());
    }

    public function testMessageInjectedDuringTheAnswerGetsAnotherRound()
    {
        $requests = [];
        $platform = MockPlatformFactory::createPlatform(function ($model, $input) use (&$requests) {
            $requests[] = $input;
            if (1 === \count($requests)) {
                // the user types while the model answers
                self::assertTrue($this->running?->inject('make it shorter'));

                return new TextResult('a long answer');
            }

            return new TextResult('short');
        });

        $agent = new Agent($platform, 'gpt-4');
        $execution = $this->running = $agent->call('explain fibers');

        $this->assertSame('short', $execution->getResult()->getContent());
        $this->assertCount(2, $requests);
        $this->assertSame(['user', 'assistant', 'user'], self::roles($requests[1]));
        $this->assertSame(['user', 'assistant', 'user', 'assistant'], self::roles($execution->getMessages()));
    }

    public function testMessageInjectedWhileToolCallsGetSuspendedStaysPending()
    {
        $platform = MockPlatformFactory::createPlatform(static fn () => new ToolCallResult([new ToolCall('call_1', 'lookup')]));
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(ToolCallRequested::class, function (ToolCallRequested $event): void {
            self::assertTrue($this->running?->inject('wait, not that one'));
            $event->suspend();
        });

        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', $this->toolbox(static function (): void {}), null, 50, false, $eventDispatcher);
        $execution = $this->running = $agent->call('check the users');
        $execution->getResult();

        $this->assertTrue($execution->isSuspended());
        $this->assertSame(['user', 'assistant'], self::roles($execution->getMessages()));
        $this->assertSame(['wait, not that one'], array_map(self::text(...), $execution->getPendingMessages()));
    }

    public function testMessageInjectedIntoALastRoundStaysPending()
    {
        $platform = MockPlatformFactory::createPlatform(static fn () => new ToolCallResult([new ToolCall('call_1', 'lookup')]));
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(ToolCallRoundExecuted::class, static fn (ToolCallRoundExecuted $event) => $event->setResult(new TextResult('done')));

        $toolbox = $this->toolbox(function (): void {
            $this->running?->inject('one more thing');
        });
        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', $toolbox, null, 50, false, $eventDispatcher);
        $execution = $this->running = $agent->call('check the users');

        $this->assertSame('done', $execution->getContent());
        $this->assertSame(['one more thing'], array_map(self::text(...), $execution->getPendingMessages()));
    }

    public function testMessageInjectedWhileResumedToolCallsRunReachesTheNextModelRequest()
    {
        $requests = [];
        $platform = MockPlatformFactory::createPlatform(static function ($model, $input) use (&$requests) {
            $requests[] = $input;

            return new TextResult('done');
        });
        $toolbox = $this->toolbox(function (): void {
            $this->running?->inject('use the staging database');
        });

        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', $toolbox);
        $execution = $this->running = $agent->call(new MessageBag(
            Message::ofUser('check the users'),
            new AssistantMessage((new ToolCall('call_1', 'lookup'))->suspend()->approve()),
        ));
        $execution->getResult();

        $this->assertCount(1, $requests);
        $this->assertSame(['user', 'assistant', 'tool', 'user'], self::roles($requests[0]));
    }

    public function testMessageInjectedBeforeTheFirstModelRequestIsPartOfIt()
    {
        $requests = [];
        $platform = MockPlatformFactory::createPlatform(static function ($model, $input) use (&$requests) {
            $requests[] = $input;

            return new TextResult('done');
        });

        $execution = (new Agent($platform, 'gpt-4'))->call('check the users');
        $this->assertTrue($execution->inject('use the staging database'));
        $execution->getResult();

        $this->assertCount(1, $requests);
        $this->assertSame(['user', 'user'], self::roles($requests[0]));
    }

    public function testInjectedMessageIsStoredBeforeTheNextModelRequest()
    {
        $store = new InMemoryMessageStore();
        $messages = new MessageBag(Message::ofUser('check the users'));
        $stored = null;
        $calls = 0;
        $platform = MockPlatformFactory::createPlatform(static function () use (&$calls, &$stored, $store, $messages) {
            if (1 === ++$calls) {
                return new ToolCallResult([new ToolCall('call_1', 'lookup')]);
            }

            $stored = $store->load($messages->getId());

            return new TextResult('done');
        });
        $toolbox = $this->toolbox(function (): void {
            $this->running?->inject('use the staging database');
        });

        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', $toolbox, null, 50, false, null, new ToolResultConverter(), $store);
        $execution = $this->running = $agent->call($messages);
        $execution->getResult();

        $this->assertInstanceOf(MessageBag::class, $stored);
        $this->assertSame(['user', 'assistant', 'tool', 'user'], self::roles($stored));
    }

    public function testCancelingWhileToolsRunSendsNoFurtherModelRequest()
    {
        $calls = 0;
        $platform = MockPlatformFactory::createPlatform(static function () use (&$calls) {
            ++$calls;

            return new ToolCallResult([new ToolCall('call_1', 'lookup')]);
        });
        $toolbox = $this->toolbox(function (): void {
            $this->running?->inject('never mind');
            $this->running?->cancel();
        });

        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', $toolbox);
        $execution = $this->running = $agent->call('check the users');
        iterator_to_array($execution, false);

        $this->assertSame(1, $calls);
        $this->assertSame(['never mind'], array_map(self::text(...), $execution->getPendingMessages()));
    }

    /**
     * @param \Closure(AgentInterface): AgentInterface $decorate
     */
    #[DataProvider('provideDecorators')]
    public function testDecoratingAgentsForwardInjectedMessages(\Closure $decorate)
    {
        $requests = [];
        $platform = MockPlatformFactory::createPlatform(function ($model, $input) use (&$requests) {
            $requests[] = $input;
            if (1 === \count($requests)) {
                self::assertTrue($this->running?->inject('make it shorter'));

                return new TextResult('a long answer');
            }

            return new TextResult('short');
        });

        $execution = $this->running = $decorate(new Agent($platform, 'gpt-4', [], [], 'writer'))->call('explain fibers');

        $this->assertSame('short', $execution->getContent());
        $this->assertSame(['user', 'assistant', 'user'], self::roles($requests[1]));
        $this->assertSame([], $execution->getPendingMessages());
    }

    /**
     * @return iterable<string, array{\Closure(AgentInterface): AgentInterface}>
     */
    public static function provideDecorators(): iterable
    {
        yield 'traceable' => [static fn (AgentInterface $agent): AgentInterface => new TraceableAgent($agent, new MonotonicClock(), new Stopwatch())];
        yield 'speech' => [static fn (AgentInterface $agent): AgentInterface => new SpeechAgent($agent, new SpeechConfiguration())];
        yield 'multi agent' => [static fn (AgentInterface $agent): AgentInterface => new MultiAgent(
            new Agent(MockPlatformFactory::createPlatform(static fn () => new ObjectResult(new Decision('writer', 'It writes.'))), 'gpt-4', [], [], 'orchestrator'),
            [new Handoff($agent, ['write'])],
            new MockAgent([], 'fallback'),
        )];
    }

    public function testMessageInjectedWhileTheAnswerStreamsSeparatesTheAnswers()
    {
        $calls = 0;
        $platform = MockPlatformFactory::createPlatform(function () use (&$calls) {
            if (1 === ++$calls) {
                return new StreamResult((function (): \Generator {
                    yield new TextDelta('a long ');
                    // the user types while the answer streams
                    self::assertTrue($this->running?->inject('make it shorter'));
                    yield new TextDelta('answer');
                })());
            }

            return new StreamResult((static function (): \Generator {
                yield new TextDelta('short');
            })());
        });

        $agent = new Agent($platform, 'gpt-4');
        $execution = $this->running = $agent->call('explain fibers', ['stream' => true]);

        $updates = [];
        foreach ($execution as $update) {
            if (!$update instanceof Progress) {
                continue;
            }

            $payload = $update->getPayload();
            $updates[] = match (true) {
                $payload instanceof TextDelta => [$update->getStage(), $payload->getText()],
                $payload instanceof UserMessage => [$update->getStage(), $payload->asText()],
                default => [$update->getStage(), null],
            };
        }

        $this->assertSame([
            [Progress::STAGE_MODEL_REQUEST, null],
            [Progress::STAGE_DELTA, 'a long '],
            [Progress::STAGE_DELTA, 'answer'],
            [Progress::STAGE_INJECTION, 'make it shorter'],
            [Progress::STAGE_MODEL_REQUEST, null],
            [Progress::STAGE_DELTA, 'short'],
        ], $updates);
        $this->assertSame('short', $execution->getResult()->getContent());
        $this->assertSame(
            ['explain fibers', 'a long answer', 'make it shorter', 'short'],
            array_map(static fn (MessageInterface $message): ?string => $message instanceof UserMessage || $message instanceof AssistantMessage ? $message->asText() : null, $execution->getMessages()->getMessages()),
        );
    }

    /**
     * @param \Closure(AgentInterface): AgentInterface $decorate
     */
    #[DataProvider('provideDecorators')]
    public function testMessageStaysPendingWhenCanceledBeforeTheExecutionRuns(\Closure $decorate)
    {
        $execution = $decorate(new Agent(MockPlatformFactory::createPlatform('hello'), 'gpt-4', [], [], 'writer'))->call('hi');
        $this->assertTrue($execution->inject('make it shorter'));
        $execution->cancel();
        iterator_to_array($execution, false);

        $this->assertSame(['make it shorter'], array_map(self::text(...), $execution->getPendingMessages()));
    }

    public function testMessageStaysPendingWhenCanceledWhileItIsHandedOver()
    {
        $calls = 0;
        $platform = MockPlatformFactory::createPlatform(static function () use (&$calls) {
            ++$calls;

            return new TextResult('hello');
        });
        $execution = (new Agent($platform, 'gpt-4'))->call('hi');
        $execution->inject('make it shorter');

        foreach ($execution as $update) {
            if ($update instanceof Progress && Progress::STAGE_INJECTION === $update->getStage()) {
                $execution->cancel();
            }
        }

        $this->assertSame(0, $calls);
        $this->assertSame(['make it shorter'], array_map(self::text(...), $execution->getPendingMessages()));
    }

    public function testMessageOfFailedModelRequestsStaysPendingAndIsNotDuplicatedWhenResent()
    {
        $requests = [];
        $platform = MockPlatformFactory::createPlatform(static function ($model, $input) use (&$requests) {
            static $calls = 0;
            $requests[] = $input;

            return ++$calls < 3 ? throw new RuntimeException('Service unavailable.') : new TextResult('done');
        });
        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', null, null, 50, false, null, new ToolResultConverter(), new InMemoryMessageStore());
        $messages = new MessageBag(Message::ofUser('check the users'));
        $message = Message::ofUser('use the staging database');

        for ($i = 0; $i < 2; ++$i) {
            $execution = $agent->call($messages);
            $execution->inject($message);
            try {
                $execution->getResult();
                $this->fail('The model request should fail.');
            } catch (RuntimeException) {
            }

            $this->assertSame([$message], $execution->getPendingMessages());
        }

        $execution = $agent->call($messages);
        $execution->inject($message);
        $execution->getResult();

        $this->assertSame([['user', 'user'], ['user', 'user'], ['user', 'user']], array_map(self::roles(...), $requests));
        $this->assertSame([], $execution->getPendingMessages());
    }

    public function testPendingMessagesAreAvailableInTheResultCallback()
    {
        $platform = MockPlatformFactory::createPlatform(static fn () => new ToolCallResult([new ToolCall('call_1', 'lookup')]));
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(ToolCallRequested::class, function (ToolCallRequested $event): void {
            $this->running?->inject('wait, not that one');
            $event->suspend();
        });

        $agent = new Agent($platform, 'gpt-4', [], [], 'agent', $this->toolbox(static function (): void {}), null, 50, false, $eventDispatcher);
        $execution = $this->running = $agent->call('check the users');
        $this->assertInstanceOf(Execution::class, $execution);
        $pending = null;
        $execution->onResult(static function () use ($execution, &$pending): void {
            $pending = $execution->getPendingMessages();
        });
        $execution->getResult();

        $this->assertSame(['wait, not that one'], array_map(self::text(...), $pending ?? []));
    }

    public function testDecoratorReturnsTheRefusalOfTheDecoratedAgent()
    {
        $agent = new TraceableAgent(new MockAgent(['hi' => 'hello']), new MonotonicClock(), new Stopwatch());

        $this->assertFalse($agent->call('hi')->inject('make it shorter'));
    }

    public function testInjectingIntoAFinishedExecutionIsRejected()
    {
        $agent = new Agent(MockPlatformFactory::createPlatform('hello'), 'gpt-4');
        $execution = $agent->call('hi');
        $execution->getResult();

        $this->assertFalse($execution->inject('anything else?'));
    }

    public function testInjectingIntoACanceledExecutionIsRejected()
    {
        $agent = new Agent(MockPlatformFactory::createPlatform('hello'), 'gpt-4');
        $execution = $agent->call('hi');
        $execution->cancel();

        $this->assertFalse($execution->inject('anything else?'));
    }

    public function testExecutionWithoutInjectionsRejectsMessages()
    {
        $execution = new Execution(static fn (): \Generator => yield from []);

        $this->assertFalse($execution->inject('ignored'));
    }

    private static function text(UserMessage $message): string
    {
        return $message->asText() ?? '';
    }

    /**
     * @param MessageBag|array<string, mixed>|list<array<string, mixed>> $messages the bag, or the payload the platform received
     *
     * @return list<string>
     */
    private static function roles(MessageBag|array $messages): array
    {
        if ($messages instanceof MessageBag) {
            return array_map(static fn (MessageInterface $message): string => $message->getRole()->value, $messages->getMessages());
        }

        return array_map(static fn (array $message): string => $message['role'], $messages['messages'] ?? $messages);
    }

    private function toolbox(\Closure $onExecute): ToolboxInterface
    {
        return new class($onExecute) implements ToolboxInterface {
            public function __construct(private readonly \Closure $onExecute)
            {
            }

            public function getTools(): array
            {
                return [new Tool(new ExecutionReference(self::class), 'lookup', 'Looks something up')];
            }

            public function execute(ToolCall $toolCall, ?CancellationInterface $cancellation = null): ToolResult
            {
                ($this->onExecute)();

                return new ToolResult($toolCall, 'found it');
            }
        };
    }
}
