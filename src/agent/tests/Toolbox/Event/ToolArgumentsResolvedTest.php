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
use Symfony\AI\Agent\Toolbox\Event\ToolArgumentsResolved;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class ToolArgumentsResolvedTest extends TestCase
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
        $event = new ToolArgumentsResolved($this->toolCall, $this, $this->tool, []);

        $this->assertSame($this->toolCall, $event->getToolCall());
        $this->assertSame($this, $event->getTool());
    }

    public function testGetDefinition()
    {
        $event = new ToolArgumentsResolved($this->toolCall, $this, $this->tool, []);

        $this->assertSame($this->tool, $event->getDefinition());
    }

    public function testGetArguments()
    {
        $event = new ToolArgumentsResolved($this->toolCall, $this, $this->tool, ['arg1' => 'value1', 'arg2' => 22]);

        $this->assertEqualsCanonicalizing(['arg1' => 'value1', 'arg2' => 22], $event->getArguments());
    }
}
