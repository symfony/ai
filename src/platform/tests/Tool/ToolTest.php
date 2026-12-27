<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Tool;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class ToolTest extends TestCase
{
    public function testReturnsReference()
    {
        $reference = new ExecutionReference('MyClass', 'myMethod');
        $tool = new Tool($reference, 'tool_name', 'tool description');

        $this->assertSame($reference, $tool->getReference());
    }

    public function testReturnsName()
    {
        $reference = new ExecutionReference('MyClass');
        $tool = new Tool($reference, 'tool_name', 'tool description');

        $this->assertSame('tool_name', $tool->getName());
    }

    public function testReturnsDescription()
    {
        $reference = new ExecutionReference('MyClass');
        $tool = new Tool($reference, 'tool_name', 'tool description');

        $this->assertSame('tool description', $tool->getDescription());
    }

    public function testReturnsParametersWhenProvided()
    {
        $reference = new ExecutionReference('MyClass');
        $parameters = [
            'type' => 'object',
            'properties' => [
                'param1' => [
                    'type' => 'string',
                    'description' => 'A parameter',
                ],
            ],
            'required' => [],
            'additionalProperties' => false,
        ];
        $tool = new Tool($reference, 'tool_name', 'tool description', $parameters);

        $this->assertSame($parameters, $tool->getParameters());
    }

    public function testReturnsNullParametersByDefault()
    {
        $reference = new ExecutionReference('MyClass');
        $tool = new Tool($reference, 'tool_name', 'tool description');

        $this->assertNull($tool->getParameters());
    }

    public function testReturnsMetadata()
    {
        $reference = new ExecutionReference('MyClass');
        $tool = new Tool($reference, 'tool_name', 'tool description', null, ['hitl' => true]);

        $this->assertSame(['hitl' => true], $tool->getMetadata());
        $this->assertTrue($tool->getMetadataValue('hitl'));
    }

    public function testReturnsEmptyMetadataByDefault()
    {
        $reference = new ExecutionReference('MyClass');
        $tool = new Tool($reference, 'tool_name', 'tool description');

        $this->assertSame([], $tool->getMetadata());
        $this->assertNull($tool->getMetadataValue('hitl'));
        $this->assertSame('fallback', $tool->getMetadataValue('hitl', 'fallback'));
    }

    public function testDeclaresNoEffectsByDefault()
    {
        $tool = new Tool(new ExecutionReference('MyClass'), 'tool', 'description');

        $this->assertNull($tool->getEffects());
        $this->assertFalse($tool->isReadOnly());
        $this->assertFalse($tool->isReadOnly());
    }

    /**
     * @param list<Effect> $effects
     */
    #[TestWith([[Effect::ReadOnly], true])]
    #[TestWith([[Effect::ReadOnly, Effect::Idempotent, Effect::OpenWorld], true])]
    #[TestWith([[Effect::OpenWorld], false])]
    #[TestWith([[Effect::Destructive, Effect::Idempotent], false])]
    public function testReturnsEffects(array $effects, bool $readOnly)
    {
        $tool = new Tool(new ExecutionReference('MyClass'), 'tool', 'description', null, [], $effects);

        $this->assertSame($effects, $tool->getEffects());
        $this->assertSame($readOnly, $tool->isReadOnly());
        $this->assertSame([], $tool->getMetadata());
    }

    public function testAcceptsASingleEffect()
    {
        $tool = new Tool(new ExecutionReference('MyClass'), 'tool', 'description', null, [], Effect::ReadOnly);

        $this->assertSame([Effect::ReadOnly], $tool->getEffects());
        $this->assertTrue($tool->isReadOnly());
    }

    public function testCannotBeReadOnlyAndDestructive()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The tool "tool" cannot be read-only and destructive.');

        new Tool(new ExecutionReference('MyClass'), 'tool', 'description', null, [], [Effect::Destructive, Effect::ReadOnly]);
    }
}
