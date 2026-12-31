<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\Firecrawl\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Bridge\Firecrawl\Firecrawl;
use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Toolbox\Exception\ToolErrorException;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\ToolFactory\ReflectionToolFactory;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class FirecrawlTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testSearch()
    {
        $response = JsonMockResponse::fromFile(__DIR__.'/Fixtures/search.json');
        $httpClient = new MockHttpClient($response);

        $firecrawl = new Firecrawl($httpClient, 'test', 'https://127.0.0.1:3002');

        $sourceCollection = new SourceCollection();
        $results = $firecrawl->search('symfony messenger', $sourceCollection);

        $this->assertCount(3, $results);
        $this->assertSame([
            'title' => 'Messenger: Sync & Queued Message Handling (Symfony Docs)',
            'url' => 'https://symfony.com/doc/current/messenger.html',
            'description' => 'Messenger provides a message bus with the ability to send messages and then handle them immediately in your application or send them through transports (e.g. queues) to be handled later.',
        ], $results[0]);
        $this->assertSame(1, $httpClient->getRequestsCount());

        $sources = $sourceCollection->all();
        $this->assertCount(3, $sources);
        $this->assertSame('Messenger: Sync & Queued Message Handling (Symfony Docs)', $sources[0]->getName());
        $this->assertSame('https://symfony.com/doc/current/messenger.html', $sources[0]->getReference());
    }

    public function testSearchPassesCorrectParametersToApi()
    {
        $response = JsonMockResponse::fromFile(__DIR__.'/Fixtures/search.json');
        $httpClient = new MockHttpClient($response);

        $firecrawl = new Firecrawl($httpClient, 'test', 'https://127.0.0.1:3002');

        $firecrawl->search('symfony messenger', new SourceCollection(), 3);

        $this->assertSame('POST', $response->getRequestMethod());
        $this->assertSame('https://127.0.0.1:3002/v2/search', $response->getRequestUrl());

        $requestOptions = $response->getRequestOptions();
        $this->assertContains('Authorization: Bearer test', $requestOptions['headers']);
        $this->assertSame([
            'query' => 'symfony messenger',
            'limit' => 3,
            'sources' => ['web'],
            'origin' => 'symfony-ai',
        ], json_decode($requestOptions['body'], true));
    }

    public function testSearchHandlesEmptyResults()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(['success' => true, 'data' => ['web' => []]]));

        $firecrawl = new Firecrawl($httpClient, 'test', 'https://127.0.0.1:3002');

        $sources = new SourceCollection();
        $this->assertSame([], $firecrawl->search('this should return nothing', $sources));
        $this->assertCount(0, $sources);
    }

    public function testSearchHandlesMissingTitleAndDescription()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse([
            'success' => true,
            'data' => [
                'web' => [
                    ['url' => 'https://example.com'],
                ],
            ],
        ]));

        $firecrawl = new Firecrawl($httpClient, 'test', 'https://127.0.0.1:3002');

        $sources = new SourceCollection();
        $results = $firecrawl->search('test query', $sources);

        $this->assertSame([['title' => '', 'url' => 'https://example.com', 'description' => '']], $results);
        $this->assertSame('https://example.com', $sources->all()[0]->getReference());
    }

    public function testScrape()
    {
        $response = JsonMockResponse::fromFile(__DIR__.'/Fixtures/scrape.json');
        $httpClient = new MockHttpClient($response);

        $firecrawl = new Firecrawl($httpClient, 'test', 'https://127.0.0.1:3002');

        $scrapingResult = $firecrawl->scrape('https://www.symfony.com');

        $this->assertSame('https://www.symfony.com', $scrapingResult['url']);
        $this->assertNotEmpty($scrapingResult['markdown']);
        $this->assertArrayNotHasKey('html', $scrapingResult);
        $this->assertSame(1, $httpClient->getRequestsCount());

        $this->assertSame('POST', $response->getRequestMethod());
        $this->assertSame('https://127.0.0.1:3002/v2/scrape', $response->getRequestUrl());
        $this->assertContains('Authorization: Bearer test', $response->getRequestOptions()['headers']);
        $this->assertSame([
            'url' => 'https://www.symfony.com',
            'formats' => ['markdown'],
        ], json_decode($response->getRequestOptions()['body'], true));
    }

    public function testScrapeWithHtmlFormat()
    {
        $response = new JsonMockResponse(['success' => true, 'data' => ['markdown' => '# Symfony', 'html' => '<h1>Symfony</h1>']]);
        $httpClient = new MockHttpClient($response);

        $firecrawl = new Firecrawl($httpClient, 'test', 'https://127.0.0.1:3002', ['markdown', 'html']);

        $this->assertSame([
            'url' => 'https://www.symfony.com',
            'markdown' => '# Symfony',
            'html' => '<h1>Symfony</h1>',
        ], $firecrawl->scrape('https://www.symfony.com'));
        $this->assertSame(['markdown', 'html'], json_decode($response->getRequestOptions()['body'], true)['formats']);
    }

    public function testCrawl()
    {
        $clock = self::mockTime();
        $startedAt = $clock->now();

        $responses = [
            JsonMockResponse::fromFile(__DIR__.'/Fixtures/crawl-wait.json'),
            JsonMockResponse::fromFile(__DIR__.'/Fixtures/crawl-status.json'),
            JsonMockResponse::fromFile(__DIR__.'/Fixtures/crawl-status-done.json'),
            JsonMockResponse::fromFile(__DIR__.'/Fixtures/crawl.json'),
        ];
        $httpClient = new MockHttpClient($responses);

        $firecrawl = new Firecrawl($httpClient, 'test', 'https://127.0.0.1:3002');

        $scrapingResult = $firecrawl->crawl('https://www.symfony.com');

        $this->assertSame([
            [
                'url' => 'https://www.symfony.com',
                'markdown' => '# Symfony',
            ],
            [
                'url' => 'https://www.symfony.com/doc',
                'markdown' => '# Symfony Docs',
            ],
        ], $scrapingResult);
        $this->assertSame(4, $httpClient->getRequestsCount());
        $this->assertEquals($startedAt->modify('+2 seconds'), $clock->now());

        $this->assertSame('POST', $responses[0]->getRequestMethod());
        $this->assertSame('https://127.0.0.1:3002/v2/crawl', $responses[0]->getRequestUrl());
        $this->assertSame([
            'url' => 'https://www.symfony.com',
            'limit' => 10,
            'scrapeOptions' => [
                'formats' => ['markdown'],
            ],
        ], json_decode($responses[0]->getRequestOptions()['body'], true));

        $this->assertSame('GET', $responses[1]->getRequestMethod());
        $this->assertSame('https://127.0.0.1:3002/v2/crawl/123-456-789', $responses[1]->getRequestUrl());
        $this->assertSame('https://127.0.0.1:3002/v2/crawl/123-456-789', $responses[2]->getRequestUrl());

        // the rest of a large result is read from the "next" url of the completed crawl
        $this->assertSame('GET', $responses[3]->getRequestMethod());
        $this->assertSame('https://127.0.0.1:3002/v2/crawl/123-456-789?skip=1', $responses[3]->getRequestUrl());
        $this->assertContains('Authorization: Bearer test', $responses[3]->getRequestOptions()['headers']);
    }

    public function testCrawlWithoutScrapedPages()
    {
        $httpClient = new MockHttpClient([
            JsonMockResponse::fromFile(__DIR__.'/Fixtures/crawl-wait.json'),
            new JsonMockResponse(['status' => 'completed', 'total' => 0, 'completed' => 0, 'next' => null, 'data' => []]),
        ]);

        $firecrawl = new Firecrawl($httpClient, 'test', 'https://127.0.0.1:3002');

        $this->assertSame([], $firecrawl->crawl('https://www.symfony.com'));
        $this->assertSame(2, $httpClient->getRequestsCount());
    }

    public function testCrawlWithLimit()
    {
        $response = JsonMockResponse::fromFile(__DIR__.'/Fixtures/crawl-wait.json');
        $httpClient = new MockHttpClient([
            $response,
            new JsonMockResponse(['status' => 'completed', 'total' => 0, 'completed' => 0, 'next' => null, 'data' => []]),
        ]);

        $firecrawl = new Firecrawl($httpClient, 'test', 'https://127.0.0.1:3002');
        $firecrawl->crawl('https://www.symfony.com', 3);

        $this->assertSame(3, json_decode($response->getRequestOptions()['body'], true)['limit']);
    }

    public function testCrawlWithHtmlFormat()
    {
        $response = JsonMockResponse::fromFile(__DIR__.'/Fixtures/crawl-wait.json');
        $httpClient = new MockHttpClient([
            $response,
            new JsonMockResponse(['status' => 'completed', 'next' => null, 'data' => [
                ['html' => '<h1>Symfony</h1>', 'metadata' => ['url' => 'https://www.symfony.com']],
            ]]),
        ]);

        $firecrawl = new Firecrawl($httpClient, 'test', 'https://127.0.0.1:3002', ['html']);

        $this->assertSame([
            ['url' => 'https://www.symfony.com', 'html' => '<h1>Symfony</h1>'],
        ], $firecrawl->crawl('https://www.symfony.com'));
        $this->assertSame(['html'], json_decode($response->getRequestOptions()['body'], true)['scrapeOptions']['formats']);
    }

    public function testCrawlThrowsWhenTheCrawlFails()
    {
        $httpClient = new MockHttpClient([
            JsonMockResponse::fromFile(__DIR__.'/Fixtures/crawl-wait.json'),
            new JsonMockResponse(['status' => 'failed', 'total' => 0, 'completed' => 0, 'data' => []]),
        ]);

        $firecrawl = new Firecrawl($httpClient, 'test', 'https://127.0.0.1:3002');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The Firecrawl crawl "123-456-789" of "https://www.symfony.com" ended with the status "failed".');

        $firecrawl->crawl('https://www.symfony.com');
    }

    public function testCrawlStopsWaitingAfterTheTimeout()
    {
        $clock = self::mockTime();
        $startedAt = $clock->now();

        $cancelResponse = new JsonMockResponse(['status' => 'cancelled']);
        $httpClient = new MockHttpClient([
            JsonMockResponse::fromFile(__DIR__.'/Fixtures/crawl-wait.json'),
            JsonMockResponse::fromFile(__DIR__.'/Fixtures/crawl-status.json'),
            JsonMockResponse::fromFile(__DIR__.'/Fixtures/crawl-status.json'),
            JsonMockResponse::fromFile(__DIR__.'/Fixtures/crawl-status.json'),
            $cancelResponse,
        ]);

        $firecrawl = new Firecrawl($httpClient, 'test', 'https://127.0.0.1:3002', ['markdown'], 4);

        try {
            $firecrawl->crawl('https://www.symfony.com');
            $this->fail('The crawl should stop waiting after its timeout.');
        } catch (ToolErrorException $e) {
            $this->assertSame('The Firecrawl crawl "123-456-789" of "https://www.symfony.com" did not complete within 4 seconds, try again with a lower limit.', $e->getMessage());
        }

        $this->assertEquals($startedAt->modify('+4 seconds'), $clock->now());
        $this->assertSame(5, $httpClient->getRequestsCount());
        $this->assertSame('DELETE', $cancelResponse->getRequestMethod());
        $this->assertSame('https://127.0.0.1:3002/v2/crawl/123-456-789', $cancelResponse->getRequestUrl());
    }

    public function testCrawlReportsTheTimeoutWhenTheCancellationFails()
    {
        self::mockTime();

        $httpClient = new MockHttpClient([
            JsonMockResponse::fromFile(__DIR__.'/Fixtures/crawl-wait.json'),
            JsonMockResponse::fromFile(__DIR__.'/Fixtures/crawl-status.json'),
            JsonMockResponse::fromFile(__DIR__.'/Fixtures/crawl-status.json'),
            new MockResponse('', ['error' => 'Connection refused']),
        ]);

        $firecrawl = new Firecrawl($httpClient, 'test', 'https://127.0.0.1:3002', ['markdown'], 1);

        $this->expectException(ToolErrorException::class);
        $this->expectExceptionMessage('did not complete within 1 seconds');

        $firecrawl->crawl('https://www.symfony.com');
    }

    public function testCrawlIsCancelledWhenAStatusRequestFails()
    {
        $cancelResponse = new JsonMockResponse(['status' => 'cancelled']);
        $httpClient = new MockHttpClient([
            JsonMockResponse::fromFile(__DIR__.'/Fixtures/crawl-wait.json'),
            new JsonMockResponse(['error' => 'Request rate limit exceeded.'], ['http_code' => 429]),
            $cancelResponse,
        ]);

        $firecrawl = new Firecrawl($httpClient, 'test', 'https://127.0.0.1:3002');

        try {
            $firecrawl->crawl('https://www.symfony.com');
            $this->fail('The failed status request should be reported.');
        } catch (ClientException $e) {
            $this->assertSame(429, $e->getResponse()->getStatusCode());
        }

        $this->assertSame(3, $httpClient->getRequestsCount());
        $this->assertSame('DELETE', $cancelResponse->getRequestMethod());
        $this->assertSame('https://127.0.0.1:3002/v2/crawl/123-456-789', $cancelResponse->getRequestUrl());
    }

    public function testConstructorRejectsUnsupportedFormat()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The Firecrawl format "screenshot" is not supported, use one of "markdown", "html".');

        new Firecrawl(new MockHttpClient(), 'test', 'https://127.0.0.1:3002', ['markdown', 'screenshot']); // @phpstan-ignore argument.type (testing invalid value)
    }

    public function testConstructorRequiresAFormat()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('At least one Firecrawl format must be given.');

        new Firecrawl(new MockHttpClient(), 'test', 'https://127.0.0.1:3002', []);
    }

    public function testConstructorRejectsACrawlTimeoutBelowOneSecond()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The Firecrawl crawl timeout must be at least one second, "0" given.');

        new Firecrawl(new MockHttpClient(), 'test', 'https://127.0.0.1:3002', ['markdown'], 0);
    }

    public function testMap()
    {
        $response = JsonMockResponse::fromFile(__DIR__.'/Fixtures/map.json');
        $httpClient = new MockHttpClient($response);

        $firecrawl = new Firecrawl($httpClient, 'test', 'https://127.0.0.1:3002');

        $mapping = $firecrawl->map('https://www.symfony.com');

        $this->assertSame([
            'url' => 'https://www.symfony.com',
            'links' => [
                'https://firecrawl.dev',
                'https://www.firecrawl.dev/pricing',
                'https://www.firecrawl.dev/blog',
                'https://www.firecrawl.dev/playground',
                'https://www.firecrawl.dev/smart-crawl',
            ],
        ], $mapping);
        $this->assertSame(1, $httpClient->getRequestsCount());

        $this->assertSame('POST', $response->getRequestMethod());
        $this->assertSame('https://127.0.0.1:3002/v2/map', $response->getRequestUrl());
        $this->assertSame(['url' => 'https://www.symfony.com'], json_decode($response->getRequestOptions()['body'], true));
    }

    public function testEffects()
    {
        $effects = [];
        foreach ((new ReflectionToolFactory())->getTool(Firecrawl::class) as $tool) {
            $effects[$tool->getName()] = $tool->getEffects();
        }

        $this->assertSame([
            'firecrawl_search' => [Effect::ReadOnly, Effect::OpenWorld],
            'firecrawl_scrape' => [Effect::ReadOnly, Effect::OpenWorld],
            'firecrawl_crawl' => [Effect::ReadOnly, Effect::OpenWorld],
            'firecrawl_map' => [Effect::ReadOnly, Effect::OpenWorld],
        ], $effects);
    }
}
