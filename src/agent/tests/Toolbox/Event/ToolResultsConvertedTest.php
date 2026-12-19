<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\Toolbox\Event;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Agent\Toolbox\Event\ToolResultsConverted;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;

final class ToolResultsConvertedTest extends TestCase
{
    public function testContentsAreReadAndReplacedByToolCall()
    {
        $weather = new ToolCall('id1', 'weather');
        $news = new ToolCall('id2', 'news');
        $newsResult = new ToolResult($news, ['headline' => 'Hello']);
        $messages = new MessageBag(Message::ofUser('Hello'));
        $event = new ToolResultsConverted([$weather, $news], [new ToolResult($weather, 'Sunny'), $newsResult], ['Sunny', '{"headline":"Hello"}'], $messages);

        $event->setContent(new ToolCall('id2', 'news'), 'Redacted');

        $this->assertSame([$weather, $news], $event->getToolCalls());
        $this->assertSame($newsResult, $event->getToolResult($news));
        $this->assertSame('Sunny', $event->getContent($weather));
        $this->assertSame('Redacted', $event->getContent($news));
        $this->assertSame(['Sunny', 'Redacted'], $event->getContents());
        $this->assertSame($messages, $event->getMessages());
    }

    public function testToolCallsWithoutIdAreToldApartByIdentity()
    {
        $first = new ToolCall('', 'weather');
        $second = new ToolCall('', 'news');
        $event = new ToolResultsConverted([$first, $second], [new ToolResult($first, 'Sunny'), new ToolResult($second, 'Hello')], ['Sunny', 'Hello'], new MessageBag());

        $event->setContent($second, 'Redacted');

        $this->assertSame(['Sunny', 'Redacted'], $event->getContents());
    }

    public function testUnknownToolCallIsRejected()
    {
        $toolCall = new ToolCall('id1', 'weather');
        $event = new ToolResultsConverted([$toolCall], [new ToolResult($toolCall, 'Sunny')], ['Sunny'], new MessageBag());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The round has no call of tool "news" with id "id2".');

        $event->getContent(new ToolCall('id2', 'news'));
    }
}
