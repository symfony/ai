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
use Symfony\AI\Agent\Toolbox\Event\ToolCallsRequested;
use Symfony\AI\Agent\Toolbox\EventListener\SuspendToolCallsListener;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class SuspendToolCallsListenerTest extends TestCase
{
    public function testCallsOfToolsThatAreNotReadOnlyAreSuspendedByDefault()
    {
        $event = $this->event();

        (new SuspendToolCallsListener())($event);

        $this->assertSame([
            'read_file' => ToolCallState::Requested,
            'delete_file' => ToolCallState::Suspended,
            'unknown' => ToolCallState::Suspended,
        ], $this->states($event));
        $this->assertSame('The tool call needs approval.', $event->getToolCalls()[1]->getReason());
    }

    public function testOnlyCallsOfTheGivenToolsAreSuspended()
    {
        $event = $this->event();

        (new SuspendToolCallsListener(new ApprovalPolicy([], ['read_file']), null, null, 'Ask the user first.'))($event);

        $this->assertSame([
            'read_file' => ToolCallState::Suspended,
            'delete_file' => ToolCallState::Requested,
            'unknown' => ToolCallState::Requested,
        ], $this->states($event));
        $this->assertSame('Ask the user first.', $event->getToolCalls()[0]->getReason());
    }

    public function testPolicyDecidesByTheArgumentsOfTheCall()
    {
        $policy = new class implements ApprovalPolicyInterface {
            public function needsApproval(ToolCall $toolCall, ?Tool $tool): bool
            {
                return 100 < $toolCall->getArguments()['amount'];
            }
        };
        $event = new ToolCallsRequested([
            new ToolCall('id1', 'refund', ['amount' => 50]),
            new ToolCall('id2', 'refund', ['amount' => 500]),
        ], [], new MessageBag());

        (new SuspendToolCallsListener($policy))($event);

        $this->assertSame(ToolCallState::Requested, $event->getToolCalls()[0]->getState());
        $this->assertSame(ToolCallState::Suspended, $event->getToolCalls()[1]->getState());
    }

    public function testRoundsOfOtherAgentsAreLeftAlone()
    {
        $other = $this->event('other');
        $own = $this->event('assistant');

        $listener = new SuspendToolCallsListener(new ApprovalPolicy([], ['delete_file']), 'assistant');
        $listener($other);
        $listener($own);

        $this->assertSame(ToolCallState::Requested, $this->states($other)['delete_file']);
        $this->assertSame(ToolCallState::Suspended, $this->states($own)['delete_file']);
    }

    public function testCallWithoutIdIsRejectedInsteadOfSuspended()
    {
        $event = new ToolCallsRequested([new ToolCall('', 'delete_file')], [], new MessageBag());

        (new SuspendToolCallsListener())($event);

        $this->assertSame(ToolCallState::Rejected, $event->getToolCalls()[0]->getState());
        $this->assertSame('The tool call needs approval, but has no id to approve it by.', $event->getToolCalls()[0]->getReason());
    }

    public function testToolNamesNoRegisteredToolHasAreLoggedOnce()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'The tool "{tool}" requires approval, but no registered tool has that name, so no call gets suspended for it.',
            ['tool' => 'delete_fil', 'agent' => 'assistant'],
        );

        $listener = new SuspendToolCallsListener(new ApprovalPolicy([], ['delete_fil', 'read_file']), null, $logger);
        $listener($this->event('assistant'));
        $listener($this->event('assistant'));
    }

    public function testExceptedToolNamesNoRegisteredToolHasAreLoggedOnce()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'The tool "{tool}" is excepted from approval, but no registered tool has that name.',
            ['tool' => 'delete_fil', 'agent' => 'assistant'],
        );

        $listener = new SuspendToolCallsListener(new ApprovalPolicy([], [], ['delete_fil', 'read_file']), null, $logger);
        $listener($this->event('assistant'));
        $listener($this->event('assistant'));
    }

    private function event(?string $agentName = null): ToolCallsRequested
    {
        $readOnly = new Tool(new ExecutionReference('Files', 'read'), 'read_file', 'Reads a file', null, [], [Effect::ReadOnly]);
        $destructive = new Tool(new ExecutionReference('Files', 'delete'), 'delete_file', 'Deletes a file', null, [], [Effect::Destructive]);

        return new ToolCallsRequested(
            [new ToolCall('id1', 'read_file'), new ToolCall('id2', 'delete_file'), new ToolCall('id3', 'unknown')],
            ['read_file' => $readOnly, 'delete_file' => $destructive],
            new MessageBag(),
            $agentName,
        );
    }

    /**
     * @return array<string, ToolCallState> keyed by tool name
     */
    private function states(ToolCallsRequested $event): array
    {
        $states = [];
        foreach ($event->getToolCalls() as $toolCall) {
            $states[$toolCall->getName()] = $toolCall->getState();
        }

        return $states;
    }
}
