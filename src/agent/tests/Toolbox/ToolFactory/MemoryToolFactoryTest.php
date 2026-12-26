<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\Toolbox\ToolFactory;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Tests\Fixtures\Tool\ToolNoParams;
use Symfony\AI\Agent\Toolbox\ToolFactory\MemoryToolFactory;
use Symfony\AI\Platform\Tool\Effect;

/**
 * @author Andrey Bolonin <andreybolonin1989@gmail.com>
 */
final class MemoryToolFactoryTest extends TestCase
{
    public function testEffectsAreCarriedToTheTool()
    {
        $factory = new MemoryToolFactory();
        $factory->addTool(ToolNoParams::class, 'tool', 'description', '__invoke', [], [Effect::Destructive, Effect::Idempotent]);
        $tools = iterator_to_array($factory->getTool(ToolNoParams::class));

        $this->assertSame([Effect::Destructive, Effect::Idempotent], $tools[0]->getEffects());
    }

    public function testDeclaresNoEffectsByDefault()
    {
        $factory = new MemoryToolFactory();
        $factory->addTool(ToolNoParams::class, 'tool', 'description');
        $tools = iterator_to_array($factory->getTool(ToolNoParams::class));

        $this->assertSame([], $tools[0]->getEffects());
    }
}
