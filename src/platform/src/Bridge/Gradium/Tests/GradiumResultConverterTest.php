<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Gradium\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Gradium\Gradium;
use Symfony\AI\Platform\Bridge\Gradium\GradiumResultConverter;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\BadRequestException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\Stream\Delta\BinaryDelta;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GradiumResultConverterTest extends TestCase
{
    public function testSupportsOnlyGradiumModels()
    {
        $converter = new GradiumResultConverter(new MockHttpClient());

        $this->assertTrue($converter->supports(new Gradium('default')));
        $this->assertFalse($converter->supports(new Model('default')));
    }

    public function testRejectsNonHttpRawResult()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported raw result of type');

        (new GradiumResultConverter(new MockHttpClient()))->convert(new InMemoryRawResult(['content' => 'audio']));
    }

    public function testConvertsTextToSpeechToBinaryResult()
    {
        [$converter, $result] = $this->request('speech/tts', new MockResponse('audio-bytes', ['response_headers' => ['content-type' => 'audio/ogg']]));

        $result = $converter->convert($result);

        $this->assertInstanceOf(BinaryResult::class, $result);
        $this->assertSame('audio-bytes', $result->getContent());
        $this->assertSame('audio/ogg', $result->getMimeType());
    }

    #[DataProvider('provideOutputFormats')]
    public function testResolvesMimeTypeFromOutputFormatWithoutAudioContentType(?string $outputFormat, string $mimeType)
    {
        [$converter, $result] = $this->request('speech/tts', new MockResponse('audio-bytes', ['response_headers' => ['content-type' => 'application/octet-stream']]));

        $result = $converter->convert($result, null === $outputFormat ? [] : ['output_format' => $outputFormat]);

        $this->assertInstanceOf(BinaryResult::class, $result);
        $this->assertSame($mimeType, $result->getMimeType());
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function provideOutputFormats(): iterable
    {
        yield 'default' => [null, 'audio/wav'];
        yield 'wav' => ['wav', 'audio/wav'];
        yield 'opus' => ['opus', 'audio/ogg'];
        yield 'pcm' => ['pcm', 'audio/pcm'];
        yield 'pcm_16000' => ['pcm_16000', 'audio/pcm'];
        yield 'ulaw_8000' => ['ulaw_8000', 'audio/basic'];
        yield 'mulaw_8000' => ['mulaw_8000', 'audio/basic'];
        yield 'alaw_8000' => ['alaw_8000', 'audio/x-alaw-basic'];
    }

    public function testStreamsTextToSpeechAudio()
    {
        [$converter, $result] = $this->request('speech/tts', new MockResponse(['chunk-1', 'chunk-2']));

        $result = $converter->convert($result, ['stream' => true]);

        $this->assertInstanceOf(StreamResult::class, $result);
        $this->assertEquals([new BinaryDelta('chunk-1'), new BinaryDelta('chunk-2')], iterator_to_array($result->getContent(), false));
    }

    public function testConvertsSpeechToTextNdjsonToTextResult()
    {
        [$converter, $result] = $this->request('speech/asr', new MockResponse([
            "{\"type\":\"text\",\"text\":\"Hello\",\"start_s\":0.5,\"stream_id\":0}\n{\"type\":\"end_",
            "text\",\"stop_s\":0.9,\"stream_id\":0}\n\n",
            '{"type":"text","text":"world.","start_s":1.0,"stream_id":0}',
        ], ['response_headers' => ['content-type' => 'application/x-ndjson']]));

        $result = $converter->convert($result);

        $this->assertInstanceOf(TextResult::class, $result);
        $this->assertSame('Hello world.', $result->getContent());
    }

    public function testStreamsSpeechToTextSegments()
    {
        [$converter, $result] = $this->request('speech/asr', new MockResponse([
            "{\"type\":\"text\",\"text\":\"Hello\"}\n",
            "{\"type\":\"text\",\"text\":\"world.\"}\n",
        ]));

        $result = $converter->convert($result, ['stream' => true]);

        $this->assertInstanceOf(StreamResult::class, $result);
        $this->assertEquals([new TextDelta('Hello'), new TextDelta(' world.')], iterator_to_array($result->getContent(), false));
    }

    public function testThrowsOnErrorMessageInSpeechToTextStream()
    {
        [$converter, $result] = $this->request('speech/asr', new MockResponse("{\"type\":\"text\",\"text\":\"Hello\"}\n{\"type\":\"error\",\"message\":\"Session is too long, please upgrade your plan.\"}\n"));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The Gradium API returned an error: "Session is too long, please upgrade your plan.".');

        $converter->convert($result);
    }

    public function testThrowsOnMalformedSpeechToTextMessage()
    {
        [$converter, $result] = $this->request('speech/asr', new MockResponse("not json\n"));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unexpected Gradium transcription message "not json".');

        $converter->convert($result);
    }

    public function testThrowsServerExceptionWithPlainTextBody()
    {
        [$converter, $result] = $this->request('speech/tts', new MockResponse('error from server 1008: API key is revoked or expired', ['http_code' => 500]));

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage('HTTP 500 returned for "https://api.gradium.ai/api/speech/tts": error from server 1008: API key is revoked or expired');

        $converter->convert($result);
    }

    public function testThrowsBadRequestExceptionWithFastApiDetail()
    {
        [$converter, $result] = $this->request('speech/tts', new JsonMockResponse(['detail' => [['loc' => ['body', 'voice_id'], 'msg' => 'Field required', 'type' => 'missing']]], ['http_code' => 422]));

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('body.voice_id: Field required');

        $converter->convert($result);
    }

    public function testThrowsAuthenticationException()
    {
        [$converter, $result] = $this->request('speech/asr', new MockResponse('Unauthorized', ['http_code' => 401]));

        $this->expectException(AuthenticationException::class);

        $converter->convert($result);
    }

    public function testThrowsRateLimitExceededExceptionWithRetryAfter()
    {
        [$converter, $result] = $this->request('speech/tts', new MockResponse('Too many requests', ['http_code' => 429, 'response_headers' => ['retry-after' => '12']]));

        try {
            $converter->convert($result);
            $this->fail('A RateLimitExceededException should have been thrown.');
        } catch (RateLimitExceededException $exception) {
            $this->assertSame(12, $exception->getRetryAfter());
        }
    }

    public function testThrowsRuntimeExceptionOnOtherErrors()
    {
        [$converter, $result] = $this->request('speech/tts', new MockResponse('Custom voice limit reached', ['http_code' => 409]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 409 returned for "https://api.gradium.ai/api/speech/tts": Custom voice limit reached');

        $converter->convert($result);
    }

    public function testThrowsOnUnsupportedEndpoint()
    {
        [$converter, $result] = $this->request('voices/', new JsonMockResponse([]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported Gradium endpoint "/api/voices/".');

        $converter->convert($result);
    }

    /**
     * @return array{GradiumResultConverter, RawHttpResult}
     */
    private function request(string $path, MockResponse $response): array
    {
        $httpClient = new MockHttpClient($response, 'https://api.gradium.ai/api/');

        return [new GradiumResultConverter($httpClient), new RawHttpResult($httpClient->request('POST', $path))];
    }
}
