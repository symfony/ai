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

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Gradium\Gradium;
use Symfony\AI\Platform\Bridge\Gradium\GradiumClient;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GradiumClientTest extends TestCase
{
    public function testSupportsOnlyGradiumModels()
    {
        $client = new GradiumClient(new MockHttpClient());

        $this->assertTrue($client->supports(new Gradium('default')));
        $this->assertFalse($client->supports(new Model('default')));
    }

    public function testTextToSpeechSendsJsonBody()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.gradium.ai/api/speech/tts', $url);
            $this->assertContains('Content-Type: application/json', $options['headers']);
            $this->assertSame([
                'output_format' => 'opus',
                'json_config' => '{"padding_bonus":-1.2,"rewrite_rules":"en"}',
                'text' => 'Hello world',
                'voice_id' => 'Bla6SbVMczYnOhfK',
                'model_name' => 'default',
                'only_audio' => true,
            ], json_decode($options['body'], true));

            return new MockResponse('audio');
        }, 'https://api.gradium.ai/api/');

        $result = (new GradiumClient($httpClient))->request(new Gradium('default', [Capability::TEXT_TO_SPEECH]), ['type' => 'text', 'text' => 'Hello world'], [
            'voice' => 'Bla6SbVMczYnOhfK',
            'output_format' => 'opus',
            'json_config' => ['padding_bonus' => -1.2, 'rewrite_rules' => 'en'],
            'only_audio' => false,
        ]);

        $this->assertInstanceOf(RawHttpResult::class, $result);
    }

    public function testTextToSpeechDefaultsToWavAndAcceptsVoiceIdAndStringPayload()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame([
                'output_format' => 'wav',
                'text' => 'Hello',
                'voice_id' => 'KWJiFWu2O9nMPYcR',
                'model_name' => 'default',
                'only_audio' => true,
            ], json_decode($options['body'], true));

            return new MockResponse('audio');
        }, 'https://api.gradium.ai/api/');

        (new GradiumClient($httpClient))->request(new Gradium('default', [Capability::TEXT_TO_SPEECH]), 'Hello', [
            'voice_id' => 'KWJiFWu2O9nMPYcR',
        ]);
    }

    public function testTextToSpeechStreamsWithoutBuffering()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertFalse($options['buffer']);
            $this->assertArrayNotHasKey('stream', json_decode($options['body'], true));

            return new MockResponse('audio');
        }, 'https://api.gradium.ai/api/');

        (new GradiumClient($httpClient))->request(new Gradium('default', [Capability::TEXT_TO_SPEECH]), 'Hello', [
            'voice' => 'Bla6SbVMczYnOhfK',
            'stream' => true,
        ]);
    }

    public function testTextToSpeechRequiresVoice()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "voice" option is required for text-to-speech.');

        (new GradiumClient(new MockHttpClient()))->request(new Gradium('default', [Capability::TEXT_TO_SPEECH]), 'Hello');
    }

    public function testTextToSpeechRequiresText()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The text-to-speech payload must be a non-empty string or contain a non-empty "text" key.');

        (new GradiumClient(new MockHttpClient()))->request(new Gradium('default', [Capability::TEXT_TO_SPEECH]), ['foo' => 'bar'], ['voice' => 'voice']);
    }

    public function testTextToSpeechRequiresCapability()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The model "stt-only" does not support text-to-speech.');

        (new GradiumClient(new MockHttpClient()))->request(new Gradium('stt-only', [Capability::SPEECH_TO_TEXT]), 'Hello', ['voice' => 'voice']);
    }

    public function testSpeechToTextSendsRawAudioFromMemory()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.gradium.ai/api/speech/asr?model=default&json_config=%7B%22language%22:%22any%22%7D', $url);
            $this->assertContains('Content-Type: audio/wav', $options['headers']);
            $this->assertSame('audio-bytes', $options['body']);

            return new MockResponse('{"type":"text","text":"Hello"}');
        }, 'https://api.gradium.ai/api/');

        (new GradiumClient($httpClient))->request(new Gradium('default', [Capability::SPEECH_TO_TEXT]), [
            'input_audio' => ['data' => base64_encode('audio-bytes'), 'path' => null, 'format' => 'audio/x-wav'],
        ]);
    }

    public function testSpeechToTextStreamsAudioFileAndForwardsOptions()
    {
        $path = tempnam(sys_get_temp_dir(), 'gradium');
        file_put_contents($path, 'file-bytes');

        try {
            $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
                $this->assertSame('https://api.gradium.ai/api/speech/asr?input_format=opus&model=default&json_config=%7B%22language%22:%22fr%22%2C%22delay_in_frames%22:16%7D', $url);
                $this->assertContains('Content-Type: audio/ogg', $options['headers']);
                $this->assertIsResource($options['body']);
                $this->assertSame('file-bytes', stream_get_contents($options['body']));

                return new MockResponse('');
            }, 'https://api.gradium.ai/api/');

            (new GradiumClient($httpClient))->request(new Gradium('default', [Capability::SPEECH_TO_TEXT]), [
                'input_audio' => ['data' => null, 'path' => $path, 'format' => 'audio/ogg'],
            ], [
                'input_format' => 'opus',
                'json_config' => ['language' => 'fr', 'delay_in_frames' => 16],
            ]);
        } finally {
            unlink($path);
        }
    }

    public function testSpeechToTextRequiresAudio()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The speech-to-text payload must contain a readable "input_audio.path" or a base64-encoded "input_audio.data".');

        (new GradiumClient(new MockHttpClient()))->request(new Gradium('default', [Capability::SPEECH_TO_TEXT]), [
            'input_audio' => ['data' => null, 'path' => null, 'format' => 'audio/wav'],
        ]);
    }

    public function testSpeechToTextRequiresCapability()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The model "tts-only" does not support speech-to-text.');

        (new GradiumClient(new MockHttpClient()))->request(new Gradium('tts-only', [Capability::TEXT_TO_SPEECH]), [
            'input_audio' => ['data' => 'YQ==', 'path' => null, 'format' => 'audio/wav'],
        ]);
    }
}
