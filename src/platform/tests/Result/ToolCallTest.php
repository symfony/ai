<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Result;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\LogicException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;

final class ToolCallTest extends TestCase
{
    public function testToolCall()
    {
        $toolCall = new ToolCall('id', 'name', ['foo' => 'bar']);
        $this->assertSame('id', $toolCall->getId());
        $this->assertSame('name', $toolCall->getName());
        $this->assertSame(['foo' => 'bar'], $toolCall->getArguments());
    }

    public function testGetId()
    {
        $toolCall = new ToolCall('test-id', 'function-name');
        $this->assertSame('test-id', $toolCall->getId());
    }

    public function testGetName()
    {
        $toolCall = new ToolCall('id', 'test-function');
        $this->assertSame('test-function', $toolCall->getName());
    }

    public function testGetArguments()
    {
        $arguments = ['param1' => 'value1', 'param2' => 42];
        $toolCall = new ToolCall('id', 'name', $arguments);
        $this->assertSame($arguments, $toolCall->getArguments());
    }

    public function testGetArgumentsReturnsEmptyArrayByDefault()
    {
        $toolCall = new ToolCall('id', 'name');
        $this->assertSame([], $toolCall->getArguments());
    }

    public function testToolCallIsRequestedByDefault()
    {
        $toolCall = new ToolCall('id', 'name');

        $this->assertSame(ToolCallState::Requested, $toolCall->getState());
        $this->assertFalse($toolCall->isSuspended());
        $this->assertNull($toolCall->getReason());
    }

    public function testSuspendReturnsASuspendedCopy()
    {
        $toolCall = new ToolCall('id', 'name', ['path' => 'notes.txt'], 'signature');
        $suspended = $toolCall->suspend('Needs approval.');

        $this->assertFalse($toolCall->isSuspended());
        $this->assertTrue($suspended->isSuspended());
        $this->assertSame(ToolCallState::Suspended, $suspended->getState());
        $this->assertSame('Needs approval.', $suspended->getReason());
        $this->assertSame('id', $suspended->getId());
        $this->assertSame('name', $suspended->getName());
        $this->assertSame(['path' => 'notes.txt'], $suspended->getArguments());
        $this->assertSame('signature', $suspended->getSignature());
    }

    public function testApproveReturnsAnApprovedCopyOfASuspendedToolCall()
    {
        $suspended = (new ToolCall('id', 'name', ['path' => 'notes.txt'], 'signature'))->suspend('Needs approval.');

        $approved = $suspended->approve();
        $this->assertSame(ToolCallState::Approved, $approved->getState());
        $this->assertNull($approved->getReason());
        $this->assertSame(['path' => 'notes.txt'], $approved->getArguments());
        $this->assertSame('signature', $approved->getSignature());

        $this->assertSame(['path' => 'archive/notes.txt'], $suspended->approve(['path' => 'archive/notes.txt'])->getArguments());
    }

    public function testRejectReturnsARejectedCopyOfARequestedOrSuspendedToolCall()
    {
        $requested = new ToolCall('id', 'name');

        $this->assertSame(ToolCallState::Rejected, $requested->reject('Not allowed.')->getState());
        $this->assertSame('Not allowed.', $requested->reject('Not allowed.')->getReason());
        $this->assertSame(ToolCallState::Rejected, $requested->suspend()->reject()->getState());
    }

    public function testFulfillReturnsAFulfilledCopyOfASuspendedToolCall()
    {
        $fulfilled = (new ToolCall('id', 'name', ['harbor' => 'Sauzon'], 'signature'))->suspend('Needs a mooring.')->fulfill('Reserved mooring B4.');

        $this->assertSame(ToolCallState::Fulfilled, $fulfilled->getState());
        $this->assertSame('Reserved mooring B4.', $fulfilled->getContent());
        $this->assertNull($fulfilled->getReason());
        $this->assertSame(['harbor' => 'Sauzon'], $fulfilled->getArguments());
        $this->assertSame('signature', $fulfilled->getSignature());
    }

    public function testOnlyASuspendedToolCallCanBeFulfilled()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Only a suspended or started tool call can be fulfilled, the tool call "name" with id "id" is "requested".');

        (new ToolCall('id', 'name'))->fulfill('Reserved mooring B4.');
    }

    public function testOnlyARequestedToolCallCanBeSuspended()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Only a requested tool call can be suspended, the tool call "name" with id "id" is "suspended".');

        (new ToolCall('id', 'name'))->suspend()->suspend();
    }

    public function testOnlyASuspendedToolCallCanBeApproved()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Only a suspended tool call can be approved, the tool call "name" with id "id" is "requested".');

        (new ToolCall('id', 'name'))->approve();
    }

    public function testAnApprovedToolCallCannotBeRejected()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Only a requested, suspended or started tool call can be rejected, the tool call "name" with id "id" is "approved".');

        (new ToolCall('id', 'name'))->suspend()->approve()->reject();
    }

    public function testStateIsToldByItsChecks()
    {
        $toolCall = new ToolCall('id', 'name');

        $this->assertSame([false, false, false, false], [$toolCall->isSuspended(), $toolCall->isApproved(), $toolCall->isRejected(), $toolCall->isFulfilled()]);
        $this->assertTrue($toolCall->suspend()->isSuspended());
        $this->assertTrue($toolCall->suspend()->approve()->isApproved());
        $this->assertTrue($toolCall->reject()->isRejected());
        $this->assertTrue($toolCall->suspend()->fulfill('Done.')->isFulfilled());
    }

    public function testApprovalWithOtherArgumentsKeepsTheRequestedOnes()
    {
        $toolCall = new ToolCall('id', 'refund', ['order' => 'A1', 'amount' => 800]);

        $approved = $toolCall->suspend()->approve(['order' => 'A1', 'amount' => 400]);

        $this->assertSame(['order' => 'A1', 'amount' => 400], $approved->getArguments());
        $this->assertSame(['order' => 'A1', 'amount' => 800], $approved->getRequestedArguments());
        $this->assertSame(['order' => 'A1', 'amount' => 800], $approved->start()->reject()->getRequestedArguments());
        $this->assertSame(['order' => 'A1', 'amount' => 800], $toolCall->suspend()->approve()->getRequestedArguments());
    }

    public function testStartedToolCallCanOnlyBeAnswered()
    {
        $started = (new ToolCall('id', 'name'))->suspend()->approve()->start();

        $this->assertSame(ToolCallState::Started, $started->getState());
        $this->assertFalse($started->isApproved());
        $this->assertTrue($started->isStarted());
        $this->assertNotNull($started->getStartToken());
        $this->assertTrue($started->reject('It may have run.')->isRejected());
        $this->assertTrue($started->fulfill('Refunded.')->isFulfilled());
        $this->assertFalse($started->reject()->isStarted());
    }

    public function testStartedToolCallCannotBeStartedAgain()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Only an approved tool call can be started, the tool call "name" with id "id" is "started".');

        (new ToolCall('id', 'name'))->suspend()->approve()->start()->start();
    }

    public function testOnlyAnApprovedToolCallCanBeStarted()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Only an approved tool call can be started, the tool call "name" with id "id" is "suspended".');

        (new ToolCall('id', 'name'))->suspend()->start();
    }

    public function testToolCallWithoutIdCannotBeSuspended()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The call of tool "name" has no id, so it cannot be suspended.');

        (new ToolCall('', 'name'))->suspend();
    }

    public function testDelegatedToolCallIsApprovedOnceTheSubagentHasEveryDecision()
    {
        $first = (new ToolCall('id1', 'delete'))->suspend();
        $second = (new ToolCall('id2', 'delete'))->suspend();
        $delegation = new MessageBag(new AssistantMessage($first, $second));

        $toolCall = (new ToolCall('id', 'janitor'))->delegate($delegation, 'Waits for a decision.');

        $this->assertTrue($toolCall->isSuspended());
        $this->assertSame($delegation, $toolCall->getDelegation());
        $this->assertSame('Waits for a decision.', $toolCall->getReason());

        $delegation = $delegation->withToolCall($first->approve());
        $toolCall = $toolCall->withDelegation($delegation);
        $this->assertTrue($toolCall->isSuspended());

        $delegation = $delegation->withToolCall($second->reject());
        $toolCall = $toolCall->withDelegation($delegation);
        $this->assertTrue($toolCall->isApproved());
        $this->assertNull($toolCall->getReason());

        $started = $toolCall->start();
        $this->assertSame($delegation, $started->getDelegation());

        $again = $started->delegate($delegation);
        $this->assertTrue($again->isSuspended());
        $this->assertFalse($again->isStarted());
    }

    public function testDelegatedToolCallCannotBeApprovedAsAWhole()
    {
        $toolCall = (new ToolCall('id', 'janitor'))->delegate(new MessageBag());

        $this->assertNull($toolCall->reject()->getDelegation());
        $this->assertNull($toolCall->fulfill('Done.')->getDelegation());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The tool call "janitor" with id "id" waits for a subagent, decide on the tool calls of its conversation with MessageBag::withDecidedToolCalls() instead.');

        $toolCall->approve();
    }

    public function testSuspendedToolCallCannotBeDelegated()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Only a requested or started tool call can be delegated, the tool call "name" with id "id" is "suspended".');

        (new ToolCall('id', 'name'))->suspend()->delegate(new MessageBag());
    }

    public function testToolCallWithoutIdCannotBeDelegated()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The call of tool "name" has no id, so it cannot be suspended.');

        (new ToolCall('', 'name'))->delegate(new MessageBag());
    }

    public function testDelegationOfAToolCallWithoutSubagentCannotBeReplaced()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The tool call "name" with id "id" does not wait for a subagent.');

        (new ToolCall('id', 'name'))->suspend()->withDelegation(new MessageBag());
    }
}
