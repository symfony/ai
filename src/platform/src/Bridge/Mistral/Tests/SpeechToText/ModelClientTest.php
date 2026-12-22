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
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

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
        $body = $this->requestBody(['file' => 'audio-data'], ['verbose' => true]);

        $this->assertStringContainsString("name=\"timestamp_granularities\"\r\n\r\nsegment\r\n", $body);
        $this->assertStringNotContainsString('name="verbose"', $body);
    }

    public function testVerboseKeepsExplicitTimestampGranularities()
    {
        $body = $this->requestBody(['file' => 'audio-data'], ['verbose' => true, 'timestamp_granularities' => 'word']);

        $this->assertStringContainsString("name=\"timestamp_granularities\"\r\n\r\nword\r\n", $body);
        $this->assertStringNotContainsString('segment', $body);
    }

    public function testTimestampGranularitiesArrayIsSentAsSingleField()
    {
        $body = $this->requestBody(['file' => 'audio-data'], ['timestamp_granularities' => ['segment', 'word']]);

        $this->assertStringContainsString("name=\"timestamp_granularities\"\r\n\r\nsegment,word\r\n", $body);
        $this->assertStringNotContainsString('timestamp_granularities[', $body);
    }

    public function testStringPayloadThrowsException()
    {
        $client = new ModelClient(new MockHttpClient(), 'test-key');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Payload must be an array, but a string was given');

        $client->request(new SpeechToText('voxtral-mini-latest'), 'string payload');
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
}
