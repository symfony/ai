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

    public function testInterleavedFibersKeepTheirOwnCallers()
    {
        $stack = new CallerStack();
        $agent = ['agent' => 'default', 'call' => 0];
        $one = ['agent' => 'one', 'call' => 0];
        $two = ['agent' => 'two', 'call' => 0];

        $stack->within($agent, function () use ($stack, $agent, $one, $two): void {
            $first = new \Fiber($this->observe(...));
            $second = new \Fiber($this->observe(...));

            $this->assertSame([$agent, $one], $first->start($stack, $one));
            $this->assertSame([$agent, $two], $second->start($stack, $two));
            $this->assertSame([$agent], $stack->getCallers());

            $first->resume();
            $this->assertSame([[$agent, $one], [$agent]], $first->getReturn());

            $second->resume();
            $this->assertSame([[$agent, $two], [$agent]], $second->getReturn());
            $this->assertSame([$agent], $stack->getCallers());
        });

        $this->assertSame([], $stack->getCallers());
    }

    public function testNestedFibersStartWithTheCallersOfTheirStarter()
    {
        $stack = new CallerStack();
        $agent = ['agent' => 'default', 'call' => 0];
        $one = ['agent' => 'one', 'call' => 0];
        $two = ['agent' => 'two', 'call' => 0];

        $outer = new \Fiber(fn (): array => $stack->within($one, function () use ($stack, $two): array {
            $inner = new \Fiber($this->observe(...));

            return [$inner->start($stack, $two), $stack->getCallers()];
        }));
        $stack->within($agent, $outer->start(...));

        $this->assertSame([[$agent, $one, $two], [$agent, $one]], $outer->getReturn());
        $this->assertSame([], $stack->getCallers());
    }

    public function testFiberKeepsItsCallersWhenResumedByAnotherCaller()
    {
        $stack = new CallerStack();
        $agent = ['agent' => 'default', 'call' => 0];
        $other = ['agent' => 'other', 'call' => 0];
        $one = ['agent' => 'one', 'call' => 0];

        $fiber = new \Fiber($this->observe(...));
        $stack->within($agent, static fn (): mixed => $fiber->start($stack, $one));
        $stack->within($other, $fiber->resume(...));

        $this->assertSame([$agent, $one], $fiber->getReturn()[0]);
        $this->assertSame([], $stack->getCallers());
    }

    public function testFiberWithoutSurroundingCallerStartsEmpty()
    {
        $stack = new CallerStack();
        $one = ['agent' => 'one', 'call' => 0];

        $fiber = new \Fiber($this->observe(...));

        $this->assertSame([$one], $fiber->start($stack, $one));
        $this->assertSame([], $stack->getCallers());

        $fiber->resume();
        $this->assertSame([[$one], []], $fiber->getReturn());
    }

    public function testFailingFiberLeavesTheOtherCallersUntouched()
    {
        $stack = new CallerStack();
        $agent = ['agent' => 'default', 'call' => 0];

        $stack->within($agent, function () use ($stack, $agent): void {
            $suspended = new \Fiber($this->observe(...));
            $suspended->start($stack, ['agent' => 'one', 'call' => 0]);
            $failing = new \Fiber($this->observe(...));
            $failing->start($stack, ['agent' => 'two', 'call' => 0]);

            try {
                $failing->throw(new RuntimeException('Agent failed.'));
                $this->fail('The exception must leave the fiber.');
            } catch (RuntimeException) {
            }

            $this->assertSame([$agent], $stack->getCallers());
        });

        $this->assertSame([], $stack->getCallers());
    }

    public function testSuspendedFiberIsNotKeptAlive()
    {
        $stack = new CallerStack();
        $agent = ['agent' => 'default', 'call' => 0];

        $stack->within($agent, function () use ($stack, $agent): void {
            $fiber = new \Fiber($this->observe(...));
            $fiber->start($stack, ['agent' => 'one', 'call' => 0]);
            $reference = \WeakReference::create($fiber);
            unset($fiber);

            $this->assertNull($reference->get());
            $this->assertSame([$agent], $stack->getCallers());
        });
    }

    public function testResetForgetsTheCallersOfSuspendedFibers()
    {
        $stack = new CallerStack();
        $one = ['agent' => 'one', 'call' => 0];
        $two = ['agent' => 'two', 'call' => 0];

        $fiber = new \Fiber($this->observe(...));
        $fiber->start($stack, $one);
        $stack->reset();

        $stack->within($two, function () use ($stack, $two, $fiber): void {
            $fiber->resume();

            $this->assertSame([$two], $stack->getCallers());
        });

        $this->assertSame([], $stack->getCallers());
    }

    /**
     * @param array{agent: string, call: int} $caller
     *
     * @return array{list<array{agent: string, call: int}>, list<array{agent: string, call: int}>}
     */
    private function observe(CallerStack $stack, array $caller): array
    {
        $inside = $stack->within($caller, static function () use ($stack): array {
            \Fiber::suspend($stack->getCallers());

            return $stack->getCallers();
        });

        return [$inside, $stack->getCallers()];
    }
}
