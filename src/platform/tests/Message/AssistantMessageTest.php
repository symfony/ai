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
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tests\Helper\UuidAssertionTrait;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\TimeBasedUidInterface;
use Symfony\Component\Uid\UuidV7;

final class AssistantMessageTest extends TestCase
{
    use UuidAssertionTrait;

    public function testTheRoleOfTheMessageIsAsExpected()
    {
        $this->assertSame(Role::Assistant, (new AssistantMessage())->getRole());
    }

    public function testConstructionWithoutToolCallIsPossible()
    {
        $message = new AssistantMessage(new Text('foo'));

        $this->assertSame('foo', $message->asText());
        $this->assertSame([], $message->getToolCalls());
        $this->assertFalse($message->hasToolCalls());
    }

    public function testConstructionWithoutContentIsPossible()
    {
        $toolCall = new ToolCall('foo', 'foo');
        $message = new AssistantMessage($toolCall);

        $this->assertNull($message->asText());
        $this->assertSame([$toolCall], $message->getToolCalls());
        $this->assertTrue($message->hasToolCalls());
    }

    public function testConstructionWithThinkingIsPossible()
    {
        $thinking = new Thinking('reasoning', 'sig');
        $message = new AssistantMessage($thinking, new Text('answer'));

        $this->assertTrue($message->hasThinking());
        $this->assertSame([$thinking], $message->getThinking());
        $this->assertSame('answer', $message->asText());
    }

    public function testTypedContentKeepsOrderAndIdentity()
    {
        $firstToolCall = new ToolCall('first', 'tool');
        $secondToolCall = new ToolCall('second', 'tool');
        $firstThinking = new Thinking('First thought.', 'first-signature');
        $secondThinking = new Thinking('Second thought.', 'second-signature');
        $message = new AssistantMessage(
            new Text('Answer.'),
            $firstToolCall,
            $firstThinking,
            $secondToolCall,
            $secondThinking,
            $firstToolCall,
        );

        $this->assertSame([$firstToolCall, $secondToolCall, $firstToolCall], $message->getToolCalls());
        $this->assertSame([$firstThinking, $secondThinking], $message->getThinking());
        $this->assertSame('Answer.', $message->asText());
    }

    public function testTypedContentWithoutMatchingParts()
    {
        $message = new AssistantMessage(new Text('Answer.'));

        $this->assertSame([], $message->getToolCalls());
        $this->assertSame([], $message->getThinking());
        $this->assertSame([], (new AssistantMessage())->getToolCalls());
        $this->assertSame([], (new AssistantMessage())->getThinking());
    }

    public function testGetContentReturnsAllParts()
    {
        $thinking = new Thinking('reasoning');
        $text = new Text('answer');
        $toolCall = new ToolCall('id', 'name');
        $message = new AssistantMessage($thinking, $text, $toolCall);

        $this->assertSame([$thinking, $text, $toolCall], $message->getContent());
    }

    public function testAsTextConcatenatesMultipleTextParts()
    {
        $message = new AssistantMessage(new Text('Hello, '), new Text('world!'));

        $this->assertSame('Hello, world!', $message->asText());
    }

    public function testMessageHasUid()
    {
        $message = new AssistantMessage(new Text('foo'));

        $this->assertInstanceOf(UuidV7::class, $message->getId());
    }

    public function testDifferentMessagesHaveDifferentUids()
    {
        $message1 = new AssistantMessage(new Text('foo'));
        $message2 = new AssistantMessage(new Text('bar'));

        $this->assertNotSame($message1->getId()->toRfc4122(), $message2->getId()->toRfc4122());
        $this->assertIsUuidV7($message1->getId()->toRfc4122());
        $this->assertIsUuidV7($message2->getId()->toRfc4122());
    }

    public function testSameMessagesHaveDifferentUids()
    {
        $message1 = new AssistantMessage(new Text('foo'));
        $message2 = new AssistantMessage(new Text('foo'));

        $this->assertNotSame($message1->getId()->toRfc4122(), $message2->getId()->toRfc4122());
        $this->assertIsUuidV7($message1->getId()->toRfc4122());
        $this->assertIsUuidV7($message2->getId()->toRfc4122());
    }

    public function testMessageIdImplementsRequiredInterfaces()
    {
        $message = new AssistantMessage(new Text('test'));

        $this->assertInstanceOf(AbstractUid::class, $message->getId());
        $this->assertInstanceOf(TimeBasedUidInterface::class, $message->getId());
        $this->assertInstanceOf(UuidV7::class, $message->getId());
    }

    public function testWithToolCallsReplacesTheToolCallsByPosition()
    {
        $message = new AssistantMessage(new Text('Checking'), new ToolCall('', 'clock'), new ToolCall('', 'delete'));
        $message->getMetadata()->add('key', 'value');

        $decided = $message->withToolCalls(new ToolCall('', 'clock'), (new ToolCall('', 'delete'))->reject());

        $this->assertTrue($decided->getId()->equals($message->getId()));
        $this->assertSame('value', $decided->getMetadata()->get('key'));
        $this->assertSame('Checking', $decided->asText());
        $this->assertSame(['clock', 'delete'], \array_map(static fn (ToolCall $toolCall): string => $toolCall->getName(), $decided->getToolCalls()));
        $this->assertTrue($decided->getToolCalls()[1]->isRejected());
        $this->assertFalse($message->getToolCalls()[1]->isRejected());
    }

    public function testWithToolRoundKeepsTheMessage()
    {
        $message = new AssistantMessage(new Text('Checking'), new ToolCall('id1', 'clock'));
        $message->getMetadata()->add('key', 'value');

        $numbered = $message->withToolRound(2);

        $this->assertSame(2, $numbered->getToolRound());
        $this->assertNull($message->getToolRound());
        $this->assertTrue($numbered->getId()->equals($message->getId()));
        $this->assertSame('value', $numbered->getMetadata()->get('key'));
        $this->assertSame(2, $numbered->withToolCalls((new ToolCall('id1', 'clock'))->suspend())->getToolRound());

        $numbered->getMetadata()->add('other', 'value');
        $this->assertFalse($message->getMetadata()->has('other'));
    }

    public function testWithToolRoundRejectsARoundBelowOne()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The tool round must be at least 1, 0 given.');

        /* @phpstan-ignore argument.type */
        (new AssistantMessage(new ToolCall('id1', 'clock')))->withToolRound(0);
    }

    public function testWithToolCallsRejectsADifferentNumberOfToolCalls()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The message has 2 tool calls, 1 given.');

        (new AssistantMessage(new ToolCall('id1', 'clock'), new ToolCall('id2', 'delete')))->withToolCalls(new ToolCall('id1', 'clock'));
    }
}
