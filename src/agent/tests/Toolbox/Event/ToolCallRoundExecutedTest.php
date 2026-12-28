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
use Symfony\AI\Agent\Exception\LogicException;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRoundExecuted;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\ToolCallRound;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;

final class ToolCallRoundExecutedTest extends TestCase
{
    public function testGetToolResults()
    {
        $toolResults = [
            new ToolResult(new ToolCall('tool1', 'foo'), 'result1'),
            new ToolResult(new ToolCall('tool2', 'bar'), 'result2'),
        ];

        $event = new ToolCallRoundExecuted($toolResults, $this->round());

        $this->assertSame($toolResults, $event->getToolResults());
    }

    public function testNoResultInitially()
    {
        $event = new ToolCallRoundExecuted([], $this->round());

        $this->assertFalse($event->hasResult());
    }

    public function testSetAndGetResult()
    {
        $event = new ToolCallRoundExecuted([], $this->round());
        $result = new TextResult('The quick brown fox jumps over the lazy dog');

        $event->setResult($result);

        $this->assertTrue($event->hasResult());
        $this->assertSame($result, $event->getResult());
    }

    public function testPendingToolCallsAreKept()
    {
        $pending = (new ToolCall('id1', 'tool1'))->suspend();

        $this->assertSame([], (new ToolCallRoundExecuted([], $this->round()))->getPendingToolCalls());
        $this->assertSame([$pending], (new ToolCallRoundExecuted([], $this->round(), [$pending]))->getPendingToolCalls());
    }

    public function testResultCannotBeReplacedWhileToolCallsAreSuspended()
    {
        $event = new ToolCallRoundExecuted([], $this->round(), [(new ToolCall('id1', 'tool1'))->suspend()]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The result of a round cannot be replaced while tool calls of it are suspended.');

        $event->setResult(new TextResult('Done'));
    }

    public function testRoundAndAgentNameAreKept()
    {
        $round = $this->round();
        $event = new ToolCallRoundExecuted([], $round, [], 'assistant');

        $this->assertSame($round, $event->getRound());
        $this->assertSame('assistant', $event->getAgentName());
        $this->assertNull((new ToolCallRoundExecuted([], $round))->getAgentName());
    }

    private function round(): ToolCallRound
    {
        return new ToolCallRound(new AssistantMessage(new ToolCall('id1', 'tool1')));
    }
}
