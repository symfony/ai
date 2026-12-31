<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\Clock\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Bridge\Clock\Clock;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\ToolFactory\ReflectionToolFactory;
use Symfony\Component\Clock\MockClock;

class ClockTest extends TestCase
{
    public function testInvokeReturnsCurrentDateTime()
    {
        $frozen = new MockClock('2024-06-01 12:00:00', new \DateTimeZone('UTC'));
        $clock = new Clock($frozen);
        $sources = new SourceCollection();
        $output = $clock($sources);

        $this->assertSame('Current date is 2024-06-01 (YYYY-MM-DD) and the time is 12:00:00 (HH:MM:SS).', $output);
        $this->assertCount(1, $sources);
        $this->assertSame('2024-06-01 12:00:00', $sources->all()[0]->getContent());
    }

    public function testInvokeWithCustomTimezone()
    {
        $frozen = new MockClock('2024-06-01 12:00:00', new \DateTimeZone('UTC'));
        $clock = new Clock($frozen, 'America/New_York');
        $output = $clock(new SourceCollection());

        $this->assertSame('Current date is 2024-06-01 (YYYY-MM-DD) and the time is 08:00:00 (HH:MM:SS).', $output);
    }

    public function testToolIsReadOnly()
    {
        $tools = iterator_to_array((new ReflectionToolFactory())->getTool(Clock::class), false);

        $this->assertCount(1, $tools);
        $this->assertTrue($tools[0]->isReadOnly());
        $this->assertNull($tools[0]->getParameters());
    }
}
