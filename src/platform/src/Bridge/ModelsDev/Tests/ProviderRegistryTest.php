<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\ModelsDev\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Generic\Factory as GenericFactory;
use Symfony\AI\Platform\Bridge\ModelsDev\ModelCatalog;
use Symfony\AI\Platform\Bridge\ModelsDev\ProviderRegistry;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class ProviderRegistryTest extends TestCase
{
    public function testGetApiBaseUrl()
    {
        $registry = new ProviderRegistry();

        $this->assertSame('https://api.deepseek.com', $registry->getApiBaseUrl('deepseek'));
    }

    public function testGetApiBaseUrlUsesNpmPackageFallback()
    {
        $registry = new ProviderRegistry();

        // These providers omit the "api" field in models.dev; the URL is resolved from the
        // well-known npm-package fallback table.
        $this->assertSame('https://api.openai.com', $registry->getApiBaseUrl('openai'));
        $this->assertSame('https://api.groq.com/openai', $registry->getApiBaseUrl('groq'));
    }

    public function testGetApiBaseUrlReturnsNullWhenNoUrlIsKnown()
    {
        $registry = new ProviderRegistry();

        $this->assertNull($registry->getApiBaseUrl('azure'));
    }

    public function testGetProviderName()
    {
        $registry = new ProviderRegistry();

        $this->assertSame('Groq', $registry->getProviderName('groq'));
    }

    public function testHasProvider()
    {
        $registry = new ProviderRegistry();

        $this->assertTrue($registry->has('openai'));
        $this->assertTrue($registry->has('groq'));
        $this->assertFalse($registry->has('nonexistent'));
    }

    public function testGetProviderIds()
    {
        $registry = new ProviderRegistry();

        $ids = $registry->getProviderIds();

        $this->assertNotEmpty($ids);

        // OpenAI-compatible providers should be available
        $this->assertContains('openai', $ids);
        $this->assertContains('groq', $ids);
        $this->assertContains('mistral', $ids);
        $this->assertContains('deepseek', $ids);

        // Providers served by specialized bridges are also listed
        $this->assertContains('anthropic', $ids);
        $this->assertContains('google', $ids);
        $this->assertContains('minimax', $ids);
    }

    public function testUnknownProviderThrowsException()
    {
        $registry = new ProviderRegistry();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Provider "nonexistent" not found in registry.');

        $registry->getApiBaseUrl('nonexistent');
    }

    public function testProvidersWithSpecializedBridgesAreAvailable()
    {
        $registry = new ProviderRegistry();

        // Providers with specialized bridges should be listed in the registry
        $this->assertTrue($registry->has('anthropic'));
        $this->assertTrue($registry->has('google'));
        $this->assertTrue($registry->has('amazon-bedrock'));
        $this->assertTrue($registry->has('google-vertex'));

        // Providers using Anthropic's API (via @ai-sdk/anthropic) are also available
        $this->assertTrue($registry->has('minimax'));
        $this->assertTrue($registry->has('kimi-for-coding'));
        $this->assertTrue($registry->has('zenmux'));
    }

    public function testCustomApiJsonPath()
    {
        $path = sys_get_temp_dir().'/models-dev-registry-test-'.uniqid().'.json';
        file_put_contents($path, json_encode([
            'my-provider' => [
                'id' => 'my-provider',
                'name' => 'My Provider',
                'api' => 'https://api.my-provider.com/v1',
                'models' => [],
            ],
        ], \JSON_THROW_ON_ERROR));

        try {
            $registry = new ProviderRegistry($path);

            $this->assertTrue($registry->has('my-provider'));
            $this->assertSame('My Provider', $registry->getProviderName('my-provider'));
            $this->assertSame('https://api.my-provider.com/v1', $registry->getApiBaseUrl('my-provider'));
        } finally {
            unlink($path);
        }
    }

    #[DataProvider('provideApiPaths')]
    public function testGetApiPaths(string $api, string $completionsPath, string $embeddingsPath)
    {
        $path = $this->createDataFile(['my-provider' => [
            'id' => 'my-provider',
            'name' => 'My Provider',
            'api' => $api,
            'npm' => '@ai-sdk/openai-compatible',
            'models' => [],
        ]]);

        try {
            $registry = new ProviderRegistry($path);

            $this->assertSame($completionsPath, $registry->getCompletionsPath('my-provider'));
            $this->assertSame($embeddingsPath, $registry->getEmbeddingsPath('my-provider'));
        } finally {
            unlink($path);
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideApiPaths(): iterable
    {
        yield 'without version' => ['https://api.my-provider.com', '/v1/chat/completions', '/v1/embeddings'];
        yield 'without version, with path' => ['https://api.my-provider.com/openai', '/v1/chat/completions', '/v1/embeddings'];
        yield 'with v1' => ['https://api.my-provider.com/v1', '/chat/completions', '/embeddings'];
        yield 'with v2' => ['https://api.my-provider.com/v2', '/chat/completions', '/embeddings'];
        yield 'with version and trailing slash' => ['https://api.my-provider.com/api/v3/', '/chat/completions', '/embeddings'];
    }

    public function testGetApiPathsForNpmPackageFallback()
    {
        $registry = new ProviderRegistry();

        $this->assertSame('/v1/chat/completions', $registry->getCompletionsPath('groq'));
        $this->assertSame('/v1/embeddings', $registry->getEmbeddingsPath('groq'));
    }

    public function testGetApiPathsWhenNoUrlIsKnown()
    {
        $registry = new ProviderRegistry();

        $this->assertSame('/v1/chat/completions', $registry->getCompletionsPath('azure'));
        $this->assertSame('/v1/embeddings', $registry->getEmbeddingsPath('azure'));
    }

    public function testGetApiPathsForUnknownProviderThrowsException()
    {
        $registry = new ProviderRegistry();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Provider "nonexistent" not found in registry.');

        $registry->getCompletionsPath('nonexistent');
    }

    #[DataProvider('provideGenericProviderRequestUrls')]
    public function testGenericProviderRequestsResolvedUrl(string $api, string $expectedUrl)
    {
        $path = $this->createDataFile(['my-provider' => [
            'id' => 'my-provider',
            'name' => 'My Provider',
            'api' => $api,
            'npm' => '@ai-sdk/openai-compatible',
            'models' => [
                'my-model' => [
                    'id' => 'my-model',
                    'name' => 'My Model',
                    'tool_call' => true,
                    'reasoning' => false,
                    'modalities' => ['input' => ['text'], 'output' => ['text']],
                ],
            ],
        ]]);

        $requestedUrl = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$requestedUrl): JsonMockResponse {
            $requestedUrl = $url;

            return new JsonMockResponse(['choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'Hello'], 'finish_reason' => 'stop']]]);
        });

        try {
            $registry = new ProviderRegistry($path);

            $platform = GenericFactory::createPlatform(
                baseUrl: $registry->getApiBaseUrl('my-provider'),
                httpClient: $httpClient,
                modelCatalog: new ModelCatalog('my-provider', $path),
                completionsPath: $registry->getCompletionsPath('my-provider'),
                embeddingsPath: $registry->getEmbeddingsPath('my-provider'),
            );

            $this->assertSame('Hello', $platform->invoke('my-model', new MessageBag(Message::ofUser('Hi')))->asText());
            $this->assertSame($expectedUrl, $requestedUrl);
        } finally {
            unlink($path);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideGenericProviderRequestUrls(): iterable
    {
        yield 'without version' => ['https://api.my-provider.com', 'https://api.my-provider.com/v1/chat/completions'];
        yield 'with v2' => ['https://api.my-provider.com/v2', 'https://api.my-provider.com/v2/chat/completions'];
    }

    /**
     * @param array<string, array<string, mixed>> $data
     */
    private function createDataFile(array $data): string
    {
        $path = sys_get_temp_dir().'/models-dev-registry-test-'.uniqid().'.json';
        file_put_contents($path, json_encode($data, \JSON_THROW_ON_ERROR));

        return $path;
    }
}
