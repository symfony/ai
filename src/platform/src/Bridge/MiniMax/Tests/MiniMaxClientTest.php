<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\MiniMax\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\MiniMax\MiniMax;
use Symfony\AI\Platform\Bridge\MiniMax\MiniMaxClient;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 */
final class MiniMaxClientTest extends TestCase
{
    public function testItSeparatesTheThinkingOfThinkingModels()
    {
        $bodies = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies): MockResponse {
            $bodies[] = json_decode($options['body'], true);

            return new MockResponse();
        });
        $client = new MiniMaxClient($httpClient, 'key');
        $model = new MiniMax('MiniMax-M3', [Capability::INPUT_MESSAGES, Capability::THINKING]);

        $client->request($model, ['messages' => []]);
        $client->request($model, ['messages' => []], [PlatformOptions::PROVIDER_OPTIONS => ['reasoning_split' => false]]);
        $client->request(new MiniMax('text-only', [Capability::INPUT_MESSAGES]), ['messages' => []]);

        $this->assertTrue($bodies[0]['reasoning_split']);
        $this->assertFalse($bodies[1]['reasoning_split']);
        $this->assertArrayNotHasKey('reasoning_split', $bodies[2]);
    }

    public function testItRequestsTheTokenUsageOfStreams()
    {
        $bodies = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies): MockResponse {
            $bodies[] = json_decode($options['body'], true);

            return new MockResponse();
        });
        $client = new MiniMaxClient($httpClient, 'key');
        $model = new MiniMax('MiniMax-M4', [Capability::INPUT_MESSAGES]);

        $client->request($model, ['messages' => []], ['stream' => true]);
        $client->request($model, ['messages' => []], ['stream' => true, PlatformOptions::PROVIDER_OPTIONS => ['stream_options' => ['include_usage' => false]]]);
        $client->request($model, ['messages' => []]);

        $this->assertTrue($bodies[0]['stream_options']['include_usage']);
        $this->assertFalse($bodies[1]['stream_options']['include_usage']);
        $this->assertArrayNotHasKey('stream_options', $bodies[2]);
    }

    public function testItSupportsMiniMaxModels()
    {
        $client = new MiniMaxClient(new MockHttpClient(), 'key');

        $this->assertTrue($client->supports(new MiniMax('MiniMax-M3', [Capability::INPUT_MESSAGES])));
    }

    public function testItThrowsWhenTextPayloadIsNotAnArray()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The payload is not an array, given "string".');

        $client = new MiniMaxClient(new MockHttpClient(), 'key');
        $client->request(new MiniMax('MiniMax-M3', [Capability::INPUT_MESSAGES]), 'foo');
    }

    public function testItThrowsForUnsupportedModel()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "foo" model is not supported.');

        $client = new MiniMaxClient(new MockHttpClient(), 'key');
        $client->request(new MiniMax('foo', []), 'bar');
    }

    public function testItGeneratesText()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.minimax.io/v1/chat/completions', $url);

            $body = json_decode($options['body'], true);
            $this->assertSame('MiniMax-M3', $body['model']);
            $this->assertSame([['role' => 'user', 'content' => 'foo']], $body['messages']);

            return new JsonMockResponse([]);
        });

        $client = new MiniMaxClient($httpClient, 'key');
        $client->request(new MiniMax('MiniMax-M3', [Capability::INPUT_MESSAGES]), [
            'messages' => [['role' => 'user', 'content' => 'foo']],
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testHttpOptionsAreSentWithTheRequest()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame(30.0, $options['max_duration']);
            $this->assertSame(['model' => 'MiniMax-M3', 'messages' => [['role' => 'user', 'content' => 'foo']]], json_decode($options['body'], true));

            return new JsonMockResponse([]);
        });

        $client = new MiniMaxClient($httpClient, 'key');
        $client->request(new MiniMax('MiniMax-M3', [Capability::INPUT_MESSAGES]), [
            'messages' => [['role' => 'user', 'content' => 'foo']],
        ], ['http_options' => ['max_duration' => 30, 'body' => 'overridden']]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItGeneratesTextAsStream()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $body = json_decode($options['body'], true);
            $this->assertTrue($body['stream']);

            return new JsonMockResponse([]);
        });

        $client = new MiniMaxClient($httpClient, 'key');
        $client->request(new MiniMax('MiniMax-M3', [Capability::INPUT_MESSAGES]), [
            'messages' => [['role' => 'user', 'content' => 'foo']],
        ], [
            PlatformOptions::STREAM => true,
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItGeneratesSpeech()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('https://api.minimax.io/v1/t2a_v2', $url);

            $body = json_decode($options['body'], true);
            $this->assertSame('speech-2.6-hd', $body['model']);
            $this->assertSame('Hello world', $body['text']);
            $this->assertSame('hex', $body['output_format']);

            return new JsonMockResponse([]);
        });

        $client = new MiniMaxClient($httpClient, 'key');
        $client->request(new MiniMax('speech-2.6-hd', [Capability::TEXT_TO_SPEECH]), 'Hello world');

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItGeneratesSpeechFromNormalizedTextPayload()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('https://api.minimax.io/v1/t2a_v2', $url);

            $body = json_decode($options['body'], true);
            $this->assertSame('Hello world', $body['text']);

            return new JsonMockResponse([]);
        });

        $client = new MiniMaxClient($httpClient, 'key');
        $client->request(new MiniMax('speech-2.6-hd', [Capability::TEXT_TO_SPEECH]), [
            'type' => 'text',
            'text' => 'Hello world',
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItThrowsWhenSpeechPayloadHasNoText()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The payload must be a string or contain a "text" key.');

        $client = new MiniMaxClient(new MockHttpClient(), 'key');
        $client->request(new MiniMax('speech-2.6-hd', [Capability::TEXT_TO_SPEECH]), [
            'type' => 'text',
        ]);
    }

    public function testItGeneratesSpeechAsynchronously()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('https://api.minimax.io/v1/t2a_async_v2', $url);

            $body = json_decode($options['body'], true);
            $this->assertArrayNotHasKey('async', $body);

            return new JsonMockResponse([]);
        });

        $client = new MiniMaxClient($httpClient, 'key');
        $client->request(new MiniMax('speech-2.6-hd', [Capability::TEXT_TO_SPEECH, Capability::TEXT_TO_SPEECH_ASYNC]), 'Hello world', [
            PlatformOptions::PROVIDER_OPTIONS => ['async' => true],
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItGeneratesImage()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('https://api.minimax.io/v1/image_generation', $url);

            $body = json_decode($options['body'], true);
            $this->assertSame('image-01', $body['model']);
            $this->assertSame('A cat', $body['prompt']);
            $this->assertSame('base64', $body['response_format']);

            return new JsonMockResponse([]);
        });

        $client = new MiniMaxClient($httpClient, 'key');
        $client->request(new MiniMax('image-01', [Capability::TEXT_TO_IMAGE]), 'A cat');

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItSendsTopLevelResponseFormatForImages()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $body = json_decode($options['body'], true);
            $this->assertSame('url', $body['response_format']);

            return new JsonMockResponse([]);
        });

        $client = new MiniMaxClient($httpClient, 'key');
        $client->request(new MiniMax('image-01', [Capability::TEXT_TO_IMAGE]), 'A cat', [
            PlatformOptions::RESPONSE_FORMAT => 'url',
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testProviderResponseFormatWinsForImages()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $body = json_decode($options['body'], true);
            $this->assertSame('base64', $body['response_format']);

            return new JsonMockResponse([]);
        });

        $client = new MiniMaxClient($httpClient, 'key');
        $client->request(new MiniMax('image-01', [Capability::TEXT_TO_IMAGE]), 'A cat', [
            PlatformOptions::RESPONSE_FORMAT => 'url',
            PlatformOptions::PROVIDER_OPTIONS => ['response_format' => 'base64'],
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItRequiresLyricsToGenerateMusic()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "lyrics" option is required when generating music.');

        $client = new MiniMaxClient(new MockHttpClient(), 'key');
        $client->request(new MiniMax('music-1.5', [Capability::MUSIC]), 'An upbeat pop song');
    }

    public function testItGeneratesMusic()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('https://api.minimax.io/v1/music_generation', $url);

            $body = json_decode($options['body'], true);
            $this->assertSame('music-1.5', $body['model']);
            $this->assertSame('An upbeat pop song', $body['prompt']);
            $this->assertSame('la la la', $body['lyrics']);

            return new JsonMockResponse([]);
        });

        $client = new MiniMaxClient($httpClient, 'key');
        $client->request(new MiniMax('music-1.5', [Capability::MUSIC]), 'An upbeat pop song', [
            PlatformOptions::PROVIDER_OPTIONS => ['lyrics' => 'la la la'],
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItGeneratesVideo()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('https://api.minimax.io/v1/video_generation', $url);

            $body = json_decode($options['body'], true);
            $this->assertSame('MiniMax-Hailuo-02', $body['model']);
            $this->assertSame('A cat playing piano', $body['prompt']);

            return new JsonMockResponse([]);
        });

        $client = new MiniMaxClient($httpClient, 'key');
        $client->request(new MiniMax('MiniMax-Hailuo-02', [Capability::TEXT_TO_VIDEO]), 'A cat playing piano');

        $this->assertSame(1, $httpClient->getRequestsCount());
    }
}
