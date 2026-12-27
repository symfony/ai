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
use Symfony\AI\Platform\Exception\LogicException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\ImageUrl;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\IdentifierAwareTrait;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\ToolCallStatus;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Metadata\MetadataAwareTrait;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\TimeBasedUidInterface;
use Symfony\Component\Uid\Uuid;

final class MessageBagTest extends TestCase
{
    public function testGetSystemMessage()
    {
        $messageBag = new MessageBag(
            Message::forSystem('My amazing system prompt.'),
            Message::ofAssistant('It is time to sleep.'),
            Message::ofUser('Hello, world!'),
            Message::ofToolCall(new ToolCall('tool', 'tool_name', ['param' => 'value']), 'Yes, go sleeping.'),
        );

        $systemMessage = $messageBag->getSystemMessage();

        $this->assertSame('My amazing system prompt.', $systemMessage->getContent());
    }

    public function testGetSystemMessageWithMultipleSystemMessages()
    {
        $messageBag = new MessageBag(
            Message::forSystem('First system prompt.'),
            Message::ofAssistant('It is time to sleep.'),
            Message::forSystem('Second system prompt.'),
            Message::ofUser('Hello, world!'),
            Message::forSystem('Third system prompt.'),
        );

        $systemMessage = $messageBag->getSystemMessage();

        $this->assertSame('First system prompt.'.\PHP_EOL.\PHP_EOL.'Second system prompt.'.\PHP_EOL.\PHP_EOL.'Third system prompt.', $systemMessage->getContent());
    }

    public function testGetSystemMessageWithoutSystemMessage()
    {
        $messageBag = new MessageBag(
            Message::ofAssistant('It is time to sleep.'),
            Message::ofUser('Hello, world!'),
            Message::ofToolCall(new ToolCall('tool', 'tool_name', ['param' => 'value']), 'Yes, go sleeping.'),
        );

        $this->assertNull($messageBag->getSystemMessage());
    }

    public function testWith()
    {
        $messageBag = new MessageBag(
            Message::forSystem('My amazing system prompt.'),
            Message::ofAssistant('It is time to sleep.'),
            Message::ofUser('Hello, world!'),
        );

        $newMessage = Message::ofAssistant('It is time to wake up.');
        $newMessageBag = $messageBag->with($newMessage);

        $this->assertCount(3, $messageBag);
        $this->assertCount(4, $newMessageBag);

        $newMessageFromBag = $newMessageBag->getMessages()[3];

        $this->assertInstanceOf(AssistantMessage::class, $newMessageFromBag);
        $this->assertSame('It is time to wake up.', $newMessageFromBag->asText());
    }

    public function testMerge()
    {
        $messageBag = new MessageBag(
            Message::forSystem('My amazing system prompt.'),
            Message::ofAssistant('It is time to sleep.'),
            Message::ofUser('Hello, world!'),
        );

        $messageBag = $messageBag->merge(new MessageBag(
            Message::ofAssistant('It is time to wake up.')
        ));

        $this->assertCount(4, $messageBag);

        $messageFromBag = $messageBag->getMessages()[3];

        $this->assertInstanceOf(AssistantMessage::class, $messageFromBag);
        $this->assertSame('It is time to wake up.', $messageFromBag->asText());
    }

    public function testWithoutSystemMessage()
    {
        $messageBag = new MessageBag(
            Message::forSystem('My amazing system prompt.'),
            Message::ofAssistant('It is time to sleep.'),
            Message::forSystem('A system prompt in the middle.'),
            Message::ofUser('Hello, world!'),
            Message::forSystem('Another system prompt at the end'),
        );

        $newMessageBag = $messageBag->withoutSystemMessage();

        $this->assertCount(5, $messageBag);
        $this->assertCount(2, $newMessageBag);

        $assistantMessage = $newMessageBag->getMessages()[0];
        $this->assertInstanceOf(AssistantMessage::class, $assistantMessage);
        $this->assertSame('It is time to sleep.', $assistantMessage->asText());

        $userMessage = $newMessageBag->getMessages()[1];
        $this->assertInstanceOf(UserMessage::class, $userMessage);
        $this->assertInstanceOf(Text::class, $userMessage->getContent()[0]);
        $this->assertSame('Hello, world!', $userMessage->getContent()[0]->getText());
    }

    public function testSystemMessageRemovalPreservesOrderIdentityAndDuplicates()
    {
        $userMessage = Message::ofUser('Hello!');
        $assistantMessage = Message::ofAssistant('Hi!');
        $systemMessage = Message::forSystem('System prompt.');
        $originalMessages = [$systemMessage, $userMessage, $systemMessage, $assistantMessage, $userMessage, $systemMessage];
        $messageBag = new MessageBag(...$originalMessages);
        $expectedMessages = [$userMessage, $assistantMessage, $userMessage];

        $newMessageBag = $messageBag->withoutSystemMessage();

        $this->assertNotSame($messageBag, $newMessageBag);
        $this->assertSame($messageBag->getId(), $newMessageBag->getId());
        $this->assertSame($originalMessages, $messageBag->getMessages());
        $this->assertSame($expectedMessages, $newMessageBag->getMessages());
    }

    public function testSystemMessageRemovalFromEmptyBag()
    {
        $messageBag = new MessageBag();

        $this->assertSame([], $messageBag->withoutSystemMessage()->getMessages());
    }

    public function testSystemMessageRemovalWithOnlySystemMessages()
    {
        $messageBag = new MessageBag(Message::forSystem('First prompt.'), Message::forSystem('Second prompt.'));

        $this->assertSame([], $messageBag->withoutSystemMessage()->getMessages());
        $this->assertCount(2, $messageBag);
    }

    public function testSystemMessageRemovalWithoutSystemMessages()
    {
        $originalMessages = [Message::ofUser('Hello!'), Message::ofAssistant('Hi!')];
        $messageBag = new MessageBag(...$originalMessages);

        $this->assertSame($originalMessages, $messageBag->withoutSystemMessage()->getMessages());
        $this->assertSame($originalMessages, $messageBag->getMessages());
    }

    public function testWithoutToolMessages()
    {
        $messageBag = new MessageBag(
            Message::ofUser('What is the weather?'),
            Message::ofAssistant(new ToolCall('id1', 'get_weather', ['city' => 'Paris'])),
            Message::ofToolCall(new ToolCall('id1', 'get_weather', ['city' => 'Paris']), 'It is sunny.'),
            Message::ofAssistant('The weather in Paris is sunny.'),
            Message::ofAssistant('Let me check again.', new ToolCall('id2', 'get_weather', ['city' => 'Paris'])),
        );

        $newMessageBag = $messageBag->withoutToolMessages();

        $this->assertCount(5, $messageBag);
        $this->assertCount(3, $newMessageBag);

        $userMessage = $newMessageBag->getMessages()[0];
        $this->assertInstanceOf(UserMessage::class, $userMessage);

        $assistantMessage = $newMessageBag->getMessages()[1];
        $this->assertInstanceOf(AssistantMessage::class, $assistantMessage);
        $this->assertSame('The weather in Paris is sunny.', $assistantMessage->asText());

        $assistantWithToolCall = $newMessageBag->getMessages()[2];
        $this->assertInstanceOf(AssistantMessage::class, $assistantWithToolCall);
        $this->assertSame('Let me check again.', $assistantWithToolCall->asText());
    }

    public function testWithSystemMessage()
    {
        $messageBag = new MessageBag(
            Message::ofAssistant('It is time to sleep.'),
            Message::ofUser('Hello, world!'),
        );

        $newMessage = Message::forSystem('My amazing system prompt.');
        $newMessageBag = $messageBag->withSystemMessage($newMessage);

        $this->assertCount(2, $messageBag);
        $this->assertCount(3, $newMessageBag);

        $newMessageBagMessage = $newMessageBag->getMessages()[0];

        $this->assertInstanceOf(SystemMessage::class, $newMessageBagMessage);
        $this->assertSame('My amazing system prompt.', $newMessageBagMessage->getContent());
    }

    public function testWithSystemMessagePrependsToCopy()
    {
        $originalBag = new MessageBag(
            Message::ofAssistant('It is time to sleep.'),
            Message::ofUser('Hello, world!'),
        );

        $messageBag = $originalBag->withSystemMessage(Message::forSystem('My amazing system prompt.'));

        $this->assertCount(2, $originalBag);
        $this->assertCount(3, $messageBag);

        $first = $messageBag->getMessages()[0];
        $this->assertInstanceOf(SystemMessage::class, $first);
        $this->assertSame('My amazing system prompt.', $first->getContent());
    }

    public function testRemoveSystemMessageMutatesInPlace()
    {
        $messageBag = new MessageBag(
            Message::forSystem('My amazing system prompt.'),
            Message::ofAssistant('It is time to sleep.'),
            Message::forSystem('A system prompt in the middle.'),
            Message::ofUser('Hello, world!'),
            Message::forSystem('Another system prompt at the end'),
        );

        $messageBag = $messageBag->withoutSystemMessage();

        $this->assertCount(2, $messageBag);

        $assistantMessage = $messageBag->getMessages()[0];
        $this->assertInstanceOf(AssistantMessage::class, $assistantMessage);
        $this->assertSame('It is time to sleep.', $assistantMessage->asText());

        $userMessage = $messageBag->getMessages()[1];
        $this->assertInstanceOf(UserMessage::class, $userMessage);
        $this->assertInstanceOf(Text::class, $userMessage->getContent()[0]);
        $this->assertSame('Hello, world!', $userMessage->getContent()[0]->getText());
    }

    public function testContainsImageReturnsFalseWithoutImage()
    {
        $messageBag = new MessageBag(
            Message::ofAssistant('It is time to sleep.'),
            Message::ofUser('Hello, world!'),
        );

        $this->assertFalse($messageBag->containsImage());
    }

    public function testContainsImageReturnsTrueWithImage()
    {
        $messageBag = new MessageBag(
            Message::ofAssistant('It is time to sleep.'),
            Message::ofUser('Hello, world!'),
            Message::ofUser('My hint for how to analyze an image.', new ImageUrl('http://image-generator.local/my-fancy-image.png')),
        );

        $this->assertTrue($messageBag->containsImage());
    }

    public function testForIdCreatesABagWithTheGivenIdAndMessages()
    {
        $id = Uuid::v7();
        $message = Message::ofUser('Hello!');

        $messageBag = MessageBag::forId($id, $message);

        $this->assertSame($id, $messageBag->getId());
        $this->assertSame([$message], $messageBag->getMessages());
    }

    public function testForIdTurnsStringsIntoUserMessages()
    {
        $messageBag = MessageBag::forId(Uuid::v7(), Message::forSystem('Be brief.'), 'What is my name?');

        $this->assertInstanceOf(SystemMessage::class, $messageBag->getMessages()[0]);
        $this->assertInstanceOf(UserMessage::class, $messageBag->getMessages()[1]);
        $this->assertSame('What is my name?', $messageBag->getUserMessage()?->asText());
    }

    public function testWithIdReturnsCopyWithGivenId()
    {
        $id = Uuid::v7();
        $messageBag = new MessageBag(Message::ofUser('Hello!'));
        $messageBag->getMetadata()->add('key', 'value');

        $newMessageBag = $messageBag->withId($id);

        $this->assertNotSame($messageBag, $newMessageBag);
        $this->assertSame($id, $newMessageBag->getId());
        $this->assertFalse($messageBag->getId()->equals($id));
        $this->assertSame($messageBag->getMessages(), $newMessageBag->getMessages());
        $this->assertSame('value', $newMessageBag->getMetadata()->get('key'));
    }

    public function testCopiesDoNotShareMetadata()
    {
        $messageBag = new MessageBag();
        $messageBag->getMetadata()->add('key', 'value');

        $newMessageBag = $messageBag->with(Message::ofUser('Hello!'));
        $newMessageBag->getMetadata()->add('other', 'value');

        $this->assertFalse($messageBag->getMetadata()->has('other'));
        $this->assertSame('value', $newMessageBag->getMetadata()->get('key'));
    }

    public function testItCanHandleMetadata()
    {
        $messageBag = new MessageBag();
        $metadata = $messageBag->getMetadata();

        $this->assertCount(0, $metadata);

        $metadata->add('key', 'value');
        $metadata = $messageBag->getMetadata();

        $this->assertCount(1, $metadata);
    }

    public function testGetUserMessage()
    {
        $messageBag = new MessageBag(
            Message::forSystem('My amazing system prompt.'),
            Message::ofAssistant('It is time to sleep.'),
            Message::ofUser('Hello, world!'),
            Message::ofAssistant('How can I help you?'),
        );

        $userMessage = $messageBag->getUserMessage();

        $this->assertInstanceOf(UserMessage::class, $userMessage);
        $this->assertInstanceOf(Text::class, $userMessage->getContent()[0]);
        $this->assertSame('Hello, world!', $userMessage->getContent()[0]->getText());
    }

    public function testGetUserMessageReturnsNullWithoutUserMessage()
    {
        $messageBag = new MessageBag(
            Message::forSystem('My amazing system prompt.'),
            Message::ofAssistant('It is time to sleep.'),
        );

        $this->assertNull($messageBag->getUserMessage());
    }

    public function testGetUserMessageReturnsFirstUserMessage()
    {
        $messageBag = new MessageBag(
            Message::forSystem('My amazing system prompt.'),
            Message::ofUser('First user message'),
            Message::ofAssistant('Response'),
            Message::ofUser('Second user message'),
        );

        $userMessage = $messageBag->getUserMessage();

        $this->assertInstanceOf(UserMessage::class, $userMessage);
        $this->assertInstanceOf(Text::class, $userMessage->getContent()[0]);
        $this->assertSame('First user message', $userMessage->getContent()[0]->getText());
    }

    public function testGetUserMessageText()
    {
        $messageBag = new MessageBag(
            Message::forSystem('My amazing system prompt.'),
            Message::ofUser('Hello, world!'),
            Message::ofAssistant('How can I help you?'),
        );

        $userMessage = $messageBag->getUserMessage();
        $userText = $userMessage?->asText();

        $this->assertSame('Hello, world!', $userText);
    }

    public function testGetUserMessageTextReturnsNullWithoutUserMessage()
    {
        $messageBag = new MessageBag(
            Message::forSystem('My amazing system prompt.'),
            Message::ofAssistant('It is time to sleep.'),
        );

        $userMessage = $messageBag->getUserMessage();

        $this->assertNull($userMessage?->asText());
    }

    public function testGetUserMessageTextWithMultipleTextParts()
    {
        $messageBag = new MessageBag(
            Message::forSystem('My amazing system prompt.'),
            Message::ofUser('Part one', 'Part two', 'Part three'),
            Message::ofAssistant('Response'),
        );

        $userMessage = $messageBag->getUserMessage();
        $userText = $userMessage?->asText();

        $this->assertSame('Part one Part two Part three', $userText);
    }

    public function testGetUserMessageTextIgnoresNonTextContent()
    {
        $messageBag = new MessageBag(
            Message::forSystem('My amazing system prompt.'),
            Message::ofUser('Text content', new ImageUrl('http://example.com/image.png')),
            Message::ofAssistant('Response'),
        );

        $userMessage = $messageBag->getUserMessage();
        $userText = $userMessage?->asText();

        // Should only return the text content, ignoring the image
        $this->assertSame('Text content', $userText);
    }

    public function testGetIterator()
    {
        $systemMessage = Message::forSystem('My amazing system prompt.');
        $assistantMessage = Message::ofAssistant('It is time to sleep.');
        $userMessage = Message::ofUser('Hello, world!');

        $messageBag = new MessageBag($systemMessage, $assistantMessage, $userMessage);

        $iterator = $messageBag->getIterator();

        $this->assertInstanceOf(\ArrayIterator::class, $iterator);
        $this->assertCount(3, $iterator);

        $messages = iterator_to_array($iterator);
        $this->assertSame($systemMessage, $messages[0]);
        $this->assertSame($assistantMessage, $messages[1]);
        $this->assertSame($userMessage, $messages[2]);
    }

    public function testMessageBagIsIterable()
    {
        $systemMessage = Message::forSystem('My amazing system prompt.');
        $assistantMessage = Message::ofAssistant('It is time to sleep.');
        $userMessage = Message::ofUser('Hello, world!');

        $messageBag = new MessageBag($systemMessage, $assistantMessage, $userMessage);

        $collectedMessages = [];
        foreach ($messageBag as $index => $message) {
            $collectedMessages[$index] = $message;
        }

        $this->assertCount(3, $collectedMessages);
        $this->assertSame($systemMessage, $collectedMessages[0]);
        $this->assertSame($assistantMessage, $collectedMessages[1]);
        $this->assertSame($userMessage, $collectedMessages[2]);
    }

    public function testMessageBagCanReplaceMessage()
    {
        $userMessage = Message::ofUser('Hello World');

        $messageBag = new MessageBag($userMessage);

        /** @var AbstractUid&TimeBasedUidInterface $existingMessageUuid */
        $existingMessageUuid = $userMessage->getId();

        $newMessageBag = $messageBag->replace($existingMessageUuid, Message::ofUser('Hello from a new user message'));

        $this->assertSame('Hello World', $messageBag->getUserMessage()->asText());
        $this->assertSame('Hello from a new user message', $newMessageBag->getUserMessage()->asText());
    }

    public function testMessageBagCanReturnLatestAs()
    {
        $latestMessageAsUser = Message::ofUser('Hello world');
        $latestMessageAsAssistant = Message::ofAssistant('Hello from an assistant');

        $messageBag = new MessageBag($latestMessageAsUser, $latestMessageAsAssistant);

        $this->assertSame($latestMessageAsUser, $messageBag->latestAs(Role::User));
    }

    public function testMessageBagReturnsLastMessageOfRoleAsLatest()
    {
        $firstUserMessage = Message::ofUser('First');
        $lastUserMessage = Message::ofUser('Last');

        $messageBag = new MessageBag($firstUserMessage, Message::ofAssistant('Answer'), $lastUserMessage, Message::ofAssistant('Answer'));

        $this->assertSame($lastUserMessage, $messageBag->latestAs(Role::User));
    }

    public function testLatestAsThrowsWithoutMessageOfRole()
    {
        $messageBag = new MessageBag(Message::ofUser('Hello'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No message found for role "Assistant".');

        $messageBag->latestAs(Role::Assistant);
    }

    public function testLatestAsReturnsMessageClassOfRole()
    {
        $system = Message::forSystem('System');
        $user = Message::ofUser('User');
        $assistant = Message::ofAssistant('Assistant');
        $toolCall = Message::ofToolCall(new ToolCall('tool', 'tool_name'), 'Result');

        $messageBag = new MessageBag($system, $user, $assistant, $toolCall);

        $this->assertSame($system, $messageBag->latestAs(Role::System));
        $this->assertSame($user, $messageBag->latestAs(Role::User));
        $this->assertSame($assistant, $messageBag->latestAs(Role::Assistant));
        $this->assertSame($toolCall, $messageBag->latestAs(Role::ToolCall));
    }

    public function testLatestAsSkipsCustomMessageOfRole()
    {
        $userMessage = Message::ofUser('Hello');

        $messageBag = new MessageBag($userMessage, $this->createCustomUserMessage());

        $this->assertSame($userMessage, $messageBag->latestAs(Role::User));
    }

    public function testLatestAsThrowsWithOnlyCustomMessageOfRole()
    {
        $messageBag = new MessageBag($this->createCustomUserMessage());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No message found for role "User".');

        $messageBag->latestAs(Role::User);
    }

    public function testReplaceThrowsForUnknownUuid()
    {
        $messageBag = new MessageBag(Message::ofUser('Hello'));
        $uuid = Uuid::v7();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('No message found for Uuid: "%s".', $uuid->toRfc4122()));

        $messageBag->replace($uuid, Message::ofUser('Replacement'));
    }

    public function testReplaceThrowsForDuplicateUuid()
    {
        $userMessage = Message::ofUser('Hello');
        $messageBag = new MessageBag($userMessage, $userMessage);

        /** @var AbstractUid&TimeBasedUidInterface $uuid */
        $uuid = $userMessage->getId();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('More than one message found for Uuid');

        $messageBag->replace($uuid, Message::ofUser('Replacement'));
    }

    public function testIsLastMessageFromReturnsFalseForEmptyBag()
    {
        $this->assertFalse((new MessageBag())->isLastMessageFrom(Role::User));
    }

    public function testIsLastMessageFromMatchesTheLastMessageRole()
    {
        $messageBag = new MessageBag(
            Message::forSystem('System prompt.'),
            Message::ofUser('Hello, world!'),
        );

        $this->assertTrue($messageBag->isLastMessageFrom(Role::User));
        $this->assertFalse($messageBag->isLastMessageFrom(Role::Assistant));
        $this->assertFalse($messageBag->isLastMessageFrom(Role::System));

        $messageBag = $messageBag->with(Message::ofAssistant('Hi there!'));

        $this->assertFalse($messageBag->isLastMessageFrom(Role::User));
        $this->assertTrue($messageBag->isLastMessageFrom(Role::Assistant));
    }

    public function testWithToolCallReplacesTheToolCallInItsAssistantMessage()
    {
        $toolCall = (new ToolCall('id1', 'tool1'))->suspend();
        $assistantMessage = new AssistantMessage($toolCall);
        $messages = new MessageBag(Message::ofUser('Delete notes.txt'), $assistantMessage);

        $approved = $messages->withToolCall($toolCall->approve());

        $this->assertTrue($approved->getId()->equals($messages->getId()));
        $this->assertTrue($approved->getMessages()[1]->getId()->equals($assistantMessage->getId()));
        $this->assertInstanceOf(AssistantMessage::class, $approved->getMessages()[1]);
        $this->assertSame(ToolCallState::Approved, $approved->getMessages()[1]->getToolCalls()[0]->getState());
        $this->assertTrue($assistantMessage->getToolCalls()[0]->isSuspended());
    }

    public function testWithToolCallRejectsAnUnknownToolCall()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No assistant message has a tool call with id "id1".');

        (new MessageBag(Message::ofUser('Hello')))->withToolCall(new ToolCall('id1', 'tool1'));
    }

    public function testWithToolCallRejectsAnAmbiguousId()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The assistant message has 2 tool calls with id "", replace them with AssistantMessage::withToolCalls() instead.');

        (new MessageBag(Message::ofUser('Hello'), new AssistantMessage(new ToolCall('', 'clock'), new ToolCall('', 'delete'))))->withToolCall((new ToolCall('', 'delete'))->reject());
    }

    public function testToolCallsAreTheCallsOfTheRoundTheConversationEndsWith()
    {
        $answered = new ToolCall('id1', 'tool1');
        $suspended = (new ToolCall('id2', 'tool2'))->suspend();
        $approved = (new ToolCall('id3', 'tool3'))->suspend()->approve();

        $messages = new MessageBag(Message::ofUser('Hello'), $assistantMessage = new AssistantMessage($answered, $suspended, $approved), Message::ofToolCall($answered, 'Done'));

        $this->assertSame($assistantMessage, $messages->getToolCallRound()?->getAssistantMessage());
        $this->assertSame([$answered, $suspended, $approved], $messages->getToolCalls());
        $this->assertSame([$answered], $messages->getToolCalls(ToolCallStatus::Answered));
        $this->assertSame([$suspended, $approved], $messages->getToolCalls(ToolCallStatus::AwaitingDecision, ToolCallStatus::Ready));
    }

    public function testConversationWithoutToolCallsAtTheEndHasNoRound()
    {
        $this->assertNull((new MessageBag(Message::ofUser('Hello')))->getToolCallRound());
        $this->assertNull((new MessageBag(Message::ofUser('Hello'), Message::ofAssistant('Hi')))->getToolCallRound());
        $this->assertNull((new MessageBag(Message::ofUser('Hello'), new AssistantMessage(new ToolCall('id1', 'tool1')), Message::ofUser('Never mind')))->getToolCallRound());
        $this->assertSame([], (new MessageBag(Message::ofUser('Hello')))->getToolCalls());
    }

    public function testToolCallsLeftBehindByALaterMessageAreAnsweredByTheirState()
    {
        $calls = [
            new ToolCall('id1', 'tool1'),
            (new ToolCall('id2', 'tool1'))->suspend(),
            (new ToolCall('id3', 'tool1'))->suspend()->approve(),
            (new ToolCall('id4', 'tool1'))->reject('Keep it.'),
            new ToolCall('id5', 'tool1'),
        ];
        $messages = new MessageBag(
            Message::ofUser('Delete the files'),
            new AssistantMessage(...$calls),
            Message::ofToolCall($calls[4], 'Deleted'),
            Message::ofUser('Never mind'),
        );
        $messages->getMetadata()->add('key', 'value');

        $answered = $messages->withAnsweredToolCalls();

        $this->assertTrue($answered->getId()->equals($messages->getId()));
        $this->assertSame('value', $answered->getMetadata()->get('key'));

        $answers = [];
        foreach (\array_slice($answered->getMessages(), 2, 5) as $message) {
            $this->assertInstanceOf(ToolCallMessage::class, $message);
            $answers[$message->getToolCall()->getId()] = $message->asText();
        }

        $this->assertSame([
            'id5' => 'Deleted',
            'id1' => 'The tool call was not answered.',
            'id2' => 'The tool call was suspended and neither approved nor rejected.',
            'id3' => 'The tool call was approved, but not executed.',
            'id4' => 'Keep it.',
        ], $answers);
        $this->assertInstanceOf(UserMessage::class, $answered->getMessages()[7]);
    }

    public function testToolCallIdReusedInALaterRoundIsAnsweredAsWell()
    {
        $clock = new ToolCall('0', 'clock');
        $delete = (new ToolCall('0', 'delete'))->suspend();
        $messages = new MessageBag(
            Message::ofUser('What time is it?'),
            new AssistantMessage($clock),
            Message::ofToolCall($clock, '10:00'),
            new AssistantMessage($delete),
            Message::ofUser('Never mind'),
        );

        $answered = $messages->withAnsweredToolCalls()->getMessages();

        $this->assertCount(6, $answered);
        $this->assertInstanceOf(ToolCallMessage::class, $answered[4]);
        $this->assertSame('delete', $answered[4]->getToolCall()->getName());
    }

    public function testBagWithoutToolCallsLeftBehindStaysUntouched()
    {
        $toolCall = new ToolCall('id1', 'tool1');
        $answered = new MessageBag(Message::ofUser('Hello'), new AssistantMessage($toolCall), Message::ofToolCall($toolCall, 'Done'), Message::ofUser('Thanks'));
        $pending = new MessageBag(Message::ofUser('Hello'), new AssistantMessage($toolCall->suspend()));

        $this->assertSame($answered, $answered->withAnsweredToolCalls());
        $this->assertSame($pending, $pending->withAnsweredToolCalls());
    }

    /**
     * @return iterable<string, array{ToolCall, string}>
     */
    public static function provideLeftBehindToolCalls(): iterable
    {
        $toolCall = new ToolCall('id1', 'tool1');

        yield 'requested' => [$toolCall, 'The tool call was not answered.'];
        yield 'suspended' => [$toolCall->suspend('Needs approval.'), 'The tool call was suspended and neither approved nor rejected.'];
        yield 'approved' => [$toolCall->suspend()->approve(), 'The tool call was approved, but not executed.'];
        yield 'started' => [$toolCall->suspend()->approve()->start(), 'The tool call was started, but its result is unknown.'];
        yield 'rejected without reason' => [$toolCall->reject(), 'The tool call was rejected.'];
        yield 'rejected' => [$toolCall->reject('Not allowed.'), 'Not allowed.'];
        yield 'fulfilled' => [$toolCall->suspend()->fulfill('Reserved mooring B4.'), 'Reserved mooring B4.'];
    }

    #[DataProvider('provideLeftBehindToolCalls')]
    public function testLeftBehindToolCallIsAnsweredByItsState(ToolCall $toolCall, string $answer)
    {
        $messages = (new MessageBag(Message::ofUser('Hello'), new AssistantMessage($toolCall), Message::ofUser('Never mind')))->withAnsweredToolCalls();

        $this->assertInstanceOf(ToolCallMessage::class, $messages->getMessages()[2]);
        $this->assertSame($answer, $messages->getMessages()[2]->asText());
    }

    public function testToolCallsWithoutIdAreAnsweredOneAtATime()
    {
        $clock = new ToolCall('', 'clock');
        $delete = (new ToolCall('', 'delete'))->reject('Not allowed.');

        $messages = (new MessageBag(Message::ofUser('Hello'), new AssistantMessage($clock, $delete), Message::ofToolCall($clock, '12:00'), Message::ofUser('Never mind')))->withAnsweredToolCalls();

        $this->assertCount(5, $messages);
        $this->assertInstanceOf(ToolCallMessage::class, $messages->getMessages()[3]);
        $this->assertSame('Not allowed.', $messages->getMessages()[3]->asText());
    }

    public function testBranchReferencesItsParentAndLeavesItUntouched()
    {
        $messages = new MessageBag($first = Message::ofUser('First'), $second = Message::ofUser('Second'));
        $messages->getMetadata()->add('user', 'alice');

        $branch = $messages->branch($first->getId(), Message::ofUser('Summary'), $second);

        $this->assertFalse($messages->getId()->equals($branch->getId()));
        $this->assertTrue($messages->getId()->equals($branch->getParent()?->getConversationId()));
        $this->assertTrue($first->getId()->equals($branch->getParent()->getMessageId()));
        $this->assertSame('alice', $branch->getMetadata()->get('user'));
        $this->assertCount(2, $branch);
        $this->assertCount(2, $messages);
        $this->assertNull($messages->getParent());
        $this->assertNull($messages->getContinuation());
    }

    public function testBranchBeforeTheFirstMessage()
    {
        $messages = new MessageBag(Message::ofUser('First'));

        $branch = $messages->branch(null, Message::ofUser('First, but edited'));

        $this->assertTrue($messages->getId()->equals($branch->getParent()?->getConversationId()));
        $this->assertNull($branch->getParent()->getMessageId());
        $this->assertCount(1, $branch);
    }

    public function testBranchAfterAnUnknownMessageThrows()
    {
        $this->expectException(InvalidArgumentException::class);

        (new MessageBag())->branch(Message::ofUser('First')->getId());
    }

    public function testAnswerOfALeftBehindToolCallDoesNotRepeatTheConversationOfItsSubagent()
    {
        $toolCall = (new ToolCall('id1', 'janitor'))->delegate(new MessageBag(Message::ofUser('Clean up')));
        $messages = (new MessageBag(new AssistantMessage($toolCall), Message::ofUser('Never mind')))->withAnsweredToolCalls()->getMessages();

        $this->assertInstanceOf(ToolCallMessage::class, $messages[1]);
        $this->assertSame('id1', $messages[1]->getToolCall()->getId());
        $this->assertNull($messages[1]->getToolCall()->getDelegation());
    }

    public function testDecidesOnToolCallsOfEverySubagent()
    {
        $inner = new MessageBag(new AssistantMessage((new ToolCall('id1', 'delete'))->suspend()));
        $middle = new MessageBag(new AssistantMessage((new ToolCall('id1', 'janitor'))->delegate($inner)));
        // the ids repeat, in the subagents as well as in parallel calls
        $messages = new MessageBag(new AssistantMessage(
            (new ToolCall('id1', 'manager'))->delegate($middle),
            (new ToolCall('id1', 'refund'))->suspend(),
            new ToolCall('id2', 'clock'),
            (new ToolCall('id3', 'mail'))->suspend()->approve()->start(),
        ));

        $asked = [];
        $decided = $messages->withDecidedToolCalls(static function (ToolCall $toolCall, ?ToolCall $parent) use (&$asked): ToolCall {
            $asked[] = [$toolCall->getName(), $parent?->getName()];

            return $toolCall->isStarted() ? $toolCall->reject('Interrupted.') : $toolCall->approve();
        });

        $this->assertSame([['delete', 'janitor'], ['refund', null], ['mail', null]], $asked);
        [$manager, $refund, $clock, $mail] = $decided->getToolCalls();
        $this->assertTrue($manager->isApproved());
        [$janitor] = $manager->getDelegation()->getToolCalls();
        $this->assertTrue($janitor->isApproved());
        $this->assertTrue($janitor->getDelegation()->getToolCalls()[0]->isApproved());
        $this->assertTrue($refund->isApproved());
        $this->assertSame(ToolCallState::Requested, $clock->getState());
        $this->assertTrue($mail->isRejected());
        $this->assertTrue($messages->getToolCalls()[0]->isSuspended());
    }

    public function testToolCallReturnedUnchangedStaysUndecided()
    {
        $delegation = new MessageBag(new AssistantMessage((new ToolCall('a', 'delete'))->suspend(), (new ToolCall('b', 'delete'))->suspend()));
        $messages = new MessageBag(new AssistantMessage((new ToolCall('id1', 'janitor'))->delegate($delegation)));

        $decided = $messages->withDecidedToolCalls(static fn (ToolCall $toolCall): ToolCall => 'a' === $toolCall->getId() ? $toolCall->approve() : $toolCall);

        [$janitor] = $decided->getToolCalls();
        $this->assertTrue($janitor->isSuspended());
        $this->assertCount(1, $janitor->getDelegation()->getToolCalls(ToolCallStatus::AwaitingDecision));

        $this->assertTrue($decided->withDecidedToolCalls(static fn (ToolCall $toolCall): ToolCall => $toolCall->reject())->getToolCalls()[0]->isApproved());
    }

    public function testAnsweredToolCallsNeedNoDecision()
    {
        $toolCall = (new ToolCall('id1', 'delete'))->suspend();
        $decide = static fn (ToolCall $toolCall): ToolCall => throw new LogicException('Nothing to decide.');

        $this->assertCount(2, (new MessageBag(new AssistantMessage($toolCall), Message::ofToolCall($toolCall, 'Done.')))->withDecidedToolCalls($decide));
        $this->assertCount(1, (new MessageBag(Message::ofUser('Hi')))->withDecidedToolCalls($decide));
    }

    private function createCustomUserMessage(): MessageInterface
    {
        return new class implements MessageInterface {
            use IdentifierAwareTrait;
            use MetadataAwareTrait;

            public function getRole(): Role
            {
                return Role::User;
            }

            public function getContent(): string
            {
                return 'Custom';
            }
        };
    }
}
