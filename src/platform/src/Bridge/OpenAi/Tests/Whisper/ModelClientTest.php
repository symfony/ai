<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\OpenAi\Tests\Whisper;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\OpenAi\Whisper;
use Symfony\AI\Platform\Bridge\OpenAi\Whisper\ModelClient;
use Symfony\AI\Platform\Bridge\OpenAi\Whisper\Task;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ModelClientTest extends TestCase
{
    public function testItThrowsExceptionWhenApiKeyIsEmpty()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The API key must not be empty.');

        new ModelClient(new MockHttpClient(), '');
    }

    #[TestWith(['api-key-without-prefix'])]
    #[TestWith(['pk-api-key'])]
    #[TestWith(['SK-api-key'])]
    #[TestWith(['skapikey'])]
    #[TestWith(['sk api-key'])]
    #[TestWith(['sk'])]
    public function testItThrowsExceptionWhenApiKeyDoesNotStartWithSk(string $invalidApiKey)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The API key must start with "sk-".');

        new ModelClient(new MockHttpClient(), $invalidApiKey);
    }

    public function testItAcceptsValidApiKey()
    {
        $modelClient = new ModelClient(new MockHttpClient(), 'sk-valid-api-key');

        $this->assertInstanceOf(ModelClient::class, $modelClient);
    }

    public function testItSupportsWhisperModel()
    {
        $client = new ModelClient(new MockHttpClient(), 'sk-test-key');
        $this->assertTrue($client->supports(new Whisper('whisper-1')));
    }

    public function testItUsesTranscriptionEndpointByDefault()
    {
        $httpClient = new MockHttpClient([
            static function ($method, $url): MockResponse {
                self::assertSame('POST', $method);
                self::assertSame('https://api.openai.com/v1/audio/transcriptions', $url);

                return new MockResponse('{"text": "Hello World"}');
            },
        ]);

        $client = new ModelClient($httpClient, 'sk-test-key');
        $client->request(new Whisper('whisper-1'), ['file' => 'audio-data']);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItUsesTranscriptionEndpointWhenTaskIsSpecified()
    {
        $httpClient = new MockHttpClient([
            static function ($method, $url): MockResponse {
                self::assertSame('POST', $method);
                self::assertSame('https://api.openai.com/v1/audio/transcriptions', $url);

                return new MockResponse('{"text": "Hello World"}');
            },
        ]);

        $client = new ModelClient($httpClient, 'sk-test-key');
        $client->request(new Whisper('whisper-1'), ['file' => 'audio-data'], [PlatformOptions::PROVIDER_OPTIONS => ['task' => Task::TRANSCRIPTION]]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItUsesTranslationEndpointWhenTaskIsSpecified()
    {
        $httpClient = new MockHttpClient([
            static function ($method, $url): MockResponse {
                self::assertSame('POST', $method);
                self::assertSame('https://api.openai.com/v1/audio/translations', $url);

                return new MockResponse('{"text": "Hello World"}');
            },
        ]);

        $client = new ModelClient($httpClient, 'sk-test-key');
        $client->request(new Whisper('whisper-1'), ['file' => 'audio-data'], [PlatformOptions::PROVIDER_OPTIONS => ['task' => Task::TRANSLATION]]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    #[TestWith(['EU', 'https://eu.api.openai.com/v1/audio/transcriptions'])]
    #[TestWith(['US', 'https://us.api.openai.com/v1/audio/transcriptions'])]
    #[TestWith([null, 'https://api.openai.com/v1/audio/transcriptions'])]
    public function testItUsesCorrectRegionUrlForTranscription(?string $region, string $expectedUrl)
    {
        $httpClient = new MockHttpClient([
            static function ($method, $url) use ($expectedUrl): MockResponse {
                self::assertSame('POST', $method);
                self::assertSame($expectedUrl, $url);

                return new MockResponse('{"text": "Hello World"}');
            },
        ]);

        $client = new ModelClient($httpClient, 'sk-test-key', $region);
        $client->request(new Whisper('whisper-1'), ['file' => 'audio-data']);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    #[TestWith(['EU', 'https://eu.api.openai.com/v1/audio/translations'])]
    #[TestWith(['US', 'https://us.api.openai.com/v1/audio/translations'])]
    #[TestWith([null, 'https://api.openai.com/v1/audio/translations'])]
    public function testItUsesCorrectRegionUrlForTranslation(?string $region, string $expectedUrl)
    {
        $httpClient = new MockHttpClient([
            static function ($method, $url) use ($expectedUrl): MockResponse {
                self::assertSame('POST', $method);
                self::assertSame($expectedUrl, $url);

                return new MockResponse('{"text": "Hello World"}');
            },
        ]);

        $client = new ModelClient($httpClient, 'sk-test-key', $region);
        $client->request(new Whisper('whisper-1'), ['file' => 'audio-data'], [PlatformOptions::PROVIDER_OPTIONS => ['task' => Task::TRANSLATION]]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItSkipsResponseFormatUnlessVerbose()
    {
        $httpClient = new MockHttpClient([
            function (string $method, string $url, array $options): MockResponse {
                $this->assertSame('POST', $method);
                $this->assertSame('https://api.openai.com/v1/audio/transcriptions', $url);
                $this->assertArrayHasKey('body', $options);
                $body = $options['body']();
                $this->assertStringNotContainsString('response_format', $body);
                $this->assertStringNotContainsString('verbose_json', $body);

                return new JsonMockResponse(['text' => 'Hello World']);
            },
        ]);

        $client = new ModelClient($httpClient, 'sk-test-key');
        $client->request(new Whisper('whisper-1'), ['file' => 'audio-data']);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItUsesResponseFormatIfVerbose()
    {
        $httpClient = new MockHttpClient([
            function (string $method, string $url, array $options): MockResponse {
                $this->assertSame('POST', $method);
                $this->assertSame('https://api.openai.com/v1/audio/transcriptions', $url);
                $this->assertArrayHasKey('body', $options);
                $body = $options['body']();
                $this->assertStringContainsString('response_format', $body);
                $this->assertStringContainsString('verbose_json', $body);

                return new JsonMockResponse(['text' => 'Hello World']);
            },
        ]);

        $client = new ModelClient($httpClient, 'sk-test-key');
        $client->request(new Whisper('whisper-1'), ['file' => 'audio-data'], [PlatformOptions::PROVIDER_OPTIONS => ['verbose' => true]]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItSendsATopLevelResponseFormat()
    {
        $httpClient = new MockHttpClient([
            function (string $method, string $url, array $options): MockResponse {
                $body = $options['body']();
                $this->assertStringContainsString('name="response_format"', $body);
                $this->assertStringContainsString('srt', $body);

                return new JsonMockResponse(['text' => 'Hello World']);
            },
        ]);

        $client = new ModelClient($httpClient, 'sk-test-key');
        $client->request(new Whisper('whisper-1'), ['file' => 'audio-data'], [PlatformOptions::RESPONSE_FORMAT => 'srt']);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testHttpOptionsAreSentWithTheRequest()
    {
        $httpClient = new MockHttpClient([
            static function (string $method, string $url, array $options): MockResponse {
                self::assertSame(30.0, $options['max_duration']);
                $body = '';
                while ('' !== ($chunk = $options['body'](8192))) {
                    $body .= $chunk;
                }
                self::assertStringContainsString('audio-data', $body);
                self::assertStringContainsString('whisper-1', $body);
                self::assertStringNotContainsString('overridden', $body);

                return new MockResponse('{"text": "Hello World"}');
            },
        ]);

        $client = new ModelClient($httpClient, 'sk-test-key');
        $client->request(new Whisper('whisper-1'), ['file' => 'audio-data'], ['http_options' => ['max_duration' => 30, 'body' => 'overridden']]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItDoesNotSendTheLanguageForTranslations()
    {
        $httpClient = new MockHttpClient([
            function (string $method, string $url, array $options): MockResponse {
                $this->assertSame('https://api.openai.com/v1/audio/translations', $url);
                $this->assertStringNotContainsString('name="language"', self::readBody($options));

                return new JsonMockResponse(['text' => 'Hello World']);
            },
        ]);

        $client = new ModelClient($httpClient, 'sk-test-key');
        $client->request(new Whisper('whisper-1'), ['file' => 'audio-data'], [
            PlatformOptions::LANGUAGE => 'de',
            PlatformOptions::PROVIDER_OPTIONS => ['task' => Task::TRANSLATION],
        ]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function readBody(array $options): string
    {
        $body = '';
        while ('' !== $chunk = $options['body'](8192)) {
            $body .= $chunk;
        }

        return $body;
    }
}
