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
use Symfony\AI\Platform\Bridge\Mistral\Mistral;
use Symfony\AI\Platform\Bridge\Mistral\SpeechToText;
use Symfony\AI\Platform\Bridge\Mistral\SpeechToText\ModelClient;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;

final class ModelClientTest extends TestCase
{
    public function testItSupportsSpeechToTextModel()
    {
        $client = new ModelClient(new MockHttpClient(), 'test-key');

        $this->assertTrue($client->supports(new SpeechToText('voxtral-mini-latest')));
    }

    public function testItDoesNotSupportMistralModel()
    {
        $client = new ModelClient(new MockHttpClient(), 'test-key');

        $this->assertFalse($client->supports(new Mistral('mistral-large-latest')));
    }

    public function testItSendsExpectedRequest()
    {
        $httpClient = new MockHttpClient([function (
            string $method,
            string $url,
            array $options,
        ): MockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.mistral.ai/v1/audio/transcriptions', $url);
            $this->assertStringContainsString('Bearer test-key', $options['normalized_headers']['authorization'][0]);
            $this->assertStringContainsString('multipart/form-data', $options['normalized_headers']['content-type'][0]);

            return new MockResponse('{"text": "Hello world"}');
        }]);

        $client = new ModelClient($httpClient, 'test-key');

        $client->request(new SpeechToText('voxtral-mini-latest'), ['file' => 'audio-data', 'language' => 'en']);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testItHonorsCustomBaseUrl()
    {
        $httpClient = new MockHttpClient([function (
            string $method,
            string $url,
        ): MockResponse {
            $this->assertSame('https://example.com/v1/audio/transcriptions', $url);

            return new MockResponse('{"text": "Hello world"}');
        }]);

        $client = new ModelClient($httpClient, 'test-key', 'https://example.com/');

        $client->request(new SpeechToText('voxtral-mini-latest'), ['file' => 'audio-data']);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testHttpOptionsAreSentWithTheRequest()
    {
        $httpClient = new MockHttpClient([function (string $method, string $url, array $options): MockResponse {
            $this->assertSame(30.0, $options['max_duration']);
            $this->assertStringContainsString('Bearer test-key', $options['normalized_headers']['authorization'][0]);
            $this->assertStringContainsString('multipart/form-data', $options['normalized_headers']['content-type'][0]);

            return new MockResponse('{"text": "Hello world"}');
        }]);

        $client = new ModelClient($httpClient, 'test-key');

        $client->request(new SpeechToText('voxtral-mini-latest'), ['file' => 'audio-data'], ['http_options' => ['max_duration' => 30, 'auth_bearer' => 'overridden', 'headers' => ['Content-Type' => 'application/json']]]);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testVerboseRequestsSegmentTimestamps()
    {
        $body = $this->requestBody(['file' => 'audio-data'], [PlatformOptions::PROVIDER_OPTIONS => ['verbose' => true]]);

        $this->assertStringContainsString("name=\"timestamp_granularities\"\r\n\r\nsegment\r\n", $body);
        $this->assertStringNotContainsString('name="verbose"', $body);
    }

    public function testVerboseKeepsExplicitTimestampGranularities()
    {
        $body = $this->requestBody(['file' => 'audio-data'], [PlatformOptions::PROVIDER_OPTIONS => ['verbose' => true, 'timestamp_granularities' => 'word']]);

        $this->assertStringContainsString("name=\"timestamp_granularities\"\r\n\r\nword\r\n", $body);
        $this->assertStringNotContainsString('segment', $body);
    }

    public function testTimestampGranularitiesArrayIsSentAsOneFieldPerItem()
    {
        $body = $this->requestBody(['file' => 'audio-data'], [PlatformOptions::PROVIDER_OPTIONS => ['timestamp_granularities' => ['segment', 'word']]]);

        $this->assertSame(['segment', 'word'], $this->fieldValues($body, 'timestamp_granularities'));
        $this->assertStringNotContainsString('timestamp_granularities[', $body);
    }

    public function testStringPayloadThrowsException()
    {
        $client = new ModelClient(new MockHttpClient(), 'test-key');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Payload must be an array, but a string was given');

        $client->request(new SpeechToText('voxtral-mini-latest'), 'string payload');
    }

    public function testListsBooleansAndMapsAreSentAsMistralReadsThem()
    {
        $body = $this->requestBody(['file' => 'audio-data'], [PlatformOptions::PROVIDER_OPTIONS => [
            'diarize' => true,
            'stream' => false,
            'language' => null,
            'temperature' => 0.2,
            'timestamp_granularities' => ['segment'],
            'context_bias' => ['Symfony', 'Voxtral'],
            'speaker_references' => ['Alice' => 'YXVkaW8='],
        ]]);

        $this->assertSame(['true'], $this->fieldValues($body, 'diarize'));
        $this->assertSame(['false'], $this->fieldValues($body, 'stream'));
        $this->assertSame([], $this->fieldValues($body, 'language'));
        $this->assertSame(['0.2'], $this->fieldValues($body, 'temperature'));
        $this->assertSame(['segment'], $this->fieldValues($body, 'timestamp_granularities'));
        $this->assertSame(['Symfony', 'Voxtral'], $this->fieldValues($body, 'context_bias'));
        $this->assertSame(['YXVkaW8='], $this->fieldValues($body, 'speaker_references[Alice]'));
        $this->assertSame(['voxtral-mini-transcribe-3'], $this->fieldValues($body, 'model'));
    }

    public function testListWithGapsInItsKeysIsSentAsOneFieldPerItem()
    {
        $body = $this->requestBody(['file' => 'audio-data'], [PlatformOptions::PROVIDER_OPTIONS => ['context_bias' => array_unique(['Symfony', 'Symfony', 'Voxtral'])]]);

        $this->assertSame(['Symfony', 'Voxtral'], $this->fieldValues($body, 'context_bias'));
    }

    public function testTheAudioFileIsUploadedWithItsNameAndType()
    {
        $path = \dirname(__DIR__, 7).'/fixtures/audio.mp3';

        $body = $this->requestBody(['file' => fopen($path, 'r')], []);

        $this->assertMatchesRegularExpression('/Content-Type: audio\/mpeg\r\n/', $body);
        $this->assertMatchesRegularExpression('/name="?file"?; filename="?audio\.mp3"?/', $body);
        $this->assertStringContainsString((string) file_get_contents($path), $body);
    }

    public function testTheAudioFileIsSentAgainWhenTheRequestIsRetried()
    {
        $bodies = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies): MockResponse {
            $body = '';
            while ('' !== $chunk = $options['body'](16372)) {
                $body .= $chunk;
            }
            $bodies[] = $body;

            return 1 === \count($bodies) ? new MockResponse('', ['http_code' => 429]) : new MockResponse('{"text": "Hello world"}');
        });
        $client = new ModelClient(new RetryableHttpClient($httpClient, new GenericRetryStrategy([429], 0)), 'test-key');

        $result = $client->request(new SpeechToText('voxtral-mini-latest'), ['file' => fopen(\dirname(__DIR__, 7).'/fixtures/audio.mp3', 'r')]);

        $this->assertSame(['text' => 'Hello world'], $result->getData());
        $this->assertCount(2, $bodies);
        $this->assertSame($bodies[0], $bodies[1]);
    }

    public function testUnsupportedOptionValueThrowsException()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The speech-to-text option "context_bias" must be a scalar or an array of scalars, got "stdClass".');

        $this->requestBody(['file' => 'audio-data'], [PlatformOptions::PROVIDER_OPTIONS => ['context_bias' => [new \stdClass()]]]);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $options
     */
    private function requestBody(array $payload, array $options): string
    {
        $body = '';
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $requestOptions) use (&$body): MockResponse {
            while ('' !== $chunk = $requestOptions['body'](16372)) {
                $body .= $chunk;
            }

            return new MockResponse('{"text": "Hello world"}');
        });

        (new ModelClient($httpClient, 'test-key'))->request(new SpeechToText('voxtral-mini-transcribe-3'), $payload, $options);

        return $body;
    }

    /**
     * @return list<string>
     */
    private function fieldValues(string $body, string $name): array
    {
        preg_match_all('/name="?'.preg_quote($name, '/').'"?\r\n\r\n(.*?)\r\n--/s', $body, $matches);

        return $matches[1];
    }
}
