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
use Symfony\AI\Agent\Execution\CancellationInterface;
use Symfony\AI\Agent\Tests\Fixtures\Tool\ToolError;
use Symfony\AI\Agent\Tests\Fixtures\Tool\ToolNoParams;
use Symfony\AI\Agent\Tests\Fixtures\Tool\ToolRequiredParams;
use Symfony\AI\Agent\Tests\Fixtures\Tool\ToolWithBackedEnums;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionException;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;
use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Agent\Toolbox\FaultTolerantToolbox;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolFactory\MemoryToolFactory;
use Symfony\AI\Agent\Toolbox\ToolFactory\ReflectionToolFactory;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class FaultTolerantToolboxTest extends TestCase
{
    public function testFaultyToolExecution()
    {
        $faultyToolbox = $this->createFaultyToolbox(
            static fn (ToolCall $toolCall) => ToolExecutionException::executionFailed($toolCall, new \Exception('error'))
        );

        $faultTolerantToolbox = new FaultTolerantToolbox($faultyToolbox);
        $expected = 'An error occurred while executing tool "tool_foo".';

        $toolCall = new ToolCall('987654321', 'tool_foo');
        $actual = $faultTolerantToolbox->execute($toolCall);

        $this->assertTrue($actual->isError());
        $this->assertSame($expected, $actual->getResult());
        $this->assertSame($toolCall, $actual->getToolCall());
    }

    public function testFaultyToolCall()
    {
        $faultyToolbox = $this->createFaultyToolbox(
            static fn (ToolCall $toolCall) => ToolNotFoundException::notFoundForToolCall($toolCall)
        );

        $faultTolerantToolbox = new FaultTolerantToolbox($faultyToolbox);
        $expected = 'Tool "tool_xyz" was not found, please use one of these: tool_no_params, tool_required_params';

        $toolCall = new ToolCall('123456789', 'tool_xyz');
        $actual = $faultTolerantToolbox->execute($toolCall);

        $this->assertTrue($actual->isError());
        $this->assertSame($expected, $actual->getResult());
        $this->assertSame($toolCall, $actual->getToolCall());
    }

    public function testCustomToolExecutionException()
    {
        $faultyToolbox = $this->createFaultyToolbox(
            static fn () => new class extends \RuntimeException implements ToolExecutionExceptionInterface {
                /**
                 * @return array<string, string>
                 */
                public function getToolCallResult(): array
                {
                    return ['error' => 'custom'];
                }
            },
        );

        $faultTolerantToolbox = new FaultTolerantToolbox($faultyToolbox);
        $expected = ['error' => 'custom'];

        $toolCall = new ToolCall('123456789', 'tool_xyz');
        $actual = $faultTolerantToolbox->execute($toolCall);

        $this->assertTrue($actual->isError());
        $this->assertSame($expected, $actual->getResult());
        $this->assertSame($toolCall, $actual->getToolCall());
    }

    public function testTheModelGetsTheMessageOfAToolErrorException()
    {
        $toolbox = new FaultTolerantToolbox(new Toolbox([new ToolError()], new ReflectionToolFactory()));

        $toolCall = new ToolCall('call_1234', 'tool_error', ['id' => '42']);
        $result = $toolbox->execute($toolCall);

        $this->assertSame('There is no order "42".', $result->getResult());
        $this->assertSame($toolCall, $result->getToolCall());
    }

    public function testAbsentTool()
    {
        $absentTool = new Tool(new ExecutionReference(\stdClass::class, 'someMethod'), 'absent_tool', 'A tool that is not in the toolbox');
        $toolbox = new FaultTolerantToolbox(new Toolbox([new ToolRequiredParams()], new ReflectionToolFactory()));

        $toolCall = new ToolCall('call_1234', 'absent_tool');
        $result = $toolbox->execute($toolCall);

        $this->assertSame(
            'Tool "absent_tool" was not found, please use one of these: tool_required_params',
            $result->getResult()
        );

        $this->assertSame($toolCall, $result->getToolCall());
    }

    public function testMissingMandatoryParameterIsSurfacedToTheLlm()
    {
        $faultTolerantToolbox = new FaultTolerantToolbox(new Toolbox([new ToolRequiredParams()]));

        $toolCall = new ToolCall('123456789', 'tool_required_params', ['text' => 'Hello']);
        $actual = $faultTolerantToolbox->execute($toolCall);

        $this->assertSame('Parameter "number" is mandatory for tool "tool_required_params".', $actual->getResult());
    }

    public function testUndeserializableArgumentIsSurfacedToTheLlm()
    {
        $toolFactory = (new MemoryToolFactory())
            ->addTool(ToolWithBackedEnums::class, 'tool_with_backed_enums', 'A tool with backed enum parameters');
        $faultTolerantToolbox = new FaultTolerantToolbox(new Toolbox([new ToolWithBackedEnums()], $toolFactory));

        $toolCall = new ToolCall('123456789', 'tool_with_backed_enums', [
            'searchTerms' => ['symfony'],
            'mode' => 'not_a_mode',
            'priority' => 'high',
        ]);
        $actual = $faultTolerantToolbox->execute($toolCall);

        $this->assertIsString($actual->getResult());
        $this->assertStringStartsWith('Invalid value for parameter "mode" of tool "tool_with_backed_enums":', $actual->getResult());
    }

    private function createFaultyToolbox(\Closure $exceptionFactory): ToolboxInterface
    {
        return new class($exceptionFactory) implements ToolboxInterface {
            public function __construct(private readonly \Closure $exceptionFactory)
            {
            }

            /**
             * @return Tool[]
             */
            public function getTools(): array
            {
                return [
                    new Tool(new ExecutionReference(ToolNoParams::class), 'tool_no_params', 'A tool without parameters', null),
                    new Tool(new ExecutionReference(ToolRequiredParams::class, 'bar'), 'tool_required_params', 'A tool with required parameters', null),
                ];
            }

            public function execute(ToolCall $toolCall, ?CancellationInterface $cancellation = null): ToolResult
            {
                throw ($this->exceptionFactory)($toolCall);
            }
        };
    }
}
