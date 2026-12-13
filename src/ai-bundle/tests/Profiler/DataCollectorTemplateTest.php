<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\AiBundle\Tests\Profiler;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Agent\Toolbox\TraceableToolbox;
use Symfony\AI\AiBundle\Exception\RuntimeException;
use Symfony\AI\AiBundle\Profiler\DataCollector;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\PlainConverter;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TraceablePlatform;
use Twig\Environment;
use Twig\Extension\DebugExtension;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class DataCollectorTemplateTest extends TestCase
{
    #[DataProvider('provideToolResults')]
    public function testRendersToolResult(mixed $toolResult, string $expectedPreview, string $expectedDetails)
    {
        $toolCall = new ToolCall('call_1', 'my_tool');

        $innerToolbox = $this->createStub(ToolboxInterface::class);
        $innerToolbox->method('execute')->willReturn(new ToolResult($toolCall, $toolResult));
        $toolbox = new TraceableToolbox($innerToolbox);
        $toolbox->execute($toolCall);

        $platform = $this->createPlatform(new PlainConverter(new ToolCallResult([$toolCall])));
        $platform->invoke('gpt-4o', new MessageBag(Message::ofUser('Hello')))->getResult();

        $html = $this->render(new DataCollector([$platform], [$toolbox], [], [], [], []));

        $this->assertStringContainsString('1 tool call: my_tool', $html);
        $this->assertStringContainsString('<span class="ai-io-value"> '.$expectedPreview.' </span>', $html);
        $this->assertStringContainsString($expectedDetails, $html);
    }

    /**
     * @return iterable<string, array{mixed, string, string}>
     */
    public static function provideToolResults(): iterable
    {
        $jsonString = new class implements \JsonSerializable {
            public function jsonSerialize(): string
            {
                return 'serialized';
            }
        };

        yield 'string' => ['plain text', '"plain text"', '<td> plain text </td>'];
        yield 'array' => [['a' => 1], '{&quot;a&quot;:1}', 'array(1)'];
        yield 'null' => [null, 'no result', 'NULL'];
        yield 'binary string' => ["\xff\xfe", 'binary data, 2 B', 'string(2)'];
        yield 'backed enum' => [Role::User, '&quot;user&quot;', 'enum('.Role::class.'::User)'];
        yield 'object serialized to a string' => [$jsonString, '&quot;serialized&quot;', 'object(JsonSerializable@anonymous'];
        yield 'object without a JSON representation' => [(object) ['value' => "\xff"], 'structured result', 'object(stdClass)'];
    }

    public function testRendersBinaryResult()
    {
        $html = $this->renderPlatformCall(new BinaryResult('image-bytes', 'image/png'));

        $this->assertStringContainsString('image/png, 11 B', $html);
        $this->assertStringContainsString('<img src="data:image/png;base64,'.base64_encode('image-bytes').'"', $html);
    }

    public function testRendersUnconsumedStream()
    {
        $html = $this->renderPlatformCall(new StreamResult((static function () {
            yield new TextDelta('never read');
        })()));

        $this->assertStringContainsString('unconsumed stream', $html);
        $this->assertStringNotContainsString('never read', $html);
    }

    public function testRendersError()
    {
        $converter = $this->createStub(ResultConverterInterface::class);
        $converter->method('convert')->willThrowException(new RuntimeException('Something <b>broke</b>.'));

        $platform = $this->createPlatform($converter);
        $platform->invoke('gpt-4o', 'Hello');

        $html = $this->render(new DataCollector([$platform], [], [], [], [], []));

        $this->assertStringContainsString('RuntimeException: Something &lt;b&gt;broke&lt;/b&gt;.', $html);
        $this->assertStringContainsString('Errors 1</label>', $html);
    }

    public function testRendersFailedToolCall()
    {
        $toolCall = new ToolCall('call_1', 'my_tool');
        $innerToolbox = $this->createStub(ToolboxInterface::class);
        $innerToolbox->method('execute')->willThrowException(new RuntimeException('Something <b>broke</b>.'));
        $toolbox = new TraceableToolbox($innerToolbox);
        $platform = $this->createPlatform(new PlainConverter(new ToolCallResult([$toolCall])));
        $platform->invoke('gpt-4o', 'Hello')->getResult();

        foreach ([$toolCall, new ToolCall('call_2', 'unrequested_tool')] as $failingToolCall) {
            try {
                $toolbox->execute($failingToolCall);
            } catch (RuntimeException) {
            }
        }

        $html = $this->render(new DataCollector([$platform], [$toolbox], [], [], [], []));

        $this->assertSame(2, substr_count($html, '<span class="ai-io-value"> RuntimeException: Something &lt;b&gt;broke&lt;/b&gt;. </span>'));
        $this->assertStringContainsString('Tool calls 2</label>', $html);
        $this->assertStringContainsString('Errors 2</label>', $html);
        $this->assertStringNotContainsString('not executed by a traced toolbox', $html);
    }

    public function testRendersTextResult()
    {
        $html = $this->renderPlatformCall(new TextResult('It is <sunny>.'));

        $this->assertStringContainsString('It is &lt;sunny&gt;.', $html);
        $this->assertStringContainsString('Platform calls 1</label>', $html);
    }

    public function testRendersAnswerNextToHiddenReasoningOnItsOwn()
    {
        $html = $this->renderPlatformCall(new MultiPartResult([new ThinkingResult(signature: 'encrypted'), new TextResult('It is sunny.')]));

        $this->assertStringContainsString('<span class="ai-io-value"> "It is sunny." </span>', $html);
        $this->assertStringContainsString('<td> It is sunny. </td>', $html);
    }

    public function testRendersToolCallsNextToReasoning()
    {
        $html = $this->renderPlatformCall(new MultiPartResult([
            new ThinkingResult(signature: 'encrypted'),
            new TextResult('Let me look.'),
            new ToolCallResult([new ToolCall('1', 'my_tool')]),
            new ToolCallResult([new ToolCall('2', 'other_tool')]),
        ]));

        $this->assertStringContainsString('<span class="ai-io-value"> 2 tool calls: my_tool, other_tool </span>', $html);
        $this->assertStringContainsString('<td> Let me look. Tool calls: <ol>', $html);
        $this->assertStringNotContainsString('{}', $html);
    }

    #[TestWith(['', '<td> Tool call: <ol>'])]
    #[TestWith(['Let me look.', '<td> Let me look. Tool call: <ol>'])]
    public function testRendersStreamedToolCall(string $text, string $expectedDetails)
    {
        $platform = $this->createPlatform(new PlainConverter(new StreamResult((static function () use ($text) {
            if ('' !== $text) {
                yield new TextDelta($text);
            }
            yield new ToolCallComplete([new ToolCall('1', 'my_tool')]);
        })())));
        iterator_to_array($platform->invoke('gpt-4o', 'Hello')->getResult()->getContent(), false);

        $html = $this->render(new DataCollector([$platform], [], [], [], [], []));

        $this->assertStringContainsString('<span class="ai-io-value"> 1 tool call: my_tool </span>', $html);
        $this->assertStringContainsString($expectedDetails, $html);
    }

    #[TestWith(['[null,"x"]'])]
    public function testRendersNullInStructuredResult(string $json)
    {
        $html = $this->renderPlatformCall(new ObjectResult(json_decode($json, true)));

        $this->assertStringContainsString('<span class="ai-io-value"> '.htmlspecialchars($json).' </span>', $html);
        $this->assertStringContainsString('array(2)', $html);
    }

    public function testRendersStructuredResultWithArgumentsNextToToolCall()
    {
        $html = $this->renderPlatformCall(new MultiPartResult([
            new ObjectResult(['command' => ['arguments' => 'kept']]),
            new ToolCallResult([new ToolCall('1', 'my_tool')]),
        ]));

        $this->assertStringContainsString('string(4) "kept"', html_entity_decode($html));
    }

    public function testRendersProfileStoredByAnEarlierVersion()
    {
        $platform = $this->createPlatform(new PlainConverter(new ToolCallResult([new ToolCall('1', 'my_tool')])));
        $platform->invoke('gpt-4o', 'Hello')->getResult();
        $dataCollector = new DataCollector([$platform], [], [], [], [], []);
        $dataCollector->lateCollect();

        \Closure::bind(function (): void {
            unset($this->data['tool_failures'], $this->data['platform_calls'][0]['callers'], $this->data['platform_calls'][0]['tool_calls'], $this->data['platform_calls'][0]['multi_part']);
        }, $dataCollector, DataCollector::class)();

        $this->assertStringContainsString('1 tool call: my_tool', $this->renderPanel($dataCollector));
    }

    private function renderPlatformCall(ResultInterface $result): string
    {
        $platform = $this->createPlatform(new PlainConverter($result));
        $platform->invoke('gpt-4o', 'Hello');

        return $this->render(new DataCollector([$platform], [], [], [], [], []));
    }

    private function createPlatform(ResultConverterInterface $converter): TraceablePlatform
    {
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturn(new DeferredResult($converter, new InMemoryRawResult()));

        return new TraceablePlatform($platform);
    }

    private function render(DataCollector $dataCollector): string
    {
        $dataCollector->lateCollect();

        return $this->renderPanel($dataCollector);
    }

    private function renderPanel(DataCollector $dataCollector): string
    {
        $templates = new FilesystemLoader();
        $templates->addPath(\dirname(__DIR__, 2).'/templates', 'Ai');
        $layout = new ArrayLoader(['@WebProfiler/Profiler/layout.html.twig' => '{% block panel %}{% endblock %}']);

        $twig = new Environment(new ChainLoader([$layout, $templates]), ['strict_variables' => true, 'debug' => true]);
        $twig->addExtension(new DebugExtension());

        return preg_replace('/\s+/', ' ', $twig->render('@Ai/data_collector.html.twig', ['collector' => $dataCollector]));
    }
}
