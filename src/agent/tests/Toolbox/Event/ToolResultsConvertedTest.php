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
use Symfony\AI\Platform\Result\ToolCall;

final class ToolResultsConvertedTest extends TestCase
{
    public function testContentsAreReadAndReplacedByToolResult()
    {
        $weatherResult = new ToolResult(new ToolCall('id1', 'weather'), 'Sunny');
        $newsResult = new ToolResult(new ToolCall('id2', 'news'), ['headline' => 'Hello']);
        $event = new ToolResultsConverted([$weatherResult, $newsResult], ['Sunny', '{"headline":"Hello"}']);

        $event->setContent($newsResult, 'Redacted');

        $this->assertSame([$weatherResult, $newsResult], $event->getToolResults());
        $this->assertSame('Sunny', $event->getContent($weatherResult));
        $this->assertSame('Redacted', $event->getContent($newsResult));
        $this->assertSame(['Sunny', 'Redacted'], $event->getContents());
    }

    public function testResultsOfToolCallsWithoutIdAreToldApart()
    {
        $first = new ToolResult(new ToolCall('', 'weather'), 'Sunny');
        $second = new ToolResult(new ToolCall('', 'news'), 'Hello');
        $event = new ToolResultsConverted([$first, $second], ['Sunny', 'Hello']);

        $event->setContent($second, 'Redacted');

        $this->assertSame(['Sunny', 'Redacted'], $event->getContents());
    }

    public function testResultsAndContentsArePairedByPositionWhateverTheirKeys()
    {
        $weatherResult = new ToolResult(new ToolCall('id1', 'weather'), 'Sunny');
        $newsResult = new ToolResult(new ToolCall('id2', 'news'), 'Hello');
        $event = new ToolResultsConverted([1 => $weatherResult, 0 => $newsResult], ['Sunny', 'Hello']);

        $this->assertSame([$weatherResult, $newsResult], $event->getToolResults());
        $this->assertSame('Sunny', $event->getContent($weatherResult));
        $this->assertSame('Hello', $event->getContent($newsResult));
    }

    public function testUnknownToolResultIsRejected()
    {
        $toolCall = new ToolCall('id1', 'weather');
        $event = new ToolResultsConverted([new ToolResult($toolCall, 'Sunny')], ['Sunny']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The round has no such result of tool "weather".');

        $event->getContent(new ToolResult($toolCall, 'Sunny'));
    }

    public function testOneContentPerToolResultIsRequired()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected one content per tool result, got 2 contents for 1 tool results.');

        new ToolResultsConverted([new ToolResult(new ToolCall('id1', 'weather'), 'Sunny')], ['Sunny', 'Rainy']);
    }
}
