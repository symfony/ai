<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Deepgram\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Deepgram\Contract\AudioNormalizer;
use Symfony\AI\Platform\Bridge\Deepgram\Deepgram;
use Symfony\AI\Platform\Bridge\Deepgram\DeepgramClient;
use Symfony\AI\Platform\Bridge\Deepgram\DeepgramResultConverter;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\BadRequestException;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class DeepgramClientTest extends TestCase
{
    public function testSupportsOnlyDeepgramModel()
    {
        $client = new DeepgramClient(new MockHttpClient());

        $this->assertTrue($client->supports(new Deepgram('nova-3', [Capability::SPEECH_TO_TEXT])));
        $this->assertFalse($client->supports(new Model('gpt-4')));
    }

    public function testClientCannotPerformActionUsingUnsupportedClient()
    {
        $client = new DeepgramClient(new MockHttpClient());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The model "foo" is not supported, please check the Deepgram API.');
        $client->request(new Deepgram('foo', [Capability::INPUT_IMAGE]), []);
    }

    public function testTextToSpeechSendsModelAsQueryParamAndTextInBody()
    {
        $capturedMethod = '';
        $capturedUrl = '';
        $capturedBody = '';
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedMethod, &$capturedUrl, &$capturedBody) {
            $capturedMethod = $method;
            $capturedUrl = $url;
            $body = $options['body'] ?? '';
            $capturedBody = \is_string($body) ? $body : '';

            return new MockResponse('binary-mp3-payload', ['response_headers' => ['content-type' => 'audio/mpeg']]);
        }, 'https://api.deepgram.com/v1/');

        $client = new DeepgramClient($httpClient);
        $client->request(new Deepgram('aura-2-thalia-en', [Capability::TEXT_TO_SPEECH]), ['text' => 'Hello']);

        $this->assertSame('POST', $capturedMethod);
        $this->assertSame('/v1/speak', parse_url($capturedUrl, \PHP_URL_PATH));
        $this->assertStringContainsString('model=aura-2-thalia-en', $capturedUrl);
        $this->assertSame('{"text":"Hello"}', $capturedBody);
    }

    public function testTextToSpeechForwardsExtraOptionsAsQueryParams()
    {
        $capturedUrl = '';
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$capturedUrl) {
            $capturedUrl = $url;

            return new MockResponse('audio');
        }, 'https://api.deepgram.com/v1/');

        $client = new DeepgramClient($httpClient);
        $client->request(
            new Deepgram('aura-2-thalia-en', [Capability::TEXT_TO_SPEECH]),
            ['text' => 'Hi'],
            [PlatformOptions::PROVIDER_OPTIONS => ['encoding' => 'linear16', 'sample_rate' => 24000]]
        );

        $this->assertStringContainsString('encoding=linear16', $capturedUrl);
        $this->assertStringContainsString('sample_rate=24000', $capturedUrl);
    }

    public function testStreamOptionIsNotForwardedToTheApi()
    {
        $capturedUrl = '';
        $capturedBuffer = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedUrl, &$capturedBuffer) {
            $capturedUrl = $url;
            $capturedBuffer = $options['buffer'] ?? null;

            return new MockResponse('audio');
        }, 'https://api.deepgram.com/v1/');

        $client = new DeepgramClient($httpClient);
        $client->request(
            new Deepgram('aura-2-thalia-en', [Capability::TEXT_TO_SPEECH]),
            ['text' => 'Hi'],
            [PlatformOptions::STREAM => true, PlatformOptions::PROVIDER_OPTIONS => ['encoding' => 'linear16']],
        );

        $this->assertStringContainsString('encoding=linear16', $capturedUrl);
        $this->assertStringNotContainsString('stream', $capturedUrl);
        $this->assertInstanceOf(\Closure::class, $capturedBuffer);
        $this->assertFalse($capturedBuffer(['content-type' => ['audio/mpeg']]));
        $this->assertTrue($capturedBuffer(['content-type' => ['application/json']]));
    }

    public function testSpeechToTextStreamsAudioFromPath()
    {
        $capturedMethod = '';
        $capturedUrl = '';
        $capturedBody = null;
        $contentTypeHeader = '';
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedMethod, &$capturedUrl, &$capturedBody, &$contentTypeHeader) {
            $capturedMethod = $method;
            $capturedUrl = $url;
            $capturedBody = $options['body'] ?? null;
            $headers = $options['headers'] ?? [];
            if (\is_array($headers)) {
                foreach ($headers as $header) {
                    if (\is_string($header) && str_starts_with(strtolower($header), 'content-type:')) {
                        $contentTypeHeader = $header;
                        break;
                    }
                }
            }

            return new MockResponse('{"results":{"channels":[{"alternatives":[{"transcript":"hello"}]}]}}');
        }, 'https://api.deepgram.com/v1/');

        $payload = (new AudioNormalizer())->normalize(Audio::fromFile(__DIR__.'/Fixtures/audio.mp3'));

        $client = new DeepgramClient($httpClient);
        $client->request(new Deepgram('nova-3', [Capability::SPEECH_TO_TEXT]), $payload);

        $this->assertSame('POST', $capturedMethod);
        $this->assertSame('/v1/listen', parse_url($capturedUrl, \PHP_URL_PATH));
        $this->assertIsResource($capturedBody);
        rewind($capturedBody);
        $this->assertSame((string) file_get_contents(__DIR__.'/Fixtures/audio.mp3'), stream_get_contents($capturedBody));
        $this->assertStringContainsString('audio/mpeg', $contentTypeHeader);
    }

    public function testSpeechToTextFallsBackToDecodedBase64WithoutPath()
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'] ?? null;

            return new MockResponse('{"results":{"channels":[{"alternatives":[{"transcript":"hello"}]}]}}');
        }, 'https://api.deepgram.com/v1/');

        $client = new DeepgramClient($httpClient);
        $client->request(
            new Deepgram('nova-3', [Capability::SPEECH_TO_TEXT]),
            [
                'type' => 'input_audio',
                'input_audio' => ['data' => base64_encode('raw-audio-bytes'), 'format' => 'mp3'],
            ],
        );

        $this->assertSame('raw-audio-bytes', $capturedBody);
    }

    public function testSpeechToTextIgnoresPathInRawPayload()
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'] ?? null;

            return new MockResponse('{"results":{"channels":[{"alternatives":[{"transcript":"hello"}]}]}}');
        }, 'https://api.deepgram.com/v1/');

        $client = new DeepgramClient($httpClient);
        $client->request(
            new Deepgram('nova-3', [Capability::SPEECH_TO_TEXT]),
            [
                'type' => 'input_audio',
                'input_audio' => [
                    'data' => base64_encode('raw-audio-bytes'),
                    'path' => __DIR__.'/Fixtures/audio.mp3',
                    'format' => 'mp3',
                ],
            ],
        );

        $this->assertSame('raw-audio-bytes', $capturedBody);
    }

    public function testSpeechToTextWithUrlInput()
    {
        $capturedMethod = '';
        $capturedUrl = '';
        $capturedBody = '';
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedMethod, &$capturedUrl, &$capturedBody) {
            $capturedMethod = $method;
            $capturedUrl = $url;
            $body = $options['body'] ?? '';
            $capturedBody = \is_string($body) ? $body : '';

            return new MockResponse('{"results":{"channels":[{"alternatives":[{"transcript":"hi"}]}]}}');
        }, 'https://api.deepgram.com/v1/');

        $client = new DeepgramClient($httpClient);
        $client->request(
            new Deepgram('nova-3', [Capability::SPEECH_TO_TEXT]),
            [
                'type' => 'input_audio',
                'input_audio' => ['url' => 'https://example.com/audio.mp3'],
            ],
        );

        $this->assertSame('POST', $capturedMethod);
        $this->assertSame('/v1/listen', parse_url($capturedUrl, \PHP_URL_PATH));
        $this->assertSame('{"url":"https:\/\/example.com\/audio.mp3"}', $capturedBody);
    }

    public function testSpeechToTextRejectsDataUrlScheme()
    {
        $client = new DeepgramClient(new MockHttpClient());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The speech-to-text URL must use "http" or "https" scheme, "data" given.');

        $client->request(
            new Deepgram('nova-3', [Capability::SPEECH_TO_TEXT]),
            [
                'type' => 'input_audio',
                'input_audio' => ['url' => 'data:mp3;base64,AAAA'],
            ],
        );
    }

    public function testSpeechToTextRejectsFileScheme()
    {
        $client = new DeepgramClient(new MockHttpClient());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The speech-to-text URL must use "http" or "https" scheme, "file" given.');

        $client->request(
            new Deepgram('nova-3', [Capability::SPEECH_TO_TEXT]),
            [
                'type' => 'input_audio',
                'input_audio' => ['url' => 'file:///etc/passwd'],
            ],
        );
    }

    public function testSpeechToTextForwardsOptionsAsQueryParams()
    {
        $capturedUrl = '';
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$capturedUrl) {
            $capturedUrl = $url;

            return new MockResponse('{}');
        }, 'https://api.deepgram.com/v1/');

        $payload = (new AudioNormalizer())->normalize(Audio::fromFile(__DIR__.'/Fixtures/audio.mp3'));

        $client = new DeepgramClient($httpClient);
        $client->request(
            new Deepgram('nova-3', [Capability::SPEECH_TO_TEXT]),
            $payload,
            [PlatformOptions::PROVIDER_OPTIONS => ['smart_format' => 'true', 'language' => 'en']],
        );

        $this->assertStringContainsString('smart_format=true', $capturedUrl);
        $this->assertStringContainsString('language=en', $capturedUrl);
        $this->assertStringContainsString('model=nova-3', $capturedUrl);
    }

    public function testHttpOptionsAreSentWithTheRequest()
    {
        $capturedUrl = '';
        $capturedOptions = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedUrl, &$capturedOptions) {
            $capturedUrl = $url;
            $capturedOptions = $options;

            return new MockResponse('audio');
        }, 'https://api.deepgram.com/v1/');

        $client = new DeepgramClient($httpClient);
        $client->request(
            new Deepgram('aura-2-thalia-en', [Capability::TEXT_TO_SPEECH]),
            ['text' => 'Hello'],
            ['http_options' => ['max_duration' => 30, 'body' => 'overridden']],
        );

        $this->assertSame(30.0, $capturedOptions['max_duration']);
        $this->assertSame('{"text":"Hello"}', $capturedOptions['body']);
        $this->assertStringNotContainsString('http_options', $capturedUrl);
    }

    /**
     * @param class-string<\Throwable> $expected
     */
    #[DataProvider('provideErrorStatuses')]
    public function testErrorOfAStreamedRequestKeepsItsReason(int $statusCode, string $expected)
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(['err_msg' => 'Unknown encoding'], ['http_code' => $statusCode]), 'https://api.deepgram.com/v1/');
        $model = new Deepgram('aura-2-thalia-en', [Capability::TEXT_TO_SPEECH]);
        $options = ['stream' => true];

        $result = (new DeepgramClient($httpClient))->request($model, ['text' => 'Hi'], $options);

        $this->expectException($expected);
        $this->expectExceptionMessage('Unknown encoding');

        (new DeepgramResultConverter($httpClient))->convert($result, $options);
    }

    /**
     * @return iterable<string, array{int, class-string<\Throwable>}>
     */
    public static function provideErrorStatuses(): iterable
    {
        yield 'bad request' => [400, BadRequestException::class];
        yield 'rate limit' => [429, RateLimitExceededException::class];
        yield 'server error' => [503, ServerException::class];
    }
}
