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
use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Agent\MessageStore\StoredConversation;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;

final class StoredConversationTest extends TestCase
{
    public function testStoredConversationIsFollowedByTheNewMessages()
    {
        $stored = new MessageBag(Message::ofUser('Hello'), Message::ofAssistant('Hi'));
        $stored->getMetadata()->add('stored', true);
        $input = (new MessageBag(Message::ofUser('How are you?')))->withId($stored->getId());
        $input->getMetadata()->add('input', true);

        $messages = StoredConversation::continue($stored, $input);

        $this->assertTrue($messages->getId()->equals($stored->getId()));
        $texts = [];
        foreach ($messages->getMessages() as $message) {
            $this->assertTrue($message instanceof UserMessage || $message instanceof AssistantMessage);
            $texts[] = $message->asText();
        }
        $this->assertSame(['Hello', 'Hi', 'How are you?'], $texts);
        $this->assertSame(['stored' => true, 'input' => true], $messages->getMetadata()->all());
    }

    public function testStoredMessagesWinOverTheirGivenCopies()
    {
        $stored = new MessageBag(Message::ofUser('Hello'), $suspended = new AssistantMessage((new ToolCall('id1', 'tool1'))->suspend()));

        $messages = StoredConversation::continue($stored, $stored->withToolCall(new ToolCall('id1', 'tool1')));

        $this->assertSame($suspended, $messages->getMessages()[1]);
    }

    public function testApprovalOfASuspendedToolCallIsTakenOver()
    {
        $toolCall = (new ToolCall('id1', 'tool1', ['path' => 'notes.txt']))->suspend();
        $stored = new MessageBag(Message::ofUser('Delete notes.txt'), new AssistantMessage($toolCall));

        $approved = $this->toolCall(StoredConversation::continue($stored, $stored->withToolCall($toolCall->approve(['path' => 'archive/notes.txt']))));

        $this->assertSame(ToolCallState::Approved, $approved->getState());
        $this->assertSame(['path' => 'archive/notes.txt'], $approved->getArguments());
    }

    public function testRejectionOfASuspendedToolCallIsTakenOver()
    {
        $toolCall = (new ToolCall('id1', 'tool1'))->suspend();
        $stored = new MessageBag(Message::ofUser('Delete notes.txt'), new AssistantMessage($toolCall));

        $rejected = $this->toolCall(StoredConversation::continue($stored, $stored->withToolCall($toolCall->reject('Keep it.'))));

        $this->assertSame(ToolCallState::Rejected, $rejected->getState());
        $this->assertSame('Keep it.', $rejected->getReason());
    }

    public function testFulfillmentOfASuspendedToolCallIsTakenOver()
    {
        $toolCall = (new ToolCall('id1', 'tool1'))->suspend();
        $stored = new MessageBag(Message::ofUser('Reserve a mooring at Sauzon'), new AssistantMessage($toolCall));

        $fulfilled = $this->toolCall(StoredConversation::continue($stored, $stored->withToolCall($toolCall->fulfill('Reserved mooring B4.'))));

        $this->assertSame(ToolCallState::Fulfilled, $fulfilled->getState());
        $this->assertSame('Reserved mooring B4.', $fulfilled->getContent());
    }

    public function testRepeatedDecisionIsIgnored()
    {
        $approved = (new ToolCall('id1', 'tool1'))->suspend()->approve();
        $stored = new MessageBag(Message::ofUser('Delete notes.txt'), new AssistantMessage($approved));

        $this->assertSame(ToolCallState::Approved, $this->toolCall(StoredConversation::continue($stored, $stored))->getState());
    }

    /**
     * @return iterable<string, array{ToolCall, ToolCall}>
     */
    public static function provideInvalidDecisions(): iterable
    {
        $toolCall = new ToolCall('id1', 'tool1');

        yield 'approval of a requested call' => [$toolCall, new ToolCall('id1', 'tool1', [], null, ToolCallState::Approved)];
        yield 'rejection of an approved call' => [$toolCall->suspend()->approve(), $toolCall->suspend()->reject()];
        yield 'fulfillment of a requested call' => [$toolCall, new ToolCall('id1', 'tool1', [], null, ToolCallState::Fulfilled, null, 'Reserved mooring B4.')];
        yield 'approval of another tool' => [$toolCall->suspend(), new ToolCall('id1', 'tool2', [], null, ToolCallState::Approved)];
        yield 'start of an approved call' => [$toolCall->suspend()->approve(), $toolCall->suspend()->approve()->start()->reject()];
    }

    #[DataProvider('provideInvalidDecisions')]
    public function testDecisionOnAToolCallThatIsNotSuspendedIsRejected(ToolCall $stored, ToolCall $decided)
    {
        $messages = new MessageBag(Message::ofUser('Delete notes.txt'), new AssistantMessage($stored));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The tool call "%s" with id "id1" can only be approved, rejected or fulfilled while it is suspended.', $decided->getName()));

        StoredConversation::continue($messages, $messages->withToolCall($decided));
    }

    public function testAnswerOfAStartedToolCallWithoutResultIsTakenOver()
    {
        $started = (new ToolCall('id1', 'tool1'))->suspend()->approve()->start();
        $stored = new MessageBag(Message::ofUser('Refund order A1'), new AssistantMessage($started));

        $messages = StoredConversation::continue($stored, $stored->withToolCall($started->fulfill('Refunded already.')));

        $this->assertTrue($this->toolCall($messages)->isFulfilled());
    }

    public function testStartedToolCallIsNotApprovedAgain()
    {
        $started = (new ToolCall('id1', 'tool1'))->suspend()->approve()->start();
        $stored = new MessageBag(Message::ofUser('Refund order A1'), new AssistantMessage($started));

        $messages = StoredConversation::continue($stored, $stored->withToolCall((new ToolCall('id1', 'tool1'))->suspend()->approve()));

        $this->assertSame($started->getStartToken(), $this->toolCall($messages)->getStartToken());
    }

    /**
     * @return iterable<string, array{ToolCall}>
     */
    public static function provideToolCallsToStart(): iterable
    {
        $toolCall = new ToolCall('id1', 'tool1');

        yield 'requested' => [$toolCall];
        yield 'suspended' => [$toolCall->suspend()];
        yield 'rejected' => [$toolCall->reject('Keep it.')];
        yield 'fulfilled' => [$toolCall->suspend()->fulfill('Refunded already.')];
    }

    #[DataProvider('provideToolCallsToStart')]
    public function testGivenStartIsNotTakenOver(ToolCall $toolCall)
    {
        $stored = new MessageBag(Message::ofUser('Refund order A1'), new AssistantMessage($toolCall));

        $messages = StoredConversation::continue($stored, $stored->withToolCall((new ToolCall('id1', 'tool1'))->suspend()->approve()->start()));

        $this->assertSame($toolCall, $this->toolCall($messages));
    }

    public function testDecisionsWithinAStartedToolCallOfASubagentAreTakenOverWithoutTheStart()
    {
        $inner = (new ToolCall('inner', 'delete'))->suspend();
        $delegation = new MessageBag(new AssistantMessage($inner));
        $outer = (new ToolCall('outer', 'janitor'))->delegate($delegation);
        $stored = new MessageBag(Message::ofUser('Clean up'), new AssistantMessage($outer));

        $toolCall = $this->toolCall(StoredConversation::continue($stored, $stored->withToolCall($outer->withDelegation($delegation->withToolCall($inner->approve()))->start())));

        $this->assertTrue($toolCall->isApproved());
        $this->assertTrue($toolCall->getDelegation()->getOpenToolCalls()[0]->isApproved());
    }

    /**
     * @return iterable<string, array{ToolCall}>
     */
    public static function provideDecidedToolCalls(): iterable
    {
        $toolCall = new ToolCall('id1', 'delete', ['path' => '/']);

        yield 'approved' => [$toolCall->suspend()->approve()];
        yield 'approved by construction' => [new ToolCall('id1', 'delete', ['path' => '/'], null, ToolCallState::Approved)];
        yield 'started' => [$toolCall->suspend()->approve()->start()];
        yield 'rejected' => [$toolCall->reject('Not today.')];
        yield 'fulfilled' => [$toolCall->suspend()->fulfill('Deleted.')];
        yield 'suspended' => [$toolCall->suspend()];
    }

    #[DataProvider('provideDecidedToolCalls')]
    public function testNewMessageEndingWithADecidedToolCallIsRejected(ToolCall $decided)
    {
        $stored = new MessageBag(Message::ofUser('Hello'), Message::ofAssistant('Hi'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The tool call "delete" with id "id1" is "%s", but not part of the stored conversation, only a stored suspended tool call can be decided.', $decided->getState()->value));

        StoredConversation::continue($stored, $stored->with(new AssistantMessage($decided)));
    }

    public function testNewMessagesWithRequestedOrAnsweredToolCallsAreTakenOver()
    {
        $rejected = (new ToolCall('id1', 'delete'))->reject('Not today.');
        $input = new MessageBag(
            Message::ofUser('Delete everything'),
            new AssistantMessage($rejected),
            Message::ofToolCall($rejected, 'Not today.'),
            new AssistantMessage(new ToolCall('id2', 'clock')),
        );

        $messages = StoredConversation::continue(new MessageBag(), $input);

        $this->assertCount(4, $messages->getMessages());
    }

    /**
     * @return iterable<string, array{list<ToolCall>}>
     */
    public static function provideRoundsWithoutIds(): iterable
    {
        yield 'rejected call first' => [[(new ToolCall('', 'delete'))->reject('Needs approval.'), new ToolCall('', 'clock')]];
        yield 'rejected call last' => [[new ToolCall('', 'clock'), (new ToolCall('', 'delete'))->reject('Needs approval.')]];
    }

    /**
     * @param list<ToolCall> $toolCalls
     */
    #[DataProvider('provideRoundsWithoutIds')]
    public function testRoundWithoutIdsIsContinuedWithANewMessage(array $toolCalls)
    {
        $stored = new MessageBag(Message::ofUser('Delete my notes and tell me the time'), new AssistantMessage(...$toolCalls));
        foreach ($toolCalls as $toolCall) {
            $stored = $stored->with(Message::ofToolCall($toolCall, 'Done.'));
        }

        $messages = StoredConversation::continue($stored, $stored->with(Message::ofUser('Thanks')));

        $this->assertCount(\count($stored) + 1, $messages);
        $this->assertSame($stored->getMessages()[1], $messages->getMessages()[1]);
    }

    public function testGivenCopyWithAnotherNumberOfToolCallsIsRejected()
    {
        $stored = new MessageBag(Message::ofUser('Delete notes.txt'), $message = new AssistantMessage((new ToolCall('id1', 'delete'))->suspend(), new ToolCall('id2', 'clock')));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The message "%s" has 2 tool calls in the stored conversation, but 1 given.', $message->getId()->toRfc4122()));

        $forged = new AssistantMessage((new ToolCall('id1', 'delete'))->suspend()->approve());
        $reflection = new \ReflectionProperty(AssistantMessage::class, 'id');
        $reflection->setValue($forged, $message->getId());

        StoredConversation::continue($stored, new MessageBag(Message::ofUser('Delete notes.txt'), $forged));
    }

    private function toolCall(MessageBag $messages): ToolCall
    {
        $assistantMessage = $messages->getMessages()[1];
        $this->assertInstanceOf(AssistantMessage::class, $assistantMessage);

        return $assistantMessage->getToolCalls()[0];
    }
}
