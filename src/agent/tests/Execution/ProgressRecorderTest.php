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
use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\ExecutionEvent;
use Symfony\AI\Agent\Execution\ProgressRecorder;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result as ResultUpdate;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\TextResult;

final class ProgressRecorderTest extends TestCase
{
    public function testItRecordsTheProgressOfAnExecutionWithSequences()
    {
        $recorder = new ProgressRecorder();
        $execution = (new Execution(static function (): \Generator {
            yield new Progress('model_request', 'Invoking model.');
            yield new Progress('tool_call', 'Calling tool.', 'weather');
            yield new ResultUpdate(new TextResult('Done'));
        }))->onProgress($recorder);

        $this->assertSame([], $recorder->since());

        $execution->getResult();

        $this->assertSame([1, 2], $this->sequences($recorder->since()));
        $this->assertSame(['model_request', 'tool_call'], array_map(static fn (ExecutionEvent $event): string => $event->getStage(), $recorder->since()));
        $this->assertSame([null, 'weather'], array_map(static fn (ExecutionEvent $event): mixed => $event->getPayload(), $recorder->since()));
        $this->assertSame([2], $this->sequences($recorder->since(1)));
        $this->assertSame([], $recorder->since(2));
    }

    public function testItCanBePolledWhileTheExecutionRuns()
    {
        $recorder = new ProgressRecorder();
        $execution = (new Execution(static function (): \Generator {
            yield new Progress('model_request');
            yield new Progress('tool_call');
            yield new ResultUpdate(new TextResult('Done'));
        }))->onProgress($recorder);

        $cursor = 0;
        $polled = [];
        foreach ($execution as $update) {
            foreach ($recorder->since($cursor) as $event) {
                $polled[] = $event->getStage();
                $cursor = $event->getSequence();
            }
        }

        $this->assertSame(['model_request', 'tool_call'], $polled);
    }

    public function testItDoesNotRecordStreamDeltas()
    {
        $recorder = new ProgressRecorder();
        $execution = (new Execution(static function (): \Generator {
            yield new Progress('model_request');
            yield new Progress(Progress::STAGE_DELTA, '', new TextDelta('Hel'));
            yield new Progress(Progress::STAGE_DELTA, '', new TextDelta('lo'));
            yield new Progress('tool_call');
            yield new ResultUpdate(new TextResult('Hello'));
        }, true))->onProgress($recorder);

        iterator_to_array($execution->asStream(), false);

        $this->assertSame(['model_request', 'tool_call'], array_map(static fn (ExecutionEvent $event): string => $event->getStage(), $recorder->since()));
        $this->assertSame([1, 2], $this->sequences($recorder->since()));
    }

    public function testRecordUsesAnExplicitSequence()
    {
        $recorder = new ProgressRecorder();

        $recorder->record(new Progress('remote_step'), 3);
        $recorder->record(new Progress('remote_step'));
        $recorder->record(new Progress('remote_step'), 10);

        $this->assertSame([3, 4, 10], $this->sequences($recorder->since()));
        $this->assertSame([10], $this->sequences($recorder->since(4)));
    }

    public function testRecordRejectsASequenceThatIsNotGreaterThanTheLastOne()
    {
        $recorder = new ProgressRecorder();
        $recorder->record(new Progress('remote_step'), 5);

        $this->expectException(InvalidArgumentException::class);

        $recorder->record(new Progress('remote_step'), 5);
    }

    /**
     * @param list<ExecutionEvent> $events
     *
     * @return list<int>
     */
    private function sequences(array $events): array
    {
        return array_map(static fn (ExecutionEvent $event): int => $event->getSequence(), $events);
    }
}
