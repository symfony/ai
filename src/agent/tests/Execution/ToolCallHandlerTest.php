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

use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Execution\ToolCallHandler;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\UpdateInterface;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\Exception\ToolErrorException;
use Symfony\AI\Agent\Toolbox\FaultTolerantToolbox;
use Symfony\AI\Agent\Toolbox\SequentialToolExecutor;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class ToolCallHandlerTest extends TestCase
{
    public function testFaultTolerantFailureStatusReachesTheAnswer()
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willThrowException(new ToolErrorException('Unavailable'));
        $handler = new ToolCallHandler(new FaultTolerantToolbox($toolbox));

        [$messages, , $results] = $this->runRound($handler, [new ToolCall('id1', 'tool1')]);

        $this->assertTrue($results[0]->isError());
        $answer = $messages->getMessages()[1];
        $this->assertInstanceOf(ToolCallMessage::class, $answer);
        $this->assertTrue($answer->isError());
        $this->assertSame('Unavailable', $answer->asText());
    }

    public function testRequestedAndApprovedToolCallsAreExecutedAndAnsweredInOrder()
    {
        $requested = new ToolCall('id1', 'tool1');
        $approved = (new ToolCall('id2', 'tool2', ['path' => 'notes.txt']))->suspend()->approve(['path' => 'archive/notes.txt']);
        $executed = [];

        [$messages, , $toolResults] = $this->runRound($this->handler($executed), [$requested, $approved]);

        $this->assertSame([[], ['path' => 'archive/notes.txt']], $executed);
        $this->assertCount(2, $toolResults);
        $this->assertSame(['id1' => 'tool1 done', 'id2' => 'tool2 done'], $this->answers($messages));
    }

    public function testToolCallsWithoutIdAreAnsweredWithTheirOwnResults()
    {
        $executed = [];

        [$messages] = $this->runRound($this->handler($executed), [new ToolCall('', 'tool1'), new ToolCall('', 'tool2')]);

        $this->assertSame(['tool1 done', 'tool2 done'], \array_map(static fn (MessageInterface $message): ?string => $message instanceof ToolCallMessage ? $message->asText() : null, \array_slice($messages->getMessages(), 1)));
    }

    public function testRejectedToolCallIsAnsweredWithItsReasonInsteadOfBeingExecuted()
    {
        $executed = [];

        [$messages, , $toolResults] = $this->runRound($this->handler($executed), [
            (new ToolCall('id1', 'tool1'))->reject('Keep it.'),
            (new ToolCall('id2', 'tool2'))->suspend()->reject(),
        ]);

        $this->assertSame([], $executed);
        $this->assertSame([], $toolResults);
        $this->assertSame(['id1' => 'Keep it.', 'id2' => 'The tool call was rejected.'], $this->answers($messages));
    }

    public function testFulfilledToolCallIsAnsweredWithItsContentInsteadOfBeingExecuted()
    {
        $executed = [];

        [$messages, , $toolResults] = $this->runRound($this->handler($executed), [
            (new ToolCall('id1', 'tool1'))->suspend()->fulfill('Reserved mooring B4.'),
        ]);

        $this->assertSame([], $executed);
        $this->assertSame([], $toolResults);
        $this->assertSame(['id1' => 'Reserved mooring B4.'], $this->answers($messages));
    }

    public function testEveryAnsweredToolCallIsReportedWithTheMessageTheModelReads()
    {
        $executed = [];
        $requested = new ToolCall('id1', 'tool1');
        $rejected = (new ToolCall('id2', 'tool2'))->suspend()->reject('Keep it.');
        $fulfilled = (new ToolCall('id3', 'tool3'))->suspend()->fulfill('Reserved mooring B4.');
        $suspended = (new ToolCall('id4', 'tool4'))->suspend();

        $updates = iterator_to_array($this->handler($executed)->handle(new MessageBag(new AssistantMessage($requested, $rejected, $fulfilled, $suspended)), new SourceCollection(), [$requested, $rejected, $fulfilled, $suspended]), false);
        $results = array_values(array_filter($updates, static fn (UpdateInterface $update): bool => $update instanceof Progress && Progress::STAGE_TOOL_RESULT === $update->getStage()));

        $answers = \array_map(static function (Progress $update): string {
            $answer = $update->getPayload();
            \assert($answer instanceof ToolCallMessage);

            return $answer->getToolCall()->getId().': '.$answer->asText();
        }, $results);

        $this->assertSame(['id1: tool1 done', 'id2: Keep it.', 'id3: Reserved mooring B4.'], $answers);
        $this->assertSame('Answered the rejected tool call "tool2".', $results[1]->getMessage());
    }

    public function testSuspendedToolCallIsLeftUnanswered()
    {
        $executed = [];

        [$messages] = $this->runRound($this->handler($executed), [new ToolCall('id1', 'tool1'), (new ToolCall('id2', 'tool2'))->suspend()]);

        $this->assertSame([[]], $executed);
        $this->assertSame(['id1' => 'tool1 done'], $this->answers($messages));
    }

    public function testSourcesOfTheExecutedToolCallsAreCollected()
    {
        $source = new Source('Wikipedia', 'https://wikipedia.org', 'Content');
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturnCallback(static fn (ToolCall $toolCall): ToolResult => new ToolResult($toolCall, 'Done', new SourceCollection([$source])));

        [, $sources] = $this->runRound(new ToolCallHandler($toolbox), [new ToolCall('id1', 'tool1')]);

        $this->assertSame([$source], $sources->all());
    }

    public function testListenersDecideOnToolCallsOneByOneInTheOrderOfTheModel()
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([$tool = new Tool(new ExecutionReference('Tool1'), 'tool1', 'A tool')]);
        $states = $definitions = [];
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(ToolCallRequested::class, static function (ToolCallRequested $event) use (&$states, &$definitions): void {
            $states[] = \array_map(static fn (ToolCall $toolCall): ToolCallState => $toolCall->getState(), $event->getRound()->getAssistantMessage()->getToolCalls());
            $definitions[] = $event->getDefinition();
            $event->suspend();
        });
        $handler = new ToolCallHandler($toolbox, new SequentialToolExecutor(), new ToolResultConverter(), false, $eventDispatcher);

        $message = $handler->decide(new AssistantMessage(new ToolCall('id1', 'tool1'), new ToolCall('id2', 'tool2')), new MessageBag());

        $this->assertSame([[ToolCallState::Requested, ToolCallState::Requested], [ToolCallState::Suspended, ToolCallState::Requested]], $states);
        $this->assertSame([$tool, null], $definitions);
        $this->assertSame([ToolCallState::Suspended, ToolCallState::Suspended], \array_map(static fn (ToolCall $toolCall): ToolCallState => $toolCall->getState(), $message->getToolCalls()));
    }

    /**
     * @param list<array<string, mixed>> $executed collects the arguments of the executed tool calls
     */
    private function handler(array &$executed): ToolCallHandler
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturnCallback(static function (ToolCall $toolCall) use (&$executed): ToolResult {
            $executed[] = $toolCall->getArguments();

            return new ToolResult($toolCall, $toolCall->getName().' done');
        });

        return new ToolCallHandler($toolbox);
    }

    /**
     * @param list<ToolCall> $toolCalls
     *
     * @return array{MessageBag, SourceCollection, list<ToolResult>}
     */
    private function runRound(ToolCallHandler $handler, array $toolCalls): array
    {
        $generator = $handler->handle(new MessageBag(new AssistantMessage(...$toolCalls)), new SourceCollection(), $toolCalls);
        iterator_to_array($generator, false);

        return $generator->getReturn();
    }

    /**
     * @return array<string, string|null> the answers keyed by tool call id
     */
    private function answers(MessageBag $messages): array
    {
        $answers = [];
        foreach (\array_slice($messages->getMessages(), 1) as $message) {
            $this->assertInstanceOf(ToolCallMessage::class, $message);
            $answers[$message->getToolCall()->getId()] = $message->asText();
        }

        return $answers;
    }
}
