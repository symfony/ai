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

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\ToolCallRound;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;

final class ToolCallRoundTest extends TestCase
{
    public function testAnsweredToolCallIsAnsweredWhateverItsState()
    {
        $toolCall = new ToolCall('id1', 'tool1');
        $toolCalls = [$toolCall, $toolCall->suspend(), $toolCall->suspend()->approve(), $toolCall->suspend()->approve()->start(), $toolCall->reject(), $toolCall->suspend()->fulfill('Done.')];

        foreach ($toolCalls as $toolCall) {
            $message = new AssistantMessage($toolCall);
            $unanswered = new ToolCallRound($message);
            $answered = new ToolCallRound($message, Message::ofToolCall($toolCall, 'Done.'));

            $this->assertFalse($unanswered->isAnswered(0));
            $this->assertSame([$toolCall], $unanswered->getOpenToolCalls($toolCall->getState()));
            $this->assertTrue($answered->isAnswered(0));
            $this->assertSame([], $answered->getOpenToolCalls());
        }
    }

    public function testOpenToolCallsAreFilteredByStateInTheOrderOfTheMessage()
    {
        $started = (new ToolCall('id1', 'tool1'))->suspend()->approve()->start();
        $suspended = (new ToolCall('id2', 'tool2'))->suspend();
        $approved = (new ToolCall('id3', 'tool3'))->suspend()->approve();
        $interrupted = (new ToolCall('id4', 'tool4'))->suspend()->approve()->start();

        $round = new ToolCallRound($message = new AssistantMessage($started, $suspended, $approved, $interrupted), Message::ofToolCall($started, 'Done.'));

        $this->assertSame($message, $round->getAssistantMessage());
        $this->assertSame([$started, $suspended, $approved, $interrupted], $round->getToolCalls());
        $this->assertSame([$suspended, $approved, $interrupted], $round->getOpenToolCalls());
        $this->assertSame([$suspended, $interrupted], $round->getOpenToolCalls(ToolCallState::Started, ToolCallState::Suspended));
        $this->assertSame([$approved], $round->getOpenToolCalls(ToolCallState::Approved));
        $this->assertSame([], $round->getOpenToolCalls(ToolCallState::Requested));
    }

    public function testReusedIdAnswersOneToolCallAtATime()
    {
        $clock = new ToolCall('', 'clock');
        $delete = (new ToolCall('', 'delete'))->reject('Not allowed.');

        $round = new ToolCallRound(new AssistantMessage($clock, $delete), Message::ofToolCall($clock, '12:00'));

        $this->assertTrue($round->isAnswered(0));
        $this->assertFalse($round->isAnswered(1));
    }

    public function testAnswerOfAnotherToolCallIsIgnored()
    {
        $round = new ToolCallRound(new AssistantMessage(new ToolCall('id1', 'tool1')), Message::ofToolCall(new ToolCall('id2', 'tool2'), 'Done.'));

        $this->assertFalse($round->isAnswered(0));
    }

    public function testUnknownPositionIsRejected()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The message has no tool call at position 1.');

        (new ToolCallRound(new AssistantMessage(new ToolCall('id1', 'tool1'))))->isAnswered(1);
    }
}
