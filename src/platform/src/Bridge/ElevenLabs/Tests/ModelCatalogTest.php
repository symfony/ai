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
use Symfony\AI\Platform\Bridge\ElevenLabs\ElevenLabs;
use Symfony\AI\Platform\Bridge\ElevenLabs\ModelCatalog;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Exception\TransportException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ModelCatalogTest extends TestCase
{
    public function testModelCatalogStillReturnsTwoModelsWhenApiReturnsEmpty()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): JsonMockResponse {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.elevenlabs.io/v1/models', $url);

            return new JsonMockResponse([]);
        }, 'https://api.elevenlabs.io/v1/');

        $models = (new ModelCatalog($httpClient))->getModels();

        $this->assertCount(2, $models);
        $this->assertArrayHasKey('scribe_v1', $models);
        $this->assertArrayHasKey('scribe_v2', $models);
    }

    public function testModelCatalogCannotReturnModelFromApiWhenUndefined()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): JsonMockResponse {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.elevenlabs.io/v1/models', $url);

            return new JsonMockResponse([
                [
                    'model_id' => 'bar',
                    'name' => 'bar',
                    'can_do_text_to_speech' => true,
                    'can_do_voice_conversion' => false,
                ],
            ]);
        }, 'https://api.elevenlabs.io/v1/');

        $modelCatalog = new ModelCatalog($httpClient);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The model "foo" cannot be retrieved from the API.');
        $this->expectExceptionCode(0);
        $modelCatalog->getModel('foo');
    }

    public function testModelCatalogCannotReturnUnsupportedModelFromApi()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): JsonMockResponse {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.elevenlabs.io/v1/models', $url);

            return new JsonMockResponse([
                [
                    'model_id' => 'foo',
                    'name' => 'foo',
                    'can_do_text_to_speech' => false,
                    'can_do_voice_conversion' => false,
                ],
            ]);
        }, 'https://api.elevenlabs.io/v1/');

        $modelCatalog = new ModelCatalog($httpClient);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The model "foo" is not supported, please check the ElevenLabs API.');
        $this->expectExceptionCode(0);
        $modelCatalog->getModel('foo');
    }

    public function testModelCatalogCanReturnSpecificTtsModelFromApi()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): JsonMockResponse {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.elevenlabs.io/v1/models', $url);

            return new JsonMockResponse([
                [
                    'model_id' => 'foo',
                    'name' => 'foo',
                    'can_do_text_to_speech' => true,
                    'can_do_voice_conversion' => false,
                ],
                [
                    'model_id' => 'bar',
                    'name' => 'bar',
                    'can_do_text_to_speech' => false,
                    'can_do_voice_conversion' => true,
                ],
            ]);
        }, 'https://api.elevenlabs.io/v1/');

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('foo');

        $this->assertSame('foo', $model->getName());
        $this->assertSame([
            Capability::TEXT_TO_SPEECH,
            Capability::INPUT_TEXT,
            Capability::OUTPUT_AUDIO,
        ], $model->getCapabilities());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testModelCatalogCanReturnSpecificSttModelFromApi()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): JsonMockResponse {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.elevenlabs.io/v1/models', $url);

            return new JsonMockResponse([
                [
                    'model_id' => 'foo',
                    'name' => 'foo',
                    'can_do_text_to_speech' => false,
                    'can_do_voice_conversion' => true,
                ],
            ]);
        }, 'https://api.elevenlabs.io/v1/');

        $modelCatalog = new ModelCatalog($httpClient);

        $model = $modelCatalog->getModel('foo');

        $this->assertSame('foo', $model->getName());
        $this->assertSame([
            Capability::SPEECH_TO_TEXT,
            Capability::INPUT_AUDIO,
            Capability::OUTPUT_TEXT,
        ], $model->getCapabilities());

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testModelCatalogCanReturnModelsFromApi()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): JsonMockResponse {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.elevenlabs.io/v1/models', $url);

            return new JsonMockResponse([
                [
                    'model_id' => 'foo',
                    'name' => 'foo',
                    'can_do_text_to_speech' => false,
                    'can_do_voice_conversion' => true,
                ],
                [
                    'model_id' => 'bar',
                    'name' => 'bar',
                    'can_do_text_to_speech' => true,
                    'can_do_voice_conversion' => false,
                ],
            ]);
        }, 'https://api.elevenlabs.io/v1/');

        $modelCatalog = new ModelCatalog($httpClient);

        $models = $modelCatalog->getModels();

        $this->assertCount(4, $models);
        $this->assertArrayHasKey('foo', $models);
        $this->assertArrayHasKey('bar', $models);
        $this->assertArrayHasKey('scribe_v1', $models);
        $this->assertArrayHasKey('scribe_v2', $models);
        $this->assertSame(ElevenLabs::class, $models['foo']['class']);
        $this->assertCount(3, $models['foo']['capabilities']);
        $this->assertSame([
            Capability::SPEECH_TO_TEXT,
            Capability::INPUT_AUDIO,
            Capability::OUTPUT_TEXT,
        ], $models['foo']['capabilities']);
        $this->assertSame(ElevenLabs::class, $models['bar']['class']);
        $this->assertCount(3, $models['bar']['capabilities']);
        $this->assertSame([
            Capability::TEXT_TO_SPEECH,
            Capability::INPUT_TEXT,
            Capability::OUTPUT_AUDIO,
        ], $models['bar']['capabilities']);
    }

    public function testUnreachableApiThrowsTransportExceptionAndCanBeRetried()
    {
        $httpClient = new MockHttpClient([
            new MockResponse('', ['error' => 'Connection refused']),
            new JsonMockResponse([]),
        ]);
        $catalog = new ModelCatalog($httpClient);

        try {
            $catalog->getModels();
            $this->fail('Expected TransportException to be thrown.');
        } catch (TransportException $exception) {
            $this->assertSame('Cannot connect to the ElevenLabs API: "Connection refused".', $exception->getMessage());
        }

        $this->assertArrayHasKey('scribe_v1', $catalog->getModels());
    }

    public function testMalformedResponseThrowsRuntimeException()
    {
        $catalog = new ModelCatalog(new MockHttpClient(new MockResponse('<html>'), 'https://example.com'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The ElevenLabs API returned a malformed response.');

        $catalog->getModels();
    }

    public function testErrorStatusThrowsRuntimeException()
    {
        $catalog = new ModelCatalog(new MockHttpClient(new MockResponse('', ['http_code' => 503]), 'https://example.com'));

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage('Cannot retrieve models from the ElevenLabs API');

        $catalog->getModels();
    }

    public function testInvalidRequestThrowsInvalidArgumentException()
    {
        $catalog = new ModelCatalog(HttpClient::create());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot send the request to the ElevenLabs API: "Invalid URL');

        $catalog->getModels();
    }
}
