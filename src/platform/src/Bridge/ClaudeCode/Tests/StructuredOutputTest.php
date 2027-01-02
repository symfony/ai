<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\ClaudeCode\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\ClaudeCode\Factory;
use Symfony\AI\Platform\Bridge\ClaudeCode\ModelCatalog;
use Symfony\AI\Platform\Bridge\ClaudeCode\ModelClient;
use Symfony\AI\Platform\Bridge\ClaudeCode\ResultConverter;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\CustomToolCallResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\Result\Stream\Delta\ToolInputDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @author Andrei Fedoseev <skybleak333@gmail.com>
 */
final class StructuredOutputTest extends TestCase
{
    #[DataProvider('streamModes')]
    public function testReturnsTheValidatedCliResultAsTheRequestedClass(bool $stream)
    {
        $result = $this->createPlatform()->invoke('sonnet', 'Classify this report.', [
            'response_format' => Verdict::class,
            'stream' => $stream,
        ]);

        $this->assertSame('approve', $result->asObject(Verdict::class)->decision);
    }

    public function testReturnsTheToolsOfTheRunNextToTheObject()
    {
        $result = $this->createPlatform()->invoke('sonnet', 'Classify this report.', ['response_format' => Verdict::class])->getResult();

        $this->assertInstanceOf(MultiPartResult::class, $result);
        $parts = $result->getContent();
        $this->assertCount(2, $parts);
        $this->assertInstanceOf(CustomToolCallResult::class, $parts[0]);
        $this->assertSame('Read', $parts[0]->getName());
        $this->assertInstanceOf(ObjectResult::class, $parts[1]);
    }

    public function testStreamsTheToolsOfTheRunBeforeTheAnswer()
    {
        $deltas = iterator_to_array($this->createPlatform()->invoke('sonnet', 'Classify this report.', [
            'json_schema' => '{"type":"object","properties":{"decision":{"type":"string"}}}',
            'stream' => true,
        ])->asStream(), false);

        $this->assertEquals([
            new ToolCallStart('toolu_1', 'Read'),
            new ToolInputDelta('toolu_1', 'Read', '{"file_path":"report.txt"}'),
            new TextDelta('{"decision":"approve"}'),
        ], $deltas);
    }

    public function testPreservesEmptyObjectsInTheCliJson()
    {
        $result = $this->createPlatform()->invoke('sonnet', 'Classify this report.', [
            'json_schema' => '{"type":"object","properties":{"decision":{"type":"string"},"details":{"type":"object"},"scores":{"type":"array"}}}',
        ]);

        $this->assertSame('{"decision":"approve","details":{},"scores":[]}', $result->asText());
    }

    public function testRejectsAFormatWithoutAJsonSchema()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Claude Code expects a JSON Schema');

        (new ModelClient(\PHP_BINARY))->buildCommand('Classify this report.', [
            'response_format' => ['type' => 'json_object'],
        ]);
    }

    public function testRejectsAFormatTogetherWithAJsonSchema()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Specify either "response_format" or "json_schema" for Claude Code.');

        (new ModelClient(\PHP_BINARY))->buildCommand('Classify this report.', [
            'response_format' => ['type' => 'json_schema', 'json_schema' => ['schema' => ['type' => 'object']]],
            'json_schema' => '{"type":"object"}',
        ]);
    }

    public function testKeepsUnicodeAndSlashesInTheJson()
    {
        $result = (new ResultConverter())->convert(new InMemoryRawResult(['type' => 'result', 'structured_output' => ['place' => 'café', 'path' => 'a/b']]));

        $this->assertSame('{"place":"café","path":"a/b"}', $result->getContent());
    }

    #[DataProvider('streamModes')]
    public function testReportsAnErrorResultThatHasOnlyErrors(bool $stream)
    {
        $event = ['type' => 'result', 'subtype' => 'error_max_structured_output_retries', 'is_error' => true, 'errors' => ['Failed to provide valid structured output after maximum retries']];
        $options = ['stream' => $stream, 'json_schema' => '{"type":"object"}'];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Claude Code CLI error: "Failed to provide valid structured output after maximum retries"');

        $converted = (new ResultConverter())->convert(new InMemoryRawResult($event, [$event]), $options);
        if ($converted instanceof StreamResult) {
            iterator_to_array($converted->getContent());
        }
    }

    #[DataProvider('streamModes')]
    public function testRefusesAResultWithoutValidatedOutput(bool $stream)
    {
        $event = ['type' => 'result', 'subtype' => 'success', 'result' => '{"decision":"approve"}'];
        $result = new InMemoryRawResult($event, [$event]);
        $converter = new ResultConverter();
        $options = ['stream' => $stream, 'json_schema' => '{"type":"object"}'];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Claude Code CLI result does not contain a "structured_output" field.');

        $converted = $converter->convert($result, $options);
        if ($converted instanceof StreamResult) {
            iterator_to_array($converted->getContent());
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function streamModes(): iterable
    {
        yield 'ordinary result' => [false];
        yield 'streamed result' => [true];
    }

    private function createPlatform(): PlatformInterface
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('This test uses an executable PHP fixture.');
        }

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new PlatformSubscriber());

        return Factory::createPlatform(__DIR__.'/Fixtures/structured-output-cli.php', null, 300, [], new ModelCatalog(), null, $dispatcher);
    }
}

final class Verdict
{
    public function __construct(public readonly string $decision)
    {
    }
}
