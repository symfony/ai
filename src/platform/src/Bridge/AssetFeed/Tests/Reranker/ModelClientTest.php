<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\AssetFeed\Tests\Reranker;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\AssetFeed\Reranker;
use Symfony\AI\Platform\Bridge\AssetFeed\Reranker\ModelClient;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author Nikolai Vysotskyi <36617970+nikolai-vysotskyi@users.noreply.github.com>
 */
final class ModelClientTest extends TestCase
{
    public function testItSendsTheRerankRequest()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.assetfeed.com/api/v1/models/rerank', $url);
            $this->assertContains('Authorization: Bearer test-api-key', $options['headers']);
            $this->assertSame(
                json_encode([
                    'model' => 'assetfeed/assetfeed-rerank-v1',
                    'query' => 'What is AI?',
                    'documents' => ['one', 'two'],
                    'top_n' => 1,
                ]),
                $options['body'],
            );

            return new MockResponse();
        });

        (new ModelClient($httpClient, 'test-api-key'))->request(
            new Reranker('assetfeed/assetfeed-rerank-v1'),
            ['query' => 'What is AI?', 'texts' => ['one', 'two']],
            ['top_n' => 1],
        );
    }

    public function testItRejectsAPayloadWithoutQueryAndTexts()
    {
        $this->expectException(InvalidArgumentException::class);

        (new ModelClient(new MockHttpClient(), 'test-api-key'))->request(new Reranker('assetfeed/assetfeed-rerank-v1'), 'plain text');
    }
}
