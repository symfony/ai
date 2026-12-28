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
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallRound;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class ToolCallRequestedTest extends TestCase
{
    public function testAccessors()
    {
        $toolCall = new ToolCall('id1', 'tool1');
        $tool = new Tool(new ExecutionReference(self::class, '__invoke'), 'tool1', 'A test tool');
        $round = new ToolCallRound(new AssistantMessage($toolCall));
        $messages = new MessageBag();
        $event = new ToolCallRequested($toolCall, ['tool1' => $tool], $round, $messages, 'assistant');

        $this->assertSame($toolCall, $event->getToolCall());
        $this->assertSame($tool, $event->getDefinition());
        $this->assertSame(['tool1' => $tool], $event->getDefinitions());
        $this->assertSame($round, $event->getRound());
        $this->assertSame($messages, $event->getMessages());
        $this->assertSame('assistant', $event->getAgentName());
    }

    public function testDefinitionOfAnUnregisteredToolIsNull()
    {
        $event = $this->event(new ToolCall('id1', 'tool1'));

        $this->assertNull($event->getDefinition());
        $this->assertNull($event->getAgentName());
    }

    public function testSuspend()
    {
        $event = $this->event(new ToolCall('id1', 'tool1'));

        $event->suspend('Needs approval.');

        $this->assertSame(ToolCallState::Suspended, $event->getToolCall()->getState());
        $this->assertSame('Needs approval.', $event->getToolCall()->getReason());
    }

    public function testReject()
    {
        $event = $this->event(new ToolCall('id1', 'tool1'));

        $event->reject('Not allowed.');

        $this->assertSame(ToolCallState::Rejected, $event->getToolCall()->getState());
        $this->assertSame('Not allowed.', $event->getToolCall()->getReason());
    }

    public function testRoundHoldsTheDecidedToolCall()
    {
        $toolCall = new ToolCall('id2', 'tool1');
        $other = new ToolCall('id1', 'tool1');
        $event = new ToolCallRequested($toolCall, [], new ToolCallRound(new AssistantMessage($other, $toolCall)), new MessageBag());

        $event->suspend('Needs approval.');
        $this->assertSame([$other, $event->getToolCall()], $event->getRound()->getToolCalls());

        $event->reject('Not allowed.');
        $this->assertSame([$other, $event->getToolCall()], $event->getRound()->getToolCalls());
    }

    public function testRoundHoldsTheRejectedToolCallWithoutId()
    {
        $toolCall = new ToolCall('', 'tool1');
        $other = new ToolCall('', 'tool1');
        $event = new ToolCallRequested($toolCall, [], new ToolCallRound(new AssistantMessage($other, $toolCall)), new MessageBag());

        $event->reject('Not allowed.');

        $this->assertSame([$other, $event->getToolCall()], $event->getRound()->getToolCalls());
    }

    public function testRejectionWinsOverSuspension()
    {
        $event = $this->event(new ToolCall('id1', 'tool1'));

        $event->suspend('Needs approval.');
        $event->reject('Not allowed.');
        $event->suspend('Needs approval.');

        $this->assertSame(ToolCallState::Rejected, $event->getToolCall()->getState());
        $this->assertSame('Not allowed.', $event->getToolCall()->getReason());
    }

    private function event(ToolCall $toolCall): ToolCallRequested
    {
        return new ToolCallRequested($toolCall, [], new ToolCallRound(new AssistantMessage($toolCall)), new MessageBag());
    }
}
