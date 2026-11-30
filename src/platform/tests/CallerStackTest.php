<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\CallerStack;
use Symfony\AI\Platform\Exception\RuntimeException;

final class CallerStackTest extends TestCase
{
    public function testCallersAreOnlyKnownWithinTheirCallback()
    {
        $stack = new CallerStack();
        $agent = ['agent' => 'default', 'call' => 0];
        $subagent = ['agent' => 'conference', 'call' => 0];

        $callers = $stack->within($agent, static fn (): array => $stack->within($subagent, $stack->getCallers(...)));

        $this->assertSame([$agent, $subagent], $callers);
        $this->assertSame([], $stack->getCallers());
    }

    public function testCallerIsRemovedWhenTheCallbackFails()
    {
        $stack = new CallerStack();

        try {
            $stack->within(['agent' => 'conference', 'call' => 0], static function (): never {
                throw new RuntimeException('Agent failed.');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame([], $stack->getCallers());
    }

    public function testResetForgetsTheCallers()
    {
        $stack = new CallerStack();

        $stack->within(['agent' => 'conference', 'call' => 0], $stack->reset(...));

        $this->assertSame([], $stack->getCallers());
    }
}
