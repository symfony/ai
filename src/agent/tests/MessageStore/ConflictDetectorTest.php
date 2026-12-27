<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\MessageStore;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Exception\ConflictException;
use Symfony\AI\Agent\MessageStore\ConflictDetector;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\Component\Uid\Uuid;

final class ConflictDetectorTest extends TestCase
{
    public function testMessagesContinuingTheStoredOnesPass()
    {
        $stored = new MessageBag(Message::ofUser('Hello'));

        ConflictDetector::assertContinues($stored, $stored->with(Message::ofAssistant('Hi')));
        ConflictDetector::assertContinues(new MessageBag(), $stored);

        $this->addToAssertionCount(2);
    }

    public function testMessagesDivergingFromTheStoredOnesConflict()
    {
        $stored = new MessageBag(Message::ofUser('Hello'), Message::ofAssistant('Hi'));

        $this->expectException(ConflictException::class);

        ConflictDetector::assertContinues($stored, new MessageBag(Message::ofUser('Hello')));
    }

    public function testVersionIsTheIdOfTheLastMessage()
    {
        $answer = Message::ofAssistant('Hi');

        $this->assertSame('', ConflictDetector::version(new MessageBag()));
        $this->assertSame($answer->getId()->toRfc4122(), ConflictDetector::version(new MessageBag(Message::ofUser('Hello'), $answer)));
    }

    public function testDecidingASuspendedToolCallContinuesTheStoredMessages()
    {
        $suspended = (new ToolCall('id1', 'tool1'))->suspend();
        $stored = new MessageBag(Message::ofUser('Hello'), new AssistantMessage($suspended));

        ConflictDetector::assertContinues($stored, $stored->withToolCall($suspended->approve()));
        ConflictDetector::assertContinues($stored, $stored->withToolCall($suspended->reject()));
        ConflictDetector::assertContinues($stored, $stored->withToolCall($suspended->fulfill('Reserved mooring B4.')));
        ConflictDetector::assertContinues($stored, $stored);

        $this->addToAssertionCount(4);
    }

    public function testStartingASuspendedToolCallApprovedInTheSameSaveContinuesTheStoredMessages()
    {
        $suspended = (new ToolCall('id1', 'tool1'))->suspend();
        $stored = new MessageBag(Message::ofUser('Hello'), new AssistantMessage($suspended));

        ConflictDetector::assertContinues($stored, $stored->withToolCall($suspended->approve()->start()));

        $this->addToAssertionCount(1);
    }

    public function testStartingAnApprovedToolCallAndAnsweringAStartedOneContinuesTheStoredMessages()
    {
        $approved = (new ToolCall('id1', 'tool1'))->suspend()->approve();
        $started = $approved->start();
        $stored = new MessageBag(Message::ofUser('Hello'), new AssistantMessage($approved));
        $storedStart = $stored->withToolCall($started);

        ConflictDetector::assertContinues($stored, $storedStart);
        ConflictDetector::assertContinues($storedStart, $storedStart->withToolCall($started->reject('It may have run.')));
        ConflictDetector::assertContinues($storedStart, $storedStart->withToolCall($started->fulfill('Refunded.')));

        $this->addToAssertionCount(3);
    }

    /**
     * @return iterable<string, array{ToolCall, ToolCall}>
     */
    public static function provideConflictingStates(): iterable
    {
        $toolCall = new ToolCall('id1', 'tool1');

        yield 'decided in the meantime' => [$toolCall->suspend()->approve(), $toolCall->suspend()->reject()];
        yield 'approval undone' => [$toolCall->suspend()->approve(), $toolCall->suspend()];
        yield 'suspension undone' => [$toolCall->suspend(), $toolCall];
        yield 'rejection undone' => [$toolCall->reject(), $toolCall];
        yield 'requested call approved' => [$toolCall, new ToolCall('id1', 'tool1', [], null, ToolCallState::Approved)];
        yield 'requested call rejected' => [$toolCall, $toolCall->reject()];
        yield 'fulfillment undone' => [$toolCall->suspend()->fulfill('Reserved mooring B4.'), $toolCall->suspend()];
        yield 'started by another agent call' => [$toolCall->suspend()->approve()->start(), $toolCall->suspend()->approve()->start()];
        yield 'start undone' => [$toolCall->suspend()->approve()->start(), $toolCall->suspend()->approve()];
        yield 'approved call answered without start' => [$toolCall->suspend()->approve(), $toolCall->suspend()->reject()];
        yield 'approved with other arguments' => [$toolCall->suspend()->approve(['amount' => 10]), $toolCall->suspend()->approve(['amount' => 9999])];
        yield 'rejected for another reason' => [$toolCall->suspend()->reject('Too expensive.'), $toolCall->suspend()->reject('Wrong order.')];
        yield 'fulfilled with other content' => [$toolCall->suspend()->fulfill('Refunded 10.'), $toolCall->suspend()->fulfill('Refunded 9999.')];
        yield 'arguments changed on start' => [$toolCall->suspend()->approve(['amount' => 10]), (new ToolCall('id1', 'tool1', ['amount' => 9999]))->suspend()->approve()->start()];
    }

    #[DataProvider('provideConflictingStates')]
    public function testChangingTheStateOfAStoredToolCallOtherwiseConflicts(ToolCall $stored, ToolCall $changed)
    {
        $messages = new MessageBag(Message::ofUser('Hello'), new AssistantMessage($stored));

        $this->expectException(ConflictException::class);

        ConflictDetector::assertContinues($messages, $messages->withToolCall($changed));
    }

    public function testDecidingAnAnsweredToolCallConflicts()
    {
        $suspended = (new ToolCall('id1', 'delete'))->suspend();
        $stored = new MessageBag(Message::ofUser('Delete notes.txt'), new AssistantMessage($suspended), Message::ofToolCall($suspended, 'The tool call was suspended and neither approved nor rejected.'));

        $this->expectException(ConflictException::class);

        ConflictDetector::assertContinues($stored, $stored->withToolCall($suspended->approve()));
    }

    public function testDecidingAToolCallOfAnEarlierRoundConflicts()
    {
        $suspended = (new ToolCall('id1', 'delete'))->suspend();
        $stored = new MessageBag(
            Message::ofUser('Delete notes.txt'),
            new AssistantMessage($suspended),
            Message::ofToolCall($suspended, 'The tool call was suspended and neither approved nor rejected.'),
            Message::ofUser('Never mind'),
            Message::ofAssistant('Alright, I keep the file.'),
        );

        $this->expectException(ConflictException::class);

        ConflictDetector::assertContinues($stored, $stored->withToolCall($suspended->approve()));
    }

    public function testStartingAnApprovedToolCallOfAnEarlierRoundConflicts()
    {
        $approved = (new ToolCall('id1', 'delete'))->suspend()->approve();
        $stored = new MessageBag(Message::ofUser('Delete notes.txt'), new AssistantMessage($approved), Message::ofUser('Never mind'), new AssistantMessage(new ToolCall('id2', 'clock')));

        $this->expectException(ConflictException::class);

        ConflictDetector::assertContinues($stored, $stored->withToolCall($approved->start()));
    }

    public function testAnsweringTheStartedToolCallsOfTheLastRoundContinuesTheStoredMessages()
    {
        $started = (new ToolCall('id1', 'delete'))->suspend()->approve()->start();
        $stored = new MessageBag(Message::ofUser('Delete notes.txt'), new AssistantMessage($started));

        ConflictDetector::assertContinues($stored, $stored->with(Message::ofToolCall($started, 'Deleted.')));

        $this->addToAssertionCount(1);
    }

    public function testToolCallIdReusedInALaterRoundContinuesTheStoredMessages()
    {
        $approved = (new ToolCall('0', 'delete'))->suspend()->approve()->start();
        $stored = new MessageBag(Message::ofUser('Hello'), new AssistantMessage($approved), Message::ofToolCall($approved, 'Deleted.'));

        ConflictDetector::assertContinues($stored, $stored->with(new AssistantMessage(new ToolCall('0', 'clock'))));
        $this->assertNotSame(ConflictDetector::version($stored), ConflictDetector::version($stored->with(new AssistantMessage((new ToolCall('0', 'clock'))->suspend()))));
    }

    public function testToolCallWithoutIdInALaterRoundContinuesTheStoredMessages()
    {
        $rejected = (new ToolCall('', 'delete'))->reject();
        $stored = new MessageBag(Message::ofUser('Hello'), new AssistantMessage($rejected), Message::ofToolCall($rejected, 'Rejected.'));

        ConflictDetector::assertContinues($stored, $stored->with(new AssistantMessage(new ToolCall('', 'clock'))));

        $this->addToAssertionCount(1);
    }

    public function testVersionChangesWithTheStateOfTheToolCalls()
    {
        $toolCall = new ToolCall('id1', 'tool1');
        $requested = new MessageBag(Message::ofUser('Hello'), new AssistantMessage($toolCall));
        $suspended = $requested->withToolCall($toolCall->suspend());

        $versions = [
            ConflictDetector::version($requested),
            ConflictDetector::version($suspended),
            ConflictDetector::version($suspended->withToolCall($toolCall->suspend()->approve())),
            ConflictDetector::version($suspended->withToolCall($toolCall->suspend()->reject())),
            ConflictDetector::version($suspended->withToolCall($toolCall->suspend()->fulfill('Reserved mooring B4.'))),
            ConflictDetector::version($suspended->withToolCall($toolCall->suspend()->approve()->start())),
            ConflictDetector::version($suspended->withToolCall($toolCall->suspend()->approve(['amount' => 10]))),
            ConflictDetector::version($suspended->withToolCall($toolCall->suspend()->reject('Too expensive.'))),
        ];

        $this->assertSame($requested->getMessages()[1]->getId()->toRfc4122(), $versions[0]);
        $this->assertCount(8, array_unique($versions));
        foreach ($versions as $version) {
            $this->assertSame(36, \strlen($version));
        }
    }

    public function testVersionChangesWithTheContinuation()
    {
        $messages = new MessageBag(Message::ofUser('First'));

        $version = ConflictDetector::version($messages->withContinuation(Uuid::v7()));

        $this->assertNotSame(ConflictDetector::version($messages), $version);
        $this->assertSame(36, \strlen($version));
    }

    public function testDecisionsWithinTheConversationOfASubagentContinueTheStoredMessages()
    {
        $inner = (new ToolCall('inner', 'delete'))->suspend();
        $delegation = new MessageBag(new AssistantMessage($inner, (new ToolCall('inner2', 'delete'))->suspend()));
        $outer = (new ToolCall('outer', 'janitor'))->delegate($delegation);
        $stored = new MessageBag(Message::ofUser('Clean up'), new AssistantMessage($outer));

        $decided = $stored->withToolCall($outer->withDelegation($delegation->withToolCall($inner->approve())));

        ConflictDetector::assertContinues($stored, $decided);
        $this->assertNotSame(ConflictDetector::version($stored), ConflictDetector::version($decided));

        // another decision on the same call was stored in the meantime
        $this->expectException(ConflictException::class);
        ConflictDetector::assertContinues($decided, $stored->withToolCall($outer->withDelegation($delegation->withToolCall($inner->reject()))));
    }

    public function testStartingAToolCallOfASubagentDecidedInTheSameSaveContinuesTheStoredMessages()
    {
        $inner = (new ToolCall('inner', 'delete'))->suspend();
        $delegation = new MessageBag(new AssistantMessage($inner));
        $outer = (new ToolCall('outer', 'janitor'))->delegate($delegation);
        $stored = new MessageBag(Message::ofUser('Clean up'), new AssistantMessage($outer));

        ConflictDetector::assertContinues($stored, $stored->withToolCall($outer->withDelegation($delegation->withToolCall($inner->approve()))->start()));

        $this->addToAssertionCount(1);
    }

    public function testStartingADelegatedToolCallWithAnotherConversationConflicts()
    {
        $delegation = new MessageBag(Message::ofUser('Delete a.txt'));
        $approved = (new ToolCall('outer', 'janitor'))->delegate($delegation)->withDelegation($delegation);
        $stored = new MessageBag(new AssistantMessage($approved));

        ConflictDetector::assertContinues($stored, $stored->withToolCall($approved->start()));

        $other = (new ToolCall('outer', 'janitor'))->delegate($delegation)->withDelegation(new MessageBag(Message::ofUser('Delete /')));

        $this->expectException(ConflictException::class);
        ConflictDetector::assertContinues($stored, $stored->withToolCall($other->start()));
    }

    public function testApprovedToolCallOfASubagentCanOnlySuspendAgainOnceTheSubagentWasResumed()
    {
        $messages = new MessageBag(Message::ofUser('Delete a.txt'));
        $middle = (new ToolCall('middle', 'janitor'))->suspend()->approve();
        $undecided = (new ToolCall('other', 'delete'))->suspend();
        $suspended = (new ToolCall('middle', 'janitor'))->delegate($messages);

        $approved = new MessageBag(new AssistantMessage($middle));
        $started = (new ToolCall('outer', 'manager'))->delegate($approved)->withDelegation($approved)->start();
        $stored = new MessageBag(new AssistantMessage($started));
        ConflictDetector::assertContinues($stored, $stored->withToolCall($started->delegate($approved->withToolCall($suspended))));

        $partlyDecided = new MessageBag(new AssistantMessage($middle, $undecided));
        $waiting = (new ToolCall('outer', 'manager'))->delegate($partlyDecided);
        $stored = new MessageBag(new AssistantMessage($waiting));

        $this->expectException(ConflictException::class);
        ConflictDetector::assertContinues($stored, $stored->withToolCall($waiting->withDelegation($partlyDecided->withToolCall($suspended))));
    }

    public function testOnlyAResumedSubagentCanContinueInABranch()
    {
        $toolCall = (new ToolCall('inner', 'delete'))->suspend();
        $delegation = new MessageBag($message = new AssistantMessage($toolCall));
        $branch = $delegation->branch($message->getId(), new AssistantMessage($toolCall));
        $waiting = (new ToolCall('outer', 'janitor'))->delegate($delegation);

        $decided = $delegation->withToolCall($toolCall->approve());
        $started = $waiting->withDelegation($decided)->start();
        $stored = new MessageBag(new AssistantMessage($started));
        ConflictDetector::assertContinues($stored, $stored->withToolCall($started->delegate($branch)));

        $stored = new MessageBag(new AssistantMessage($waiting));

        $this->expectException(ConflictException::class);
        ConflictDetector::assertContinues($stored, $stored->withToolCall($waiting->withDelegation($branch)));
    }
}
