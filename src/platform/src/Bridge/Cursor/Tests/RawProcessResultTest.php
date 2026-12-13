<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Cursor\RawProcessResult;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\Component\Process\Process;

final class RawProcessResultTest extends TestCase
{
    public function testReturnsTheResultEvent()
    {
        $result = $this->startPhp('readfile($argv[1]);', __DIR__.'/Fixtures/tool_use.jsonl');

        $this->assertSame('Let me look.Done.', $result->getData()['result']);
    }

    public function testStreamsEveryEventIncludingAnUnterminatedLastLine()
    {
        $result = $this->startPhp('echo "{\"type\":\"user\"}\nnot json\n{\"type\":\"result\"}";');

        $this->assertSame([['type' => 'user'], ['type' => 'result']], iterator_to_array($result->getDataStream(), false));
    }

    public function testReportsAnUnknownModel()
    {
        $this->expectException(ModelNotFoundException::class);

        $this->startPhp('fwrite(STDERR, "Cannot use this model: x."); exit(1);')->getData();
    }

    public function testReportsTheErrorOutputWhileStreaming()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('boom');

        iterator_to_array($this->startPhp('fwrite(STDERR, "boom"); exit(1);')->getDataStream());
    }

    private function startPhp(string $code, string ...$arguments): RawProcessResult
    {
        $process = new Process([\PHP_BINARY, '-r', $code, '--', ...$arguments]);
        $process->start();

        return new RawProcessResult($process);
    }
}
