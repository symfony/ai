<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\Toolbox;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Execution\CancellationInterface;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Agent\Toolbox\TraceableToolbox;
use Symfony\AI\Platform\CallerStack;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Stopwatch\Stopwatch;

final class TraceableToolboxTest extends TestCase
{
    public function testGetMap()
    {
        $metadata = new Tool(new ExecutionReference('Foo\Bar'), 'bar', 'description', null);
        $toolbox = $this->createToolbox(['tool' => $metadata]);
        $traceableToolbox = new TraceableToolbox($toolbox);

        $map = $traceableToolbox->getTools();

        $this->assertSame(['tool' => $metadata], $map);
    }

    public function testExecute()
    {
        $metadata = new Tool(new ExecutionReference('Foo\Bar'), 'bar', 'description', null);
        $toolbox = $this->createToolbox(['tool' => $metadata]);
        $traceableToolbox = new TraceableToolbox($toolbox);
        $toolCall = new ToolCall('foo', '__invoke');

        $result = $traceableToolbox->execute($toolCall);

        $this->assertSame('tool_result', $result->getResult());
        $this->assertCount(1, $traceableToolbox->getCalls());
        $this->assertSame($toolCall, $traceableToolbox->getCalls()[0]->getToolCall());
        $this->assertSame('tool_result', $traceableToolbox->getCalls()[0]->getResult());
    }

    public function testResetClearsCalls()
    {
        $toolbox = $this->createToolbox([]);
        $traceableToolbox = new TraceableToolbox($toolbox);

        $traceableToolbox->execute(new ToolCall('foo', '__invoke'));
        $this->assertCount(1, $traceableToolbox->getCalls());

        $traceableToolbox->reset();
        $this->assertCount(0, $traceableToolbox->getCalls());
    }

    public function testExecuteTracksTheToolCallInTheCallerStack()
    {
        $callerStack = new CallerStack();
        $callers = null;
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturnCallback(static function (ToolCall $toolCall) use ($callerStack, &$callers): ToolResult {
            $callers = $callerStack->getCallers();

            return new ToolResult($toolCall, 'tool_result');
        });
        $toolCall = new ToolCall('foo', 'my_tool');

        $result = (new TraceableToolbox($toolbox, null, $callerStack))->execute($toolCall);

        $this->assertSame('tool_result', $result->getResult());
        $this->assertSame([['tool_call' => $toolCall]], $callers);
        $this->assertSame([], $callerStack->getCallers());
    }

    public function testExecuteRecordsStopwatchEvent()
    {
        $stopwatch = new Stopwatch();
        $traceableToolbox = new TraceableToolbox($this->createToolbox([]), $stopwatch);

        $traceableToolbox->execute(new ToolCall('foo', 'my_tool'));

        $event = $stopwatch->getEvent('ai.toolbox.execute "my_tool"');
        $this->assertSame('ai', $event->getCategory());
        $this->assertFalse($event->isStarted());
        $this->assertCount(1, $event->getPeriods());
    }

    public function testExecuteRecordsFailure()
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willThrowException(new RuntimeException('Tool failed'));
        $stopwatch = new Stopwatch();
        $traceableToolbox = new TraceableToolbox($toolbox, $stopwatch);
        $toolCall = new ToolCall('foo', 'my_tool');

        try {
            $traceableToolbox->execute($toolCall);
            $this->fail('Expected tool execution to fail.');
        } catch (RuntimeException) {
        }

        $this->assertSame([], $traceableToolbox->getCalls());
        $this->assertSame([['tool_call' => $toolCall, 'class' => RuntimeException::class, 'message' => 'Tool failed']], $traceableToolbox->getFailures());

        $event = $stopwatch->getEvent('ai.toolbox.execute "my_tool"');
        $this->assertFalse($event->isStarted());
        $this->assertCount(1, $event->getPeriods());

        $traceableToolbox->reset();
        $this->assertSame([], $traceableToolbox->getFailures());
    }

    /**
     * @param Tool[] $tools
     */
    private function createToolbox(array $tools): ToolboxInterface
    {
        return new class($tools) implements ToolboxInterface {
            /**
             * @param Tool[] $tools
             */
            public function __construct(
                private readonly array $tools,
            ) {
            }

            public function getTools(): array
            {
                return $this->tools;
            }

            public function execute(ToolCall $toolCall, ?CancellationInterface $cancellation = null): ToolResult
            {
                return new ToolResult($toolCall, 'tool_result');
            }
        };
    }
}
