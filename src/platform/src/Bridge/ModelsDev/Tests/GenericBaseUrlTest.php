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
use Symfony\AI\Platform\Bridge\Generic\Factory;
use Symfony\AI\Platform\Bridge\ModelsDev\DataLoader;
use Symfony\AI\Platform\Bridge\ModelsDev\ProviderRegistry;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Ensures the base URLs from the registry work with the Generic bridge defaults as they are.
 */
final class GenericBaseUrlTest extends TestCase
{
    private static string $dataPath;

    public static function setUpBeforeClass(): void
    {
        self::$dataPath = sys_get_temp_dir().'/models-dev-generic-base-url-test-'.uniqid().'.json';
        file_put_contents(self::$dataPath, json_encode([
            'openrouter' => ['id' => 'openrouter', 'name' => 'OpenRouter', 'api' => 'https://openrouter.ai/api/v1', 'models' => []],
            'upstage' => ['id' => 'upstage', 'name' => 'Upstage', 'api' => 'https://api.upstage.ai/v1/solar', 'models' => []],
            'github-copilot' => ['id' => 'github-copilot', 'name' => 'GitHub Copilot', 'api' => 'https://api.githubcopilot.com', 'models' => []],
            'deepseek' => ['id' => 'deepseek', 'name' => 'DeepSeek', 'api' => 'https://api.deepseek.com', 'models' => []],
            'openai' => ['id' => 'openai', 'name' => 'OpenAI', 'npm' => '@ai-sdk/openai', 'models' => []],
            'deepinfra' => ['id' => 'deepinfra', 'name' => 'Deep Infra', 'npm' => '@ai-sdk/deepinfra', 'models' => []],
            'perplexity' => ['id' => 'perplexity', 'name' => 'Perplexity', 'npm' => '@ai-sdk/perplexity', 'models' => []],
        ], \JSON_THROW_ON_ERROR));
    }

    public static function tearDownAfterClass(): void
    {
        DataLoader::clearCache();
        unlink(self::$dataPath);
    }

    #[DataProvider('provideCompletionsUrls')]
    public function testCompletionsUrl(string $providerId, string $expectedUrl)
    {
        $this->assertSame($expectedUrl, $this->requestedUrl($providerId, 'some-model', new MessageBag(Message::ofUser('Hello'))));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideCompletionsUrls(): iterable
    {
        yield 'versioned base URL' => ['openrouter', 'https://openrouter.ai/api/v1/chat/completions'];
        yield 'path after the version' => ['upstage', 'https://api.upstage.ai/v1/solar/chat/completions'];
        yield 'unversioned base URL' => ['github-copilot', 'https://api.githubcopilot.com/chat/completions'];
        yield 'bare host' => ['deepseek', 'https://api.deepseek.com/chat/completions'];
        yield 'npm fallback' => ['openai', 'https://api.openai.com/v1/chat/completions'];
        yield 'npm fallback with path after the version' => ['deepinfra', 'https://api.deepinfra.com/v1/openai/chat/completions'];
        yield 'npm fallback without version' => ['perplexity', 'https://api.perplexity.ai/chat/completions'];
    }

    public function testEmbeddingsUrl()
    {
        $this->assertSame('https://api.openai.com/v1/embeddings', $this->requestedUrl('openai', 'text-embedding-3-small', 'Hello'));
    }

    private function requestedUrl(string $providerId, string $model, MessageBag|string $input): string
    {
        $registry = new ProviderRegistry(self::$dataPath);
        $requestedUrl = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$requestedUrl): JsonMockResponse {
            $requestedUrl = $url;

            return new JsonMockResponse(['choices' => [['message' => ['role' => 'assistant', 'content' => 'ok'], 'finish_reason' => 'stop']], 'data' => [['embedding' => [0.1]]]]);
        });

        $baseUrl = $registry->getApiBaseUrl($providerId);
        $this->assertNotNull($baseUrl);

        Factory::createPlatform($baseUrl, 'sk-test', $httpClient)->invoke($model, $input)->getResult();

        $this->assertNotNull($requestedUrl);

        return $requestedUrl;
    }
}
