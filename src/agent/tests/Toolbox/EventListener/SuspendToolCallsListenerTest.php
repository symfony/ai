<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\Toolbox\EventListener;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\Approval\ApprovalPolicy;
use Symfony\AI\Agent\Toolbox\Approval\ApprovalPolicyInterface;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\EventListener\SuspendToolCallsListener;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallRound;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class SuspendToolCallsListenerTest extends TestCase
{
    public function testCallsOfToolsThatAreNotReadOnlyAreSuspendedByDefault()
    {
        $listener = new SuspendToolCallsListener();

        $this->assertSame(ToolCallState::Requested, $this->decide($listener, 'read_file')->getState());
        $this->assertSame(ToolCallState::Suspended, $this->decide($listener, 'unknown')->getState());

        $suspended = $this->decide($listener, 'delete_file');
        $this->assertSame(ToolCallState::Suspended, $suspended->getState());
        $this->assertSame('The tool call needs approval.', $suspended->getReason());
    }

    public function testOnlyCallsOfTheGivenToolsAreSuspended()
    {
        $listener = new SuspendToolCallsListener(new ApprovalPolicy([], ['read_file']), null, null, 'Ask the user first.');

        $this->assertSame(ToolCallState::Requested, $this->decide($listener, 'delete_file')->getState());
        $this->assertSame(ToolCallState::Requested, $this->decide($listener, 'unknown')->getState());

        $suspended = $this->decide($listener, 'read_file');
        $this->assertSame(ToolCallState::Suspended, $suspended->getState());
        $this->assertSame('Ask the user first.', $suspended->getReason());
    }

    public function testPolicyDecidesByTheArgumentsOfTheCall()
    {
        $listener = new SuspendToolCallsListener(new class implements ApprovalPolicyInterface {
            public function needsApproval(ToolCall $toolCall, ?Tool $tool): bool
            {
                return 100 < $toolCall->getArguments()['amount'];
            }
        });
        $small = $this->event(new ToolCall('id1', 'refund', ['amount' => 50]));
        $large = $this->event(new ToolCall('id2', 'refund', ['amount' => 500]));

        $listener($small);
        $listener($large);

        $this->assertSame(ToolCallState::Requested, $small->getToolCall()->getState());
        $this->assertSame(ToolCallState::Suspended, $large->getToolCall()->getState());
    }

    public function testCallsOfOtherAgentsAreLeftAlone()
    {
        $listener = new SuspendToolCallsListener(new ApprovalPolicy([], ['delete_file']), 'assistant');

        $this->assertSame(ToolCallState::Requested, $this->decide($listener, 'delete_file', 'other')->getState());
        $this->assertSame(ToolCallState::Suspended, $this->decide($listener, 'delete_file', 'assistant')->getState());
    }

    public function testCallWithoutIdIsRejectedInsteadOfSuspended()
    {
        $event = $this->event(new ToolCall('', 'delete_file'));

        (new SuspendToolCallsListener())($event);

        $this->assertSame(ToolCallState::Rejected, $event->getToolCall()->getState());
        $this->assertSame('The tool call needs approval, but has no id to approve it by.', $event->getToolCall()->getReason());
    }

    public function testToolNamesNoRegisteredToolHasAreLoggedOnce()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'The tool "{tool}" requires approval, but no registered tool has that name, so no call gets suspended for it.',
            ['tool' => 'delete_fil', 'agent' => 'assistant'],
        );

        $listener = new SuspendToolCallsListener(new ApprovalPolicy([], ['delete_fil', 'read_file']), null, $logger);
        $this->decide($listener, 'read_file', 'assistant');
        $this->decide($listener, 'delete_file', 'assistant');
    }

    public function testExceptedToolNamesNoRegisteredToolHasAreLoggedOnce()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'The tool "{tool}" is excepted from approval, but no registered tool has that name.',
            ['tool' => 'delete_fil', 'agent' => 'assistant'],
        );

        $listener = new SuspendToolCallsListener(new ApprovalPolicy([], [], ['delete_fil', 'read_file']), null, $logger);
        $this->decide($listener, 'read_file', 'assistant');
        $this->decide($listener, 'delete_file', 'assistant');
    }

    private function decide(SuspendToolCallsListener $listener, string $toolName, ?string $agentName = null): ToolCall
    {
        $event = $this->event(new ToolCall('id1', $toolName), $agentName);
        $listener($event);

        return $event->getToolCall();
    }

    private function event(ToolCall $toolCall, ?string $agentName = null): ToolCallRequested
    {
        $readOnly = new Tool(new ExecutionReference('Files', 'read'), 'read_file', 'Reads a file', null, [], [Effect::ReadOnly]);
        $destructive = new Tool(new ExecutionReference('Files', 'delete'), 'delete_file', 'Deletes a file', null, [], [Effect::Destructive]);

        return new ToolCallRequested(
            $toolCall,
            ['read_file' => $readOnly, 'delete_file' => $destructive],
            new ToolCallRound(new AssistantMessage($toolCall)),
            new MessageBag(),
            $agentName,
        );
    }
}
