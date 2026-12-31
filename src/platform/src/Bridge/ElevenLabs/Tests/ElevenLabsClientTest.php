<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\ElevenLabs\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\ElevenLabs\Contract\AudioNormalizer;
use Symfony\AI\Platform\Bridge\ElevenLabs\ElevenLabs;
use Symfony\AI\Platform\Bridge\ElevenLabs\ElevenLabsClient;
use Symfony\AI\Platform\Bridge\ElevenLabs\Factory;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ElevenLabsClientTest extends TestCase
{
    public function testSupportsModel()
    {
        $client = new ElevenLabsClient(new MockHttpClient());

        $this->assertTrue($client->supports(new ElevenLabs('eleven_multilingual_v2')));
        $this->assertFalse($client->supports(new Model('any-model')));
    }

    public function testClientCannotPerformWithInvalidModel()
    {
        $mockHttpClient = new MockHttpClient([
            new JsonMockResponse([
                [
                    'model_id' => 'bar',
                    'can_do_text_to_speech' => false,
                    'can_do_voice_conversion' => false,
                ],
            ]),
            new JsonMockResponse([]),
        ], 'https://api.elevenlabs.io/v1/');

        $client = new ElevenLabsClient($mockHttpClient);

        $payload = (new AudioNormalizer())->normalize(Audio::fromFile(\dirname(__DIR__, 6).'/fixtures/audio.mp3'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The model "foo" does not support text-to-speech or speech-to-text, please check the model information.');
        $this->expectExceptionCode(0);
        $client->request(new ElevenLabs('foo'), $payload);
    }

    public function testClientCannotPerformSpeechToTextRequestWithInvalidPayload()
    {
        $client = new ElevenLabsClient(new MockHttpClient());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Payload must be an array for speech-to-text request, got "string".');
        $this->expectExceptionCode(0);
        $client->request(new ElevenLabs('eleven_multilingual_v2', [Capability::SPEECH_TO_TEXT]), 'foo');
    }

    public function testClientCannotPerformSpeechToTextRequestWithPathInRawPayload()
    {
        $client = new ElevenLabsClient(new MockHttpClient());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Input audio must be an array with a "file" resource for speech-to-text request, use an "Audio" created with "Audio::fromFile()".');
        $client->request(new ElevenLabs('scribe_v1', [Capability::SPEECH_TO_TEXT]), [
            'type' => 'input_audio',
            'input_audio' => [
                'path' => \dirname(__DIR__, 6).'/fixtures/audio.mp3',
                'format' => 'mp3',
            ],
        ]);
    }

    public function testClientCanPerformSpeechToTextRequest()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): JsonMockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.elevenlabs.io/v1/speech-to-text', $url);

            return new JsonMockResponse([
                'text' => 'foo',
            ]);
        }, 'https://api.elevenlabs.io/v1/');

        $client = new ElevenLabsClient($httpClient);

        $payload = (new AudioNormalizer())->normalize(Audio::fromFile(\dirname(__DIR__, 6).'/fixtures/audio.mp3'));

        $client->request(new ElevenLabs('scribe_v1', [
            Capability::INPUT_AUDIO,
            Capability::OUTPUT_TEXT,
            Capability::SPEECH_TO_TEXT,
        ]), $payload);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testClientCanPerformSpeechToTextRequestWithExperimentalModel()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): JsonMockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.elevenlabs.io/v1/speech-to-text', $url);

            return new JsonMockResponse([
                'text' => 'foo',
            ]);
        }, 'https://api.elevenlabs.io/v1/');

        $client = new ElevenLabsClient($httpClient);

        $payload = (new AudioNormalizer())->normalize(Audio::fromFile(\dirname(__DIR__, 6).'/fixtures/audio.mp3'));

        $client->request(new ElevenLabs('scribe_v1_experimental', [
            Capability::INPUT_AUDIO,
            Capability::OUTPUT_TEXT,
            Capability::SPEECH_TO_TEXT,
        ]), $payload);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testClientCanPerformSpeechToTextRequestWithOptions()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.elevenlabs.io/v1/speech-to-text', $url);

            $body = '';
            $readChunk = $options['body'];
            while ('' !== $chunk = $readChunk(8192)) {
                $body .= $chunk;
            }

            $this->assertStringContainsString('Content-Disposition: form-data; name="model_id"', $body);
            $this->assertStringContainsString('Content-Disposition: form-data; name="language_code"', $body);
            $this->assertStringContainsString("language_code\"\r\n\r\npl\r\n", $body);
            $this->assertStringContainsString('Content-Disposition: form-data; name="diarize"', $body);
            $this->assertStringContainsString("diarize\"\r\n\r\ntrue\r\n", $body);
            $this->assertStringContainsString('Content-Disposition: form-data; name="tag_audio_events"', $body);
            $this->assertStringContainsString("tag_audio_events\"\r\n\r\nfalse\r\n", $body);
            $this->assertStringContainsString('Content-Disposition: form-data; name="num_speakers"', $body);
            $this->assertStringContainsString("num_speakers\"\r\n\r\n1\r\n", $body);
            $this->assertStringContainsString('Content-Disposition: form-data; name="timestamps_granularity"', $body);
            $this->assertStringContainsString("timestamps_granularity\"\r\n\r\nword\r\n", $body);
            $this->assertStringContainsString('Content-Disposition: form-data; name="additional_formats"', $body);
            $this->assertStringContainsString('{"format":"srt","include_timestamps":true}', $body);
            $this->assertMatchesRegularExpression('{Content-Type: audio/mpeg\r\n(?:[^\r\n]+\r\n)*Content-Disposition: form-data; name="?file"?; filename="?audio\.mp3"?\r\n}', $body);

            return new JsonMockResponse([
                'text' => 'foo',
            ]);
        }, 'https://api.elevenlabs.io/v1/');

        $client = new ElevenLabsClient($httpClient);

        $payload = (new AudioNormalizer())->normalize(Audio::fromFile(\dirname(__DIR__, 6).'/fixtures/audio.mp3'));

        $client->request(new ElevenLabs('scribe_v2', [
            Capability::INPUT_AUDIO,
            Capability::OUTPUT_TEXT,
            Capability::SPEECH_TO_TEXT,
        ]), $payload, [
            PlatformOptions::PROVIDER_OPTIONS => [
                'language_code' => 'pl',
                'tag_audio_events' => false,
                'num_speakers' => 1,
                'diarize' => true,
                'timestamps_granularity' => 'word',
                'additional_formats' => [
                    ['format' => 'srt', 'include_timestamps' => true],
                ],
            ],
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testClientSendsEachItemOfAListOfScalarsAsItsOwnSpeechToTextField()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $body = '';
            $readChunk = $options['body'];
            while ('' !== $chunk = $readChunk(8192)) {
                $body .= $chunk;
            }

            $this->assertSame(2, substr_count($body, 'Content-Disposition: form-data; name="keyterms"'));
            $this->assertStringContainsString("keyterms\"\r\n\r\nSymfony\r\n", $body);
            $this->assertStringContainsString("keyterms\"\r\n\r\nFabien Potencier\r\n", $body);
            $this->assertStringNotContainsString('["Symfony","Fabien Potencier"]', $body);
            $this->assertSame(1, substr_count($body, 'Content-Disposition: form-data; name="additional_formats"'));
            $this->assertStringContainsString('[{"format":"srt","include_timestamps":true}]', $body);

            return new JsonMockResponse([
                'text' => 'foo',
            ]);
        }, 'https://api.elevenlabs.io/v1/');

        $client = new ElevenLabsClient($httpClient);

        $payload = (new AudioNormalizer())->normalize(Audio::fromFile(\dirname(__DIR__, 6).'/fixtures/audio.mp3'));

        $client->request(new ElevenLabs('scribe_v2', [
            Capability::INPUT_AUDIO,
            Capability::OUTPUT_TEXT,
            Capability::SPEECH_TO_TEXT,
        ]), $payload, [
            PlatformOptions::PROVIDER_OPTIONS => [
                'keyterms' => ['Symfony', 'Fabien Potencier'],
                'additional_formats' => [
                    ['format' => 'srt', 'include_timestamps' => true],
                ],
            ],
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testInvokeOptionOverridesModelDefaultOptionForSpeechToText()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.elevenlabs.io/v1/speech-to-text', $url);

            $body = '';
            $readChunk = $options['body'];
            while ('' !== $chunk = $readChunk(8192)) {
                $body .= $chunk;
            }

            // Framework convention: Provider::invoke() merges options as
            // array_merge($model->getOptions(), $options), so an option passed at
            // invoke time must win over the same key configured as a model default.
            // Here "pl" is the invoke-time value and "de" the model default.
            $this->assertStringContainsString("language_code\"\r\n\r\npl\r\n", $body);
            $this->assertStringNotContainsString("language_code\"\r\n\r\nde\r\n", $body);

            return new JsonMockResponse([
                'text' => 'foo',
            ]);
        }, 'https://api.elevenlabs.io/v1/');

        $platform = Factory::createPlatform('https://api.elevenlabs.io/v1/', 'sk-test', $httpClient);

        $model = new ElevenLabs('scribe_v2', [
            Capability::INPUT_AUDIO,
            Capability::OUTPUT_TEXT,
            Capability::SPEECH_TO_TEXT,
        ], [
            PlatformOptions::PROVIDER_OPTIONS => ['language_code' => 'de'],
        ]);

        $result = $platform->invoke($model, Audio::fromFile(\dirname(__DIR__, 6).'/fixtures/audio.mp3'), [
            PlatformOptions::PROVIDER_OPTIONS => ['language_code' => 'pl'],
        ]);
        $result->asText();

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testInvokeOptionOverridesModelDefaultOptionForTextToSpeech()
    {
        $audioFixture = Audio::fromFile(\dirname(__DIR__, 6).'/fixtures/audio.mp3');

        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($audioFixture): MockResponse {
            $this->assertSame('POST', $method);
            $body = json_decode($options['body'], true);

            // Framework convention: Provider::invoke() merges options as
            // array_merge($model->getOptions(), $options), so an option passed at
            // invoke time must win over the same key configured as a model default.
            $this->assertSame([
                'stability' => 0.9,
            ], $body['voice_settings']);

            return new MockResponse($audioFixture->asBinary());
        }, 'https://api.elevenlabs.io/v1/');

        $platform = Factory::createPlatform('https://api.elevenlabs.io/v1/', 'sk-test', $httpClient);

        $model = new ElevenLabs('eleven_multilingual_v2', [Capability::TEXT_TO_SPEECH], [
            PlatformOptions::PROVIDER_OPTIONS => [
                'voice' => 'Dslrhjl3ZpzrctukrQSN',
                'voice_settings' => ['stability' => 0.1],
            ],
        ]);

        $result = $platform->invoke($model, 'foo', [
            PlatformOptions::PROVIDER_OPTIONS => ['voice_settings' => ['stability' => 0.9]],
        ]);
        $result->asBinary();

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testClientCannotPerformTextToSpeechRequestWithoutValidPayload()
    {
        $mockHttpClient = new MockHttpClient([
            new JsonMockResponse([]),
        ], 'https://api.elevenlabs.io/v1/');

        $client = new ElevenLabsClient($mockHttpClient);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The payload must contain a "text" key');
        $this->expectExceptionCode(0);
        $client->request(new ElevenLabs('eleven_multilingual_v2', [Capability::TEXT_TO_SPEECH], [
            PlatformOptions::PROVIDER_OPTIONS => ['voice' => 'Dslrhjl3ZpzrctukrQSN'],
        ]), []);
    }

    public function testClientCanPerformTextToSpeechRequest()
    {
        $payload = Audio::fromFile(\dirname(__DIR__, 6).'/fixtures/audio.mp3');

        $httpClient = new MockHttpClient(function (string $method, string $url) use ($payload): MockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.elevenlabs.io/v1/text-to-speech/Dslrhjl3ZpzrctukrQSN', $url);

            return new MockResponse($payload->asBinary());
        }, 'https://api.elevenlabs.io/v1/');

        $client = new ElevenLabsClient($httpClient);

        $client->request(new ElevenLabs('eleven_multilingual_v2', [Capability::TEXT_TO_SPEECH], [
            PlatformOptions::PROVIDER_OPTIONS => ['voice' => 'Dslrhjl3ZpzrctukrQSN'],
        ]), [
            'text' => 'foo',
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testClientCanPerformTextToSpeechRequestWithStringPayload()
    {
        $audioFixture = Audio::fromFile(\dirname(__DIR__, 6).'/fixtures/audio.mp3');

        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($audioFixture): MockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.elevenlabs.io/v1/text-to-speech/Dslrhjl3ZpzrctukrQSN', $url);
            $body = json_decode($options['body'], true);
            $this->assertSame('foo', $body['text']);

            return new MockResponse($audioFixture->asBinary());
        }, 'https://api.elevenlabs.io/v1/');

        $client = new ElevenLabsClient($httpClient);

        $client->request(new ElevenLabs('eleven_multilingual_v2', [Capability::TEXT_TO_SPEECH], [
            PlatformOptions::PROVIDER_OPTIONS => ['voice' => 'Dslrhjl3ZpzrctukrQSN'],
        ]), 'foo');

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testClientCanPerformTextToSpeechRequestWhenVoiceKeyIsProvidedAsRequestOption()
    {
        $payload = Audio::fromFile(\dirname(__DIR__, 6).'/fixtures/audio.mp3');

        $httpClient = new MockHttpClient(function (string $method, string $url) use ($payload): MockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.elevenlabs.io/v1/text-to-speech/Dslrhjl3ZpzrctukrQSN', $url);

            return new MockResponse($payload->asBinary());
        }, 'https://api.elevenlabs.io/v1/');

        $client = new ElevenLabsClient($httpClient);

        $client->request(new ElevenLabs('eleven_multilingual_v2', [Capability::TEXT_TO_SPEECH]), [
            'text' => 'foo',
        ], [
            PlatformOptions::PROVIDER_OPTIONS => ['voice' => 'Dslrhjl3ZpzrctukrQSN'],
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testClientCanPerformTextToSpeechRequestAsStream()
    {
        $payload = Audio::fromFile(\dirname(__DIR__, 6).'/fixtures/audio.mp3');

        $httpClient = new MockHttpClient(function (string $method, string $url) use ($payload): MockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.elevenlabs.io/v1/text-to-speech/Dslrhjl3ZpzrctukrQSN/stream', $url);

            return new MockResponse($payload->asBinary());
        }, 'https://api.elevenlabs.io/v1/');

        $client = new ElevenLabsClient($httpClient);

        $result = $client->request(new ElevenLabs('eleven_multilingual_v2', [Capability::TEXT_TO_SPEECH], [
            PlatformOptions::STREAM => true,
            PlatformOptions::PROVIDER_OPTIONS => ['voice' => 'Dslrhjl3ZpzrctukrQSN'],
        ]), [
            'text' => 'foo',
        ]);

        $this->assertInstanceOf(RawHttpResult::class, $result);
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testClientCanPerformTextToSpeechRequestAsStreamVoiceKeyIsProvidedAsRequestOption()
    {
        $payload = Audio::fromFile(\dirname(__DIR__, 6).'/fixtures/audio.mp3');

        $httpClient = new MockHttpClient(function (string $method, string $url) use ($payload): MockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.elevenlabs.io/v1/text-to-speech/Dslrhjl3ZpzrctukrQSN/stream', $url);

            return new MockResponse($payload->asBinary());
        }, 'https://api.elevenlabs.io/v1/');

        $client = new ElevenLabsClient($httpClient);

        $result = $client->request(new ElevenLabs('eleven_multilingual_v2', [Capability::TEXT_TO_SPEECH]), [
            'text' => 'foo',
        ], [
            PlatformOptions::STREAM => true,
            PlatformOptions::PROVIDER_OPTIONS => ['voice' => 'Dslrhjl3ZpzrctukrQSN'],
        ]);

        $this->assertInstanceOf(RawHttpResult::class, $result);
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testClientCanPerformTextToSpeechRequestWithExtraApiOptions()
    {
        $payload = Audio::fromFile(\dirname(__DIR__, 6).'/fixtures/audio.mp3');

        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($payload) {
            $this->assertSame('POST', $method);
            $this->assertArrayHasKey('body', $options);
            $body = json_decode($options['body'], true);
            $this->assertArrayHasKey('voice_settings', $body);
            $this->assertArrayNotHasKey('voice', $body);
            $this->assertArrayNotHasKey('stream', $body);
            $this->assertSame([
                'stability' => 0.5,
                'use_speaker_boost' => 1,
                'similarity_boost' => 0.7,
                'style' => 0.2,
                'speed' => 1.2,
            ], $body['voice_settings']);

            return new MockResponse($payload->asBinary());
        }, 'https://api.elevenlabs.io/v1/');

        $client = new ElevenLabsClient($httpClient);

        $client->request(new ElevenLabs('eleven_multilingual_v2', [Capability::TEXT_TO_SPEECH]), [
            'text' => 'foo',
        ], [
            PlatformOptions::PROVIDER_OPTIONS => [
                'voice' => 'Dslrhjl3ZpzrctukrQSN',
                'voice_settings' => [
                    'stability' => 0.5,
                    'use_speaker_boost' => 1,
                    'similarity_boost' => 0.7,
                    'style' => 0.2,
                    'speed' => 1.2,
                ],
            ],
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testHttpOptionsAreSentWithTheRequest()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame(30.0, $options['max_duration']);
            $this->assertSame([
                'text' => 'foo',
                'model_id' => 'eleven_multilingual_v2',
            ], json_decode($options['body'], true));

            return new MockResponse('audio');
        }, 'https://api.elevenlabs.io/v1/');

        $client = new ElevenLabsClient($httpClient);

        $client->request(new ElevenLabs('eleven_multilingual_v2', [Capability::TEXT_TO_SPEECH]), [
            'text' => 'foo',
        ], [
            'http_options' => ['max_duration' => 30, 'json' => ['overridden' => true]],
            PlatformOptions::PROVIDER_OPTIONS => [
                'voice' => 'Dslrhjl3ZpzrctukrQSN',
            ],
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }
}
