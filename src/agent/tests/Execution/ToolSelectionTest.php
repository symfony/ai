<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\Execution;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Execution\ToolSelection;
use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class ToolSelectionTest extends TestCase
{
    public function testAllToolsAreExposedAndAllowedByDefault()
    {
        $tools = [$this->tool('tool1'), $this->tool('tool2')];
        $selection = ToolSelection::fromOptions(['temperature' => 0.5], $this->toolbox($tools));

        $this->assertSame(['temperature' => 0.5, 'tools' => $tools], $selection->getOptions());

        // unknown tools are up to the toolbox
        $selection->denyRestricted([new ToolCall('id1', 'unknown')]);
    }

    public function testToolNamesNarrowDownTheToolsAndKeepServerTools()
    {
        $tools = [$this->tool('tool1'), $this->tool('tool2')];
        $serverTool = ['type' => 'web_search'];
        $selection = ToolSelection::fromOptions(['tools' => ['tool2', $serverTool]], $this->toolbox($tools));

        $this->assertSame(['tools' => [$tools[1], $serverTool]], $selection->getOptions());

        $this->expectException(ToolNotFoundException::class);

        $selection->denyRestricted([new ToolCall('id1', 'tool2'), new ToolCall('id2', 'tool1')]);
    }

    public function testServerToolsAloneDoNotRestrictTheTools()
    {
        $tools = [$this->tool('tool1')];
        $serverTool = ['type' => 'web_search'];
        $selection = ToolSelection::fromOptions(['tools' => [$serverTool]], $this->toolbox($tools));

        $this->assertSame(['tools' => [$tools[0], $serverTool]], $selection->getOptions());

        $selection->denyRestricted([new ToolCall('id1', 'tool1')]);
    }

    public function testAnEmptyOptionAllowsNoTool()
    {
        $selection = ToolSelection::fromOptions(['tools' => []], $this->toolbox([$this->tool('tool1')]));

        $this->assertSame(['tools' => []], $selection->getOptions());

        $this->expectException(ToolNotFoundException::class);

        $selection->denyRestricted([new ToolCall('id1', 'tool1')]);
    }

    public function testOptionsAreKeptWithoutToolbox()
    {
        $selection = ToolSelection::fromOptions(['tools' => ['tool1']], null);

        $this->assertSame(['tools' => ['tool1']], $selection->getOptions());

        $selection->denyRestricted([new ToolCall('id1', 'tool2')]);
    }

    public function testAnEmptyToolboxLeavesOptionsUntouchedWithoutToolNames()
    {
        $serverTool = ['type' => 'web_search'];

        $this->assertSame(['temperature' => 0.5], ToolSelection::fromOptions(['temperature' => 0.5], $this->toolbox([]))->getOptions());
        $this->assertSame(['tools' => [$serverTool]], ToolSelection::fromOptions(['tools' => [$serverTool]], $this->toolbox([]))->getOptions());
    }

    public function testAnEmptyToolboxStripsToolNamesAndKeepsServerTools()
    {
        $serverTool = ['type' => 'web_search'];

        $this->assertSame(['tools' => [$serverTool]], ToolSelection::fromOptions(['tools' => ['tool1', $serverTool]], $this->toolbox([]))->getOptions());
        $this->assertSame(['tools' => []], ToolSelection::fromOptions(['tools' => ['tool1']], $this->toolbox([]))->getOptions());
    }

    /**
     * @param list<Tool> $tools
     */
    private function toolbox(array $tools): ToolboxInterface
    {
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn($tools);

        return $toolbox;
    }

    private function tool(string $name): Tool
    {
        return new Tool(new ExecutionReference('Tool'), $name, 'A tool');
    }
}
