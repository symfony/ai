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
use Symfony\AI\Agent\Toolbox\ToolExecution;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;

final class ToolExecutionTest extends TestCase
{
    public function testItExecutesItsToolCall()
    {
        $toolCall = new ToolCall('id1', 'tool1');
        $execution = new ToolExecution($toolCall, static fn (ToolCall $toolCall): ToolResult => new ToolResult($toolCall, 'Done'));

        $this->assertSame($toolCall, $execution->getToolCall());

        $result = $execution->execute();

        $this->assertSame($toolCall, $result->getToolCall());
        $this->assertSame('Done', $result->getResult());
    }
}
