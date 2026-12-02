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
use Symfony\AI\Platform\Bridge\Gradium\Factory;
use Symfony\AI\Platform\Bridge\Gradium\ModelCatalog;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\Platform;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class FactoryTest extends TestCase
{
    public function testCreatePlatform()
    {
        $this->assertInstanceOf(Platform::class, Factory::createPlatform(apiKey: 'test-key'));
    }

    public function testCreateProviderUsesGradiumModelCatalogAndName()
    {
        $provider = Factory::createProvider(apiKey: 'test-key');

        $this->assertInstanceOf(ModelCatalog::class, $provider->getModelCatalog());
        $this->assertSame('gradium', $provider->getName());
        $this->assertSame('gradium-eu', Factory::createProvider(apiKey: 'test-key', name: 'gradium-eu')->getName());
    }

    public function testCreatedPlatformSynthesizesSpeech()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame('https://eu.api.gradium.ai/api/speech/tts', $url);
            $this->assertContains('x-api-key: secret', $options['headers']);

            return new MockResponse('audio-bytes', ['response_headers' => ['content-type' => 'audio/wav']]);
        });

        $platform = Factory::createPlatform('https://eu.api.gradium.ai/api', 'secret', $httpClient);

        $this->assertSame('audio-bytes', $platform->invoke('default', new Text('Hello world'), ['voice' => 'Bla6SbVMczYnOhfK'])->asBinary());
    }

    public function testCreatedPlatformTranscribesSpeech()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertStringStartsWith('https://api.gradium.ai/api/speech/asr?', $url);
            $this->assertContains('x-api-key: secret', $options['headers']);

            return new MockResponse("{\"type\":\"text\",\"text\":\"Hello world\"}\n");
        });

        $platform = Factory::createPlatform(apiKey: 'secret', httpClient: $httpClient);

        $this->assertSame('Hello world', $platform->invoke('default', new Audio('audio-bytes', 'audio/wav'))->asText());
    }

    public function testHttpClientIsNotScopedWithoutApiKey()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame('https://scoped.example.com/api/speech/tts', $url);
            $this->assertArrayNotHasKey('x-api-key', $options['normalized_headers']);

            return new MockResponse('audio-bytes');
        }, 'https://scoped.example.com/api/');

        Factory::createPlatform(httpClient: $httpClient)->invoke('default', 'Hello', ['voice' => 'Bla6SbVMczYnOhfK'])->asBinary();
    }

    public function testCreatePlatformUsesGivenModelCatalog()
    {
        $model = new Model('custom-model');

        $catalog = $this->createStub(ModelCatalogInterface::class);
        $catalog->method('getModel')->willReturn($model);

        $platform = Factory::createPlatform(apiKey: 'secret', httpClient: new MockHttpClient(), modelCatalog: $catalog);

        $this->assertSame($model, $platform->getModelCatalog()->getModel('custom-model'));
    }
}
