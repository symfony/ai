<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\OpenAi\Tests\TextToSpeech;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\OpenAi\TextToSpeech;
use Symfony\AI\Platform\Bridge\OpenAi\TextToSpeech\ModelClient;
use Symfony\AI\Platform\Bridge\OpenAi\TextToSpeech\ResultConverter;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface as HttpResponse;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ModelClientTest extends TestCase
{
    public function testSupportsTextToSpeechModel()
    {
        $converter = new ResultConverter();
        $model = new TextToSpeech('tts-1');

        $this->assertTrue($converter->supports($model));
    }

    public function testDoesntSupportOtherModels()
    {
        $converter = new ResultConverter();
        $model = new Model('test-model');

        $this->assertFalse($converter->supports($model));
    }

    public function testHappyCase()
    {
        $resultCallback = static function (string $method, string $url, array $options): HttpResponse {
            self::assertSame('POST', $method);
            self::assertSame('https://api.openai.com/v1/audio/speech', $url);
            self::assertSame('Authorization: Bearer sk-api-key', $options['normalized_headers']['authorization'][0]);
            $expectedBody = '{"voice":"alloy","instruction":"Speak like a pirate","model":"tts-1","input":"Hello World!"}';
            self::assertSame($expectedBody, $options['body']);

            return new MockResponse();
        };
        $httpClient = new MockHttpClient([$resultCallback]);
        $modelClient = new ModelClient($httpClient, 'sk-api-key');
        $modelClient->request(new TextToSpeech('tts-1'), 'Hello World!', [
            PlatformOptions::PROVIDER_OPTIONS => [
                'voice' => 'alloy',
                'instruction' => 'Speak like a pirate',
            ],
        ]);
    }

    public function testHappyCaseWithArrayPayload()
    {
        $resultCallback = static function (string $method, string $url, array $options): HttpResponse {
            self::assertSame('POST', $method);
            self::assertSame('https://api.openai.com/v1/audio/speech', $url);
            $body = json_decode($options['body'], true);
            self::assertSame('Hello World!', $body['input']);
            self::assertSame('tts-1', $body['model']);

            return new MockResponse();
        };
        $httpClient = new MockHttpClient([$resultCallback]);
        $modelClient = new ModelClient($httpClient, 'sk-api-key');
        $modelClient->request(new TextToSpeech('tts-1'), ['text' => 'Hello World!'], [
            PlatformOptions::PROVIDER_OPTIONS => [
                'voice' => 'alloy',
            ],
        ]);
    }

    public function testFailsWithoutVoiceOption()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "voice" option is required for TextToSpeech requests.');

        $httpClient = new MockHttpClient();
        $modelClient = new ModelClient($httpClient, 'sk-api-key');
        $modelClient->request(new TextToSpeech('tts-1'), 'Hello World!', [
            PlatformOptions::PROVIDER_OPTIONS => [
                'instruction' => 'Speak like a pirate',
            ],
        ]);
    }

    public function testFailsWithStreamingOptions()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Streaming text to speech results is not supported yet.');

        $httpClient = new MockHttpClient();
        $modelClient = new ModelClient($httpClient, 'sk-api-key');
        $modelClient->request(new TextToSpeech('tts-1'), 'Hello World!', [
            PlatformOptions::STREAM => true,
            PlatformOptions::PROVIDER_OPTIONS => [
                'voice' => 'alloy',
            ],
        ]);
    }

    public function testHttpOptionsAreSentWithTheRequest()
    {
        $resultCallback = static function (string $method, string $url, array $options): HttpResponse {
            self::assertSame(30.0, $options['max_duration']);
            self::assertSame('{"voice":"alloy","model":"tts-1","input":"Hello World!"}', $options['body']);

            return new MockResponse();
        };
        $httpClient = new MockHttpClient([$resultCallback]);
        $modelClient = new ModelClient($httpClient, 'sk-api-key');
        $modelClient->request(new TextToSpeech('tts-1'), 'Hello World!', ['http_options' => ['max_duration' => 30, 'json' => 'overridden'], PlatformOptions::PROVIDER_OPTIONS => ['voice' => 'alloy']]);
    }

    public function testItSendsATopLevelResponseFormat()
    {
        $resultCallback = static function (string $method, string $url, array $options): HttpResponse {
            self::assertSame('{"response_format":"wav","voice":"alloy","model":"tts-1","input":"Hello World!"}', $options['body']);

            return new MockResponse();
        };
        $httpClient = new MockHttpClient([$resultCallback]);
        $modelClient = new ModelClient($httpClient, 'sk-api-key');
        $modelClient->request(new TextToSpeech('tts-1'), 'Hello World!', [
            PlatformOptions::RESPONSE_FORMAT => 'wav',
            PlatformOptions::PROVIDER_OPTIONS => [
                'voice' => 'alloy',
            ],
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }
}
