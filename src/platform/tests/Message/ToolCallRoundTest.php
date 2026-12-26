<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Message;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\ToolCallRound;
use Symfony\AI\Platform\Message\ToolCallStatus;
use Symfony\AI\Platform\Result\ToolCall;

final class ToolCallRoundTest extends TestCase
{
    /**
     * @return iterable<string, array{ToolCall, ToolCallStatus}>
     */
    public static function provideToolCalls(): iterable
    {
        $toolCall = new ToolCall('id1', 'tool1');

        yield 'requested' => [$toolCall, ToolCallStatus::Open];
        yield 'suspended' => [$toolCall->suspend(), ToolCallStatus::AwaitingDecision];
        yield 'approved' => [$toolCall->suspend()->approve(), ToolCallStatus::Ready];
        yield 'rejected' => [$toolCall->reject('Not allowed.'), ToolCallStatus::Ready];
        yield 'fulfilled' => [$toolCall->suspend()->fulfill('Done.'), ToolCallStatus::Ready];
        yield 'started' => [$toolCall->suspend()->approve()->start(), ToolCallStatus::Unfinished];
    }

    #[DataProvider('provideToolCalls')]
    public function testStatusOfAnUnansweredToolCallFollowsItsState(ToolCall $toolCall, ToolCallStatus $status)
    {
        $this->assertSame($status, (new ToolCallRound(new AssistantMessage($toolCall)))->getStatus(0));
    }

    public function testAnsweredToolCallIsAnsweredWhateverItsState()
    {
        foreach (self::provideToolCalls() as [$toolCall]) {
            $round = new ToolCallRound(new AssistantMessage($toolCall), Message::ofToolCall($toolCall, 'Done.'));

            $this->assertSame(ToolCallStatus::Answered, $round->getStatus(0));
        }
    }

    public function testToolCallsAreFilteredByStatusInTheOrderOfTheMessage()
    {
        $started = (new ToolCall('id1', 'tool1'))->suspend()->approve()->start();
        $suspended = (new ToolCall('id2', 'tool2'))->suspend();
        $approved = (new ToolCall('id3', 'tool3'))->suspend()->approve();
        $interrupted = (new ToolCall('id4', 'tool4'))->suspend()->approve()->start();

        $round = new ToolCallRound($message = new AssistantMessage($started, $suspended, $approved, $interrupted), Message::ofToolCall($started, 'Done.'));

        $this->assertSame($message, $round->getAssistantMessage());
        $this->assertSame([$started, $suspended, $approved, $interrupted], $round->getToolCalls());
        $this->assertSame([$suspended, $interrupted], $round->getToolCalls(ToolCallStatus::AwaitingDecision, ToolCallStatus::Unfinished));
        $this->assertSame([$approved], $round->getToolCalls(ToolCallStatus::Ready));
        $this->assertSame([], $round->getToolCalls(ToolCallStatus::Open));
    }

    public function testReusedIdAnswersOneToolCallAtATime()
    {
        $clock = new ToolCall('', 'clock');
        $delete = (new ToolCall('', 'delete'))->reject('Not allowed.');

        $round = new ToolCallRound(new AssistantMessage($clock, $delete), Message::ofToolCall($clock, '12:00'));

        $this->assertSame(ToolCallStatus::Answered, $round->getStatus(0));
        $this->assertSame(ToolCallStatus::Ready, $round->getStatus(1));
    }

    public function testAnswerWithPositionAnswersTheToolCallAtThatPosition()
    {
        $delete = (new ToolCall('x', 'delete'))->suspend()->approve();
        $clock = new ToolCall('x', 'clock');

        $round = new ToolCallRound(new AssistantMessage($delete, $clock), Message::ofToolCall($clock, '12:00')->withPosition(1));

        $this->assertSame(ToolCallStatus::Ready, $round->getStatus(0));
        $this->assertSame(ToolCallStatus::Answered, $round->getStatus(1));
    }

    public function testAnswerWithPositionOfAnotherIdIsPairedByItsId()
    {
        $weather = new ToolCall('id1', 'weather');
        $clock = new ToolCall('id2', 'clock');

        $round = new ToolCallRound(new AssistantMessage($weather, $clock), Message::ofToolCall($clock, '12:00')->withPosition(0));

        $this->assertSame(ToolCallStatus::Open, $round->getStatus(0));
        $this->assertSame(ToolCallStatus::Answered, $round->getStatus(1));
    }

    public function testAnswerWithUnknownPositionIsPairedByItsId()
    {
        $clock = new ToolCall('id1', 'clock');

        $round = new ToolCallRound(new AssistantMessage($clock), Message::ofToolCall($clock, '12:00')->withPosition(3));

        $this->assertSame(ToolCallStatus::Answered, $round->getStatus(0));
    }

    public function testAnswerOfAnotherToolCallIsIgnored()
    {
        $round = new ToolCallRound(new AssistantMessage(new ToolCall('id1', 'tool1')), Message::ofToolCall(new ToolCall('id2', 'tool2'), 'Done.'));

        $this->assertSame(ToolCallStatus::Open, $round->getStatus(0));
    }

    public function testUnknownPositionIsRejected()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The message has no tool call at position 1.');

        (new ToolCallRound(new AssistantMessage(new ToolCall('id1', 'tool1'))))->getStatus(1);
    }
}
