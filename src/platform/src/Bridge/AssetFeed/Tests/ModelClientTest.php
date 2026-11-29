<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\AssetFeed\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\AssetFeed\AssetFeed;
use Symfony\AI\Platform\Bridge\AssetFeed\ModelClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author Nikolai Vysotskyi <36617970+nikolai-vysotskyi@users.noreply.github.com>
 */
final class ModelClientTest extends TestCase
{
    public function testItSendsTheEmbeddingRequest()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.assetfeed.com/api/v1/models/embeddings', $url);
            $this->assertContains('Authorization: Bearer test-api-key', $options['headers']);
            $this->assertSame(
                json_encode([
                    'model' => 'assetfeed/assetfeed-embed-v1',
                    'input' => ['Hello', 'World'],
                    'dimensions' => 512,
                    'input_type' => 'query',
                ]),
                $options['body'],
            );

            return new MockResponse();
        });

        $client = new ModelClient($httpClient, 'test-api-key');
        $client->request(new AssetFeed('assetfeed/assetfeed-embed-v1'), ['Hello', 'World'], [
            'dimensions' => 512,
            'input_type' => AssetFeed::INPUT_TYPE_QUERY,
        ]);
    }

    public function testItOmitsOptionsThatAreNotSet()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame(
                json_encode(['model' => 'assetfeed/assetfeed-embed-v1', 'input' => 'Hello']),
                $options['body'],
            );

            return new MockResponse();
        });

        (new ModelClient($httpClient, 'test-api-key'))->request(new AssetFeed('assetfeed/assetfeed-embed-v1'), 'Hello');
    }

    public function testCustomBaseUrlIsUsedAndTrailingSlashNormalized()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->assertSame('https://x.example.com/api/v1/models/embeddings', $url);

            return new MockResponse();
        });

        (new ModelClient($httpClient, 'test-api-key', 'https://x.example.com/'))->request(new AssetFeed('assetfeed/assetfeed-embed-v1'), 'Hello');
    }
}
