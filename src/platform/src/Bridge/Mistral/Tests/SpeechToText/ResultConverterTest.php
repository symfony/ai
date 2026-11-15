<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Mistral\Tests\SpeechToText;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Mistral\SpeechToText;
use Symfony\AI\Platform\Bridge\Mistral\SpeechToText\Result\Segment;
use Symfony\AI\Platform\Bridge\Mistral\SpeechToText\Result\Transcript;
use Symfony\AI\Platform\Bridge\Mistral\SpeechToText\ResultConverter;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class ResultConverterTest extends TestCase
{
    public function testItSupportsSpeechToTextModel()
    {
        $converter = new ResultConverter();

        $this->assertTrue($converter->supports(new SpeechToText('voxtral-mini-latest')));
    }

    public function testItThrowsExceptionOnServerError()
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(500);
        $response->method('getContent')->willReturn('Internal Server Error');

        $converter = new ResultConverter();

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage('Server error (HTTP 500');

        $converter->convert(new RawHttpResult($response));
    }

    public function testItConvertsResponseToTextResult()
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('toArray')->willReturn([
            'text' => 'Hello, this is a transcription test.',
        ]);

        $converter = new ResultConverter();
        $result = $converter->convert(new RawHttpResult($response));

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertSame('Hello, this is a transcription test.', $result->getContent());
    }

    public function testItAddsUsageMetadataWhenPresent()
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('toArray')->willReturn([
            'text' => 'Hello world.',
            'usage' => ['prompt_audio_seconds' => 12],
        ]);

        $converter = new ResultConverter();
        $result = $converter->convert(new RawHttpResult($response));

        $this->assertSame(['prompt_audio_seconds' => 12], $result->getMetadata()->get('usage'));
    }

    public function testItConvertsVerboseResponseToTranscript()
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('toArray')->willReturn([
            'model' => 'voxtral-mini-transcribe-3',
            'text' => 'Hello there. Hi!',
            'language' => 'en',
            'segments' => [
                ['type' => 'transcription_segment', 'text' => 'Hello there.', 'start' => 0, 'end' => 1.6, 'speaker_id' => 'speaker_1'],
                ['type' => 'transcription_segment', 'text' => ' Hi!', 'start' => 1.7, 'end' => 2.4],
            ],
            'usage' => ['prompt_audio_seconds' => 3],
        ]);

        $result = (new ResultConverter())->convert(new RawHttpResult($response), [PlatformOptions::PROVIDER_OPTIONS => ['verbose' => true]]);

        $this->assertInstanceOf(ObjectResult::class, $result);
        $this->assertEquals(new Transcript('Hello there. Hi!', 'en', [
            new Segment(0.0, 1.6, 'Hello there.', 'speaker_1'),
            new Segment(1.7, 2.4, ' Hi!'),
        ]), $result->getContent());
        $this->assertSame(['prompt_audio_seconds' => 3], $result->getMetadata()->get('usage'));
    }

    public function testItConvertsVerboseResponseWithoutLanguageAndSegments()
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('toArray')->willReturn(['text' => 'Hello.', 'language' => null, 'segments' => []]);

        $result = (new ResultConverter())->convert(new RawHttpResult($response), [PlatformOptions::PROVIDER_OPTIONS => ['verbose' => true]]);

        $this->assertEquals(new Transcript('Hello.'), $result->getContent());
    }

    public function testItThrowsExceptionWhenResponseDoesNotContainText()
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('toArray')->willReturn(['invalid' => 'response']);

        $converter = new ResultConverter();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Response does not contain transcription text.');

        $converter->convert(new RawHttpResult($response));
    }

    public function testItReturnsNullTokenUsageExtractor()
    {
        $converter = new ResultConverter();

        $this->assertNull($converter->getTokenUsageExtractor());
    }
}
