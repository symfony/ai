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
use Symfony\AI\Agent\Toolbox\Event\ToolExecutionSucceeded;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class ToolExecutionSucceededTest extends TestCase
{
    private ToolCall $toolCall;
    private Tool $tool;

    protected function setUp(): void
    {
        $this->toolCall = new ToolCall('call_123', 'my_tool', ['arg' => 'value']);
        $this->tool = new Tool(new ExecutionReference(self::class, '__invoke'), 'my_tool', 'A test tool');
    }

    public function testGetToolCallAndTool()
    {
        $event = new ToolExecutionSucceeded($this->toolCall, $this, $this->tool, [], new ToolResult($this->toolCall, 'Result here!'));

        $this->assertSame($this->toolCall, $event->getToolCall());
        $this->assertSame($this, $event->getTool());
    }

    public function testGetDefinition()
    {
        $event = new ToolExecutionSucceeded($this->toolCall, $this, $this->tool, [], new ToolResult($this->toolCall, 'Result here!'));

        $this->assertSame($this->tool, $event->getDefinition());
    }

    public function testGetArguments()
    {
        $event = new ToolExecutionSucceeded($this->toolCall, $this, $this->tool, ['arg1' => 'value1', 'arg2' => 22], new ToolResult($this->toolCall, 'Result here!'));

        $this->assertEqualsCanonicalizing(['arg1' => 'value1', 'arg2' => 22], $event->getArguments());
    }

    public function testGetResult()
    {
        $event = new ToolExecutionSucceeded($this->toolCall, $this, $this->tool, [], new ToolResult($this->toolCall, 'Result here!'));

        $this->assertInstanceOf(ToolResult::class, $event->getResult());
        $this->assertSame('Result here!', $event->getResult()->getResult());
    }
}
