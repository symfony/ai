<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\Result\Stream;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Content\WebSearch as WebSearchContent;
use Symfony\AI\Platform\Result\Stream\AbstractStreamListener;
use Symfony\AI\Platform\Result\Stream\Delta\CommentaryDelta;
use Symfony\AI\Platform\Result\Stream\Delta\CommentaryStart;
use Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingSignature;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingStart;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\Result\Stream\Delta\WebSearchComplete;
use Symfony\AI\Platform\Result\Stream\DeltaEvent;
use Symfony\AI\Platform\Result\Stream\ThinkingFrameListener;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\WebSearchResult;

final class ThinkingFrameListenerTest extends TestCase
{
    public function testAThinkingBlockStartedByADeltaIsOpenedAndClosedBeforeTheText()
    {
        $result = new StreamResult((static function () {
            yield new ThinkingDelta('Ponder');
            yield new ThinkingDelta('ing.');
            yield new TextDelta('The answer is 42.');
        })());
        $result->addListener(new ThinkingFrameListener());

        $this->assertEquals([
            new ThinkingStart(),
            new ThinkingDelta('Ponder'),
            new ThinkingDelta('ing.'),
            new ThinkingComplete('Pondering.'),
            new TextDelta('The answer is 42.'),
        ], iterator_to_array($result->getContent(), false));
    }

    public function testAThinkingBlockLeftOpenIsClosedBeforeAToolCall()
    {
        $toolCall = new ToolCall('call_1', 'get_weather');
        $result = new StreamResult((static function () use ($toolCall) {
            yield new ThinkingDelta('Checking the weather.');
            yield new ToolCallStart('call_1', 'get_weather');
            yield new ToolCallComplete([$toolCall]);
        })());
        $result->addListener(new ThinkingFrameListener());

        $this->assertEquals([
            new ThinkingStart(),
            new ThinkingDelta('Checking the weather.'),
            new ThinkingComplete('Checking the weather.'),
            new ToolCallStart('call_1', 'get_weather'),
            new ToolCallComplete([$toolCall]),
        ], iterator_to_array($result->getContent(), false));
    }

    public function testAThinkingBlockLeftOpenIsClosedAtTheEndOfTheStream()
    {
        $result = new StreamResult((static function () {
            yield new ThinkingDelta('Pondering.');
        })());
        $result->addListener(new ThinkingFrameListener());

        $this->assertEquals([
            new ThinkingStart(),
            new ThinkingDelta('Pondering.'),
            new ThinkingComplete('Pondering.'),
        ], iterator_to_array($result->getContent(), false));
        $this->assertEquals([new Thinking('Pondering.')], $result->getAssistantMessage()->getContent());
    }

    public function testACompletedThinkingBlockWithoutStartIsOpenedFirst()
    {
        $result = new StreamResult((static function () {
            yield new ThinkingComplete('Pondering.', 'sig-abc');
        })());
        $result->addListener(new ThinkingFrameListener());

        $this->assertEquals(
            [new ThinkingStart(), new ThinkingComplete('Pondering.', 'sig-abc')],
            iterator_to_array($result->getContent(), false),
        );
    }

    public function testAFramedThinkingBlockIsLeftAsItIs()
    {
        $deltas = [
            new ThinkingStart(),
            new ThinkingDelta('Pondering.'),
            new ThinkingSignature('sig-abc'),
            new ThinkingComplete('Pondering.', 'sig-abc'),
            new TextDelta('The answer is 42.'),
        ];
        $result = new StreamResult((static function () use ($deltas) {
            yield from $deltas;
        })());
        $result->addListener(new ThinkingFrameListener());

        $this->assertEquals($deltas, iterator_to_array($result->getContent(), false));
    }

    public function testASignatureOfAnOpenBlockIsKeptWhenTheBlockIsClosed()
    {
        $result = new StreamResult((static function () {
            yield new ThinkingDelta('Pondering.');
            yield new ThinkingSignature('sig-abc');
            yield new TextDelta('The answer is 42.');
        })());
        $result->addListener(new ThinkingFrameListener());

        iterator_to_array($result->getContent(), false);

        $this->assertEquals(
            [new Thinking('Pondering.', 'sig-abc'), new Text('The answer is 42.')],
            $result->getAssistantMessage()->getContent(),
        );
    }

    public function testEmptyTextDoesNotCloseAnOpenBlock()
    {
        $result = self::stream(
            new ThinkingDelta('The sea '),
            new TextDelta(''),
            new ThinkingDelta('is blue.'),
            new TextDelta(''),
            new TextDelta('Blue.'),
        );

        $this->assertEquals([
            new ThinkingStart(),
            new ThinkingDelta('The sea '),
            new TextDelta(''),
            new ThinkingDelta('is blue.'),
            new TextDelta(''),
            new ThinkingComplete('The sea is blue.'),
            new TextDelta('Blue.'),
        ], iterator_to_array($result->getContent(), false));
        $this->assertEquals([new Thinking('The sea is blue.'), new Text('Blue.')], $result->getAssistantMessage()->getContent());
    }

    public function testTheCompletionCarriesTheSignatureOfTheOpenBlock()
    {
        $result = self::stream(
            new ThinkingDelta('Pondering.'),
            new ThinkingSignature('sig-'),
            new ThinkingSignature('abc'),
            new TextDelta('The answer is 42.'),
        );

        $deltas = iterator_to_array($result->getContent(), false);

        $this->assertEquals(new ThinkingComplete('Pondering.', 'sig-abc'), $deltas[4]);
        $this->assertEquals(
            [new Thinking('Pondering.', 'sig-abc'), new Text('The answer is 42.')],
            $result->getAssistantMessage()->getContent(),
        );
    }

    public function testASignatureDoesNotLeakIntoTheNextBlock()
    {
        $result = self::stream(
            new ThinkingDelta('First.'),
            new ThinkingSignature('sig-abc'),
            new TextDelta('Text.'),
            new ThinkingDelta('Second.'),
        );

        $deltas = iterator_to_array($result->getContent(), false);

        $this->assertEquals(new ThinkingComplete('Second.'), $deltas[7]);
    }

    public function testEveryBlockOfAStreamIsFramed()
    {
        $result = self::stream(
            new ThinkingDelta('First.'),
            new TextDelta('Text.'),
            new ThinkingDelta('Second.'),
        );

        $this->assertEquals([
            new ThinkingStart(),
            new ThinkingDelta('First.'),
            new ThinkingComplete('First.'),
            new TextDelta('Text.'),
            new ThinkingStart(),
            new ThinkingDelta('Second.'),
            new ThinkingComplete('Second.'),
        ], iterator_to_array($result->getContent(), false));
    }

    public function testAStartClosesABlockThatIsStillOpen()
    {
        $result = self::stream(
            new ThinkingStart(),
            new ThinkingDelta('First.'),
            new ThinkingSignature('sig-abc'),
            new ThinkingStart(),
            new ThinkingDelta('Second.'),
            new TextDelta('Text.'),
        );

        $this->assertEquals([
            new ThinkingStart(),
            new ThinkingDelta('First.'),
            new ThinkingSignature('sig-abc'),
            new ThinkingComplete('First.', 'sig-abc'),
            new ThinkingStart(),
            new ThinkingDelta('Second.'),
            new ThinkingComplete('Second.'),
            new TextDelta('Text.'),
        ], iterator_to_array($result->getContent(), false));
        $this->assertEquals(
            [new Thinking('First.', 'sig-abc'), new Thinking('Second.'), new Text('Text.')],
            $result->getAssistantMessage()->getContent(),
        );
    }

    public function testAWebSearchClosesAnOpenBlock()
    {
        $webSearch = new WebSearchComplete(new WebSearchResult('symfony ai', 'ws_1'));
        $result = self::stream(new ThinkingDelta('First.'), $webSearch, new ThinkingDelta('Second.'));

        $this->assertEquals([
            new ThinkingStart(),
            new ThinkingDelta('First.'),
            new ThinkingComplete('First.'),
            $webSearch,
            new ThinkingStart(),
            new ThinkingDelta('Second.'),
            new ThinkingComplete('Second.'),
        ], iterator_to_array($result->getContent(), false));

        $content = $result->getAssistantMessage()->getContent();

        $this->assertEquals(new Thinking('First.'), $content[0]);
        $this->assertInstanceOf(WebSearchContent::class, $content[1]);
        $this->assertEquals(new Thinking('Second.'), $content[2]);
    }

    public function testACommentaryClosesAnOpenBlock()
    {
        $result = self::stream(new ThinkingDelta('Pondering.'), new CommentaryStart(), new CommentaryDelta('Checking.'));

        $deltas = iterator_to_array($result->getContent(), false);

        $this->assertEquals(new ThinkingComplete('Pondering.'), $deltas[2]);
        $this->assertInstanceOf(CommentaryStart::class, $deltas[3]);
    }

    public function testListenersSeeTheFramedStream()
    {
        $result = self::stream(new ThinkingDelta('Pondering.'));
        $listener = new class extends AbstractStreamListener {
            /**
             * @var list<DeltaInterface|\Generator<DeltaInterface>>
             */
            public array $deltas = [];

            public function onDelta(DeltaEvent $event): void
            {
                $this->deltas[] = $event->getDelta();
            }
        };
        $result->addListener($listener);

        iterator_to_array($result->getContent(), false);

        $this->assertEquals(
            [new ThinkingStart(), new ThinkingDelta('Pondering.'), new ThinkingComplete('Pondering.')],
            $listener->deltas,
        );
    }

    public function testAStreamThatThrowsLeavesTheBlockOpen()
    {
        $result = new StreamResult((static function () {
            yield new ThinkingDelta('Pondering.');

            throw new \LogicException('Connection lost.');
        })());
        $result->addListener(new ThinkingFrameListener());

        $deltas = [];

        try {
            foreach ($result->getContent() as $delta) {
                $deltas[] = $delta;
            }
        } catch (\LogicException) {
        }

        $this->assertEquals([new ThinkingStart(), new ThinkingDelta('Pondering.')], $deltas);
    }

    private static function stream(DeltaInterface ...$deltas): StreamResult
    {
        $result = new StreamResult((static function () use ($deltas) {
            yield from $deltas;
        })());
        $result->addListener(new ThinkingFrameListener());

        return $result;
    }
}
