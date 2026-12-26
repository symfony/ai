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
use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Agent\Execution\ToolCallRunner;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\UpdateInterface;
use Symfony\AI\Agent\Toolbox\SequentialToolExecutor;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\ToolCall;

final class ToolCallRunnerTest extends TestCase
{
    public function testRequestedAndApprovedToolCallsAreExecutedAndAnsweredInOrder()
    {
        $requested = new ToolCall('id1', 'tool1');
        $approved = (new ToolCall('id2', 'tool2', ['path' => 'notes.txt']))->suspend()->approve(['path' => 'archive/notes.txt']);
        $executed = [];

        [$messages, , $toolResults] = $this->runRound($this->round($executed), [$requested, $approved]);

        $this->assertSame([[], ['path' => 'archive/notes.txt']], $executed);
        $this->assertCount(2, $toolResults);
        $this->assertSame(['id1' => 'tool1 done', 'id2' => 'tool2 done'], $this->answers($messages));
    }

    public function testToolCallsWithoutIdAreAnsweredWithTheirOwnResults()
    {
        $executed = [];

        [$messages] = $this->runRound($this->round($executed), [new ToolCall('', 'tool1'), new ToolCall('', 'tool2')]);

        $this->assertSame(['tool1 done', 'tool2 done'], array_map(static fn (MessageInterface $message): ?string => $message instanceof ToolCallMessage ? $message->asText() : null, $messages->getMessages()));
    }

    public function testRejectedToolCallIsAnsweredWithItsReasonInsteadOfBeingExecuted()
    {
        $executed = [];

        [$messages, , $toolResults] = $this->runRound($this->round($executed), [
            (new ToolCall('id1', 'tool1'))->reject('Keep it.'),
            (new ToolCall('id2', 'tool2'))->suspend()->reject(),
        ]);

        $this->assertSame([], $executed);
        $this->assertSame([], $toolResults);
        $this->assertSame(['id1' => 'Keep it.', 'id2' => 'The tool call was rejected.'], $this->answers($messages));
    }

    public function testFulfilledToolCallIsAnsweredWithItsContentInsteadOfBeingExecuted()
    {
        [$messages, , $toolResults] = $this->runRound(new ToolCallRunner(null), [
            (new ToolCall('id1', 'tool1'))->suspend()->fulfill('Reserved mooring B4.'),
        ]);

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

        $updates = iterator_to_array($this->round($executed)->run(new MessageBag(), new SourceCollection(), [$requested, $rejected, $fulfilled, $suspended]), false);
        $results = array_values(array_filter($updates, static fn (UpdateInterface $update): bool => $update instanceof Progress && Progress::STAGE_TOOL_RESULT === $update->getStage()));

        $answers = array_map(static function (Progress $update): string {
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

        [$messages] = $this->runRound($this->round($executed), [new ToolCall('id1', 'tool1'), (new ToolCall('id2', 'tool2'))->suspend()]);

        $this->assertSame([[]], $executed);
        $this->assertSame(['id1' => 'tool1 done'], $this->answers($messages));
    }

    public function testSourcesOfTheExecutedToolCallsAreCollected()
    {
        $source = new Source('Wikipedia', 'https://wikipedia.org', 'Content');
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturnCallback(static fn (ToolCall $toolCall): ToolResult => new ToolResult($toolCall, 'Done', new SourceCollection([$source])));

        [, $sources] = $this->runRound(new ToolCallRunner(new SequentialToolExecutor($toolbox)), [new ToolCall('id1', 'tool1')]);

        $this->assertSame([$source], $sources->all());
    }

    public function testExecutingWithoutToolboxIsRejected()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Executing a tool call requires a toolbox.');

        $this->runRound(new ToolCallRunner(null), [(new ToolCall('id1', 'tool1'))->suspend()->approve()]);
    }

    public function testRejectedToolCallIsAnsweredWithoutToolbox()
    {
        [$messages] = $this->runRound(new ToolCallRunner(null), [(new ToolCall('id1', 'tool1'))->reject('Keep it.')]);

        $this->assertSame(['id1' => 'Keep it.'], $this->answers($messages));
    }

    /**
     * @param list<array<string, mixed>> $executed collects the arguments of the executed tool calls
     */
    private function round(array &$executed): ToolCallRunner
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturnCallback(static function (ToolCall $toolCall) use (&$executed): ToolResult {
            $executed[] = $toolCall->getArguments();

            return new ToolResult($toolCall, $toolCall->getName().' done');
        });

        return new ToolCallRunner(new SequentialToolExecutor($toolbox));
    }

    /**
     * @param list<ToolCall> $toolCalls
     *
     * @return array{MessageBag, SourceCollection, list<ToolResult>}
     */
    private function runRound(ToolCallRunner $round, array $toolCalls): array
    {
        $generator = $round->run(new MessageBag(), new SourceCollection(), $toolCalls);
        iterator_to_array($generator, false);

        return $generator->getReturn();
    }

    /**
     * @return array<string, string|null> the answers keyed by tool call id
     */
    private function answers(MessageBag $messages): array
    {
        $answers = [];
        foreach ($messages->getMessages() as $message) {
            $this->assertInstanceOf(ToolCallMessage::class, $message);
            $answers[$message->getToolCall()->getId()] = $message->asText();
        }

        return $answers;
    }
}
