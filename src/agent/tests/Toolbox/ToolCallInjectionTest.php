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
use Symfony\AI\Agent\Tests\Fixtures\Tool\ToolCallAware;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolFactory\MemoryToolFactory;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\SomeStructure;

/**
 * @author Andrey Bolonin <andreybolonin1989@gmail.com>
 */
final class ToolCallInjectionTest extends TestCase
{
    public function testResolverSuppliesTheRealCallId()
    {
        $toolbox = new Toolbox([new ToolCallAware()]);
        foreach (['first', 'second'] as $id) {
            $result = $toolbox->execute(new ToolCall($id, 'call_aware', ['query' => $id, 'call' => 'spoofed']))->getResult();
            $this->assertSame(['query' => $id, 'id' => $id], $result);
        }
        $this->assertSame([
            'type' => 'object',
            'properties' => ['query' => ['type' => 'string']],
            'required' => ['query'],
            'additionalProperties' => false,
        ], $toolbox->getTools()[0]->getParameters());
    }

    public function testMemoryFactoryHidesTheToolCall()
    {
        $tool = new ToolCallAware();
        $factory = (new MemoryToolFactory())->addTool($tool, 'call_aware', 'Return the call ID');
        $toolbox = new Toolbox([$tool], $factory);

        $this->assertSame([
            'type' => 'object',
            'properties' => ['query' => ['type' => 'string']],
            'required' => ['query'],
            'additionalProperties' => false,
        ], $toolbox->getTools()[0]->getParameters());
        $this->assertSame('id', $toolbox->execute(new ToolCall('id', 'call_aware', ['query' => 'a']))->getResult()['id']);
    }

    public function testToolWithOnlyAToolCallHasNoModelParameters()
    {
        $tool = new #[AsTool('call_id', 'Return the call ID')] class {
            public function __invoke(ToolCall $call): string
            {
                return $call->getId();
            }
        };
        $toolbox = new Toolbox([$tool]);
        $this->assertNull($toolbox->getTools()[0]->getParameters());
        $this->assertSame('id', $toolbox->execute(new ToolCall('id', 'call_id'))->getResult());
    }

    public function testMappedArgumentsCanReceiveTheToolCall()
    {
        $tool = new #[AsTool('mapped_call', 'Return the ingredient and call ID')] class {
            public function __invoke(#[MapToolArguments] SomeStructure $recipe, ToolCall $call): string
            {
                return $recipe->some.':'.$call->getId();
            }
        };
        $toolbox = new Toolbox([$tool]);
        $schema = $toolbox->getTools()[0]->getParameters();
        $this->assertArrayNotHasKey('call', $schema['properties']);
        $this->assertSame('flour:id', $toolbox->execute(new ToolCall('id', 'mapped_call', ['some' => 'flour']))->getResult());
    }

    public function testTypedParameterReceivesTheCurrentCallRegardlessOfItsName()
    {
        $tool = new #[AsTool('lookup', 'Look up a record')] class {
            /**
             * @return array{ToolCall, string}
             */
            public function __invoke(ToolCall $request, string $_toolCallId): array
            {
                return [$request, $_toolCallId];
            }
        };
        $toolbox = new Toolbox([$tool]);
        $call = new ToolCall('', 'lookup', ['_toolCallId' => 'input']);

        $this->assertSame([
            'type' => 'object',
            'properties' => ['_toolCallId' => ['type' => 'string']],
            'required' => ['_toolCallId'],
            'additionalProperties' => false,
        ], $toolbox->getTools()[0]->getParameters());
        $this->assertSame([$call, 'input'], $toolbox->execute($call)->getResult());
    }
}
