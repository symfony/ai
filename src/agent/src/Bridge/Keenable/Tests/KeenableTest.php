<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\Keenable\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Bridge\Keenable\Keenable;
use Symfony\AI\Agent\Toolbox\Exception\ToolErrorException;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\ToolFactory\ReflectionToolFactory;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class KeenableTest extends TestCase
{
    #[TestWith([null])]
    #[TestWith([''])]
    public function testPublicEndpointsAreUsedWithoutApiKey(?string $apiKey)
    {
        $search = JsonMockResponse::fromFile(__DIR__.'/Fixtures/search.json');
        $fetch = JsonMockResponse::fromFile(__DIR__.'/Fixtures/fetch.json');
        $keenable = new Keenable(new MockHttpClient([$search, $fetch]), $apiKey, 'My App');

        $keenable->search('Symfony AI component', new SourceCollection());
        $keenable->fetch(['https://symfony.com/doc/current/ai/index.html'], new SourceCollection());

        $this->assertSame('https://api.keenable.ai/v1/search/public', $search->getRequestUrl());
        $this->assertSame('https://api.keenable.ai/v1/fetch/public', $fetch->getRequestUrl());

        foreach ([$search, $fetch] as $response) {
            $this->assertSame('POST', $response->getRequestMethod());
            $headers = $response->getRequestOptions()['normalized_headers'];
            $this->assertSame(['X-Keenable-Title: My App'], $headers['x-keenable-title']);
            $this->assertArrayNotHasKey('x-api-key', $headers);
        }
    }

    public function testKeyedEndpointsAreUsedWithApiKey()
    {
        $search = JsonMockResponse::fromFile(__DIR__.'/Fixtures/search.json');
        $fetch = JsonMockResponse::fromFile(__DIR__.'/Fixtures/fetch.json');
        $keenable = new Keenable(new MockHttpClient([$search, $fetch]), 'test-api-key');

        $keenable->search('Symfony AI component', new SourceCollection());
        $keenable->fetch(['https://symfony.com/doc/current/ai/index.html'], new SourceCollection());

        $this->assertSame('https://api.keenable.ai/v1/search', $search->getRequestUrl());
        $this->assertSame('https://api.keenable.ai/v1/fetch', $fetch->getRequestUrl());

        foreach ([$search, $fetch] as $response) {
            $headers = $response->getRequestOptions()['normalized_headers'];
            $this->assertSame(['X-API-Key: test-api-key'], $headers['x-api-key']);
            $this->assertArrayNotHasKey('x-keenable-title', $headers);
        }
    }

    public function testSearchSendsQueryAndOptions()
    {
        $response = JsonMockResponse::fromFile(__DIR__.'/Fixtures/search.json');
        $keenable = new Keenable(new MockHttpClient($response), null, 'Symfony AI', ['mode' => 'realtime']);

        $keenable->search('Symfony AI component', new SourceCollection(), 3);

        $this->assertSame([
            'snippet_max_length' => 1000,
            'mode' => 'realtime',
            'query' => 'Symfony AI component',
            'max_results' => 3,
        ], json_decode($response->getRequestOptions()['body'], true));
    }

    public function testSearchReturnsResultsAndAddsSources()
    {
        $keenable = new Keenable(new MockHttpClient(JsonMockResponse::fromFile(__DIR__.'/Fixtures/search.json')));

        $sourceCollection = new SourceCollection();
        $results = $keenable->search('Symfony AI component', $sourceCollection);

        $this->assertCount(2, $results);
        $this->assertSame(['title', 'url', 'snippet', 'published_at'], array_keys($results[0]));
        $this->assertSame('https://symfony.com/ai', $results[0]['url']);
        $this->assertNull($results[0]['published_at']);

        $sources = $sourceCollection->all();
        $this->assertCount(2, $sources);
        $this->assertSame($results[0]['title'], $sources[0]->getName());
        $this->assertSame('https://symfony.com/ai', $sources[0]->getReference());
        $this->assertSame($results[0]['snippet'], $sources[0]->getContent());
    }

    public function testSearchHandlesMissingSnippetAndEmptyResults()
    {
        $keenable = new Keenable(new MockHttpClient([
            new JsonMockResponse(['results' => [['title' => 'Example', 'url' => 'https://example.com', 'published_at' => '2026-10-30T00:00:00Z']]]),
            new JsonMockResponse(['results' => []]),
        ]));

        $this->assertSame([[
            'title' => 'Example',
            'url' => 'https://example.com',
            'snippet' => '',
            'published_at' => '2026-10-30T00:00:00Z',
        ]], $keenable->search('example', new SourceCollection()));
        $this->assertSame([], $keenable->search('nothing', new SourceCollection()));
    }

    public function testFetchSendsUrlsAndOptions()
    {
        $response = JsonMockResponse::fromFile(__DIR__.'/Fixtures/fetch.json');
        $keenable = new Keenable(new MockHttpClient($response), null, 'Symfony AI', [], ['content' => ['prompt' => 'Summarize'], 'retrieval' => ['max_age_hours' => 24]]);

        $keenable->fetch(['https://symfony.com/a', 'https://symfony.com/b'], new SourceCollection());

        $this->assertSame([
            'content' => ['max_chars' => 20000, 'prompt' => 'Summarize'],
            'retrieval' => ['max_age_hours' => 24],
            'urls' => ['https://symfony.com/a', 'https://symfony.com/b'],
        ], json_decode($response->getRequestOptions()['body'], true));
    }

    public function testDefaultSizeLimits()
    {
        $search = JsonMockResponse::fromFile(__DIR__.'/Fixtures/search.json');
        $fetch = JsonMockResponse::fromFile(__DIR__.'/Fixtures/fetch.json');
        $keenable = new Keenable(new MockHttpClient([$search, $fetch]));

        $keenable->search('Symfony', new SourceCollection());
        $keenable->fetch(['https://symfony.com/a'], new SourceCollection());

        $this->assertSame(['snippet_max_length' => 1000, 'query' => 'Symfony', 'max_results' => 5], json_decode($search->getRequestOptions()['body'], true));
        $this->assertSame(['content' => ['max_chars' => 20000], 'urls' => ['https://symfony.com/a']], json_decode($fetch->getRequestOptions()['body'], true));
    }

    public function testSizeLimitsCanBeOverridden()
    {
        $search = JsonMockResponse::fromFile(__DIR__.'/Fixtures/search.json');
        $fetch = JsonMockResponse::fromFile(__DIR__.'/Fixtures/fetch.json');
        $keenable = new Keenable(new MockHttpClient([$search, $fetch]), null, 'Symfony AI', ['snippet_max_length' => 500], ['content' => ['max_chars' => 5000]]);

        $keenable->search('Symfony', new SourceCollection());
        $keenable->fetch(['https://symfony.com/a'], new SourceCollection());

        $this->assertSame(500, json_decode($search->getRequestOptions()['body'], true)['snippet_max_length']);
        $this->assertSame(['max_chars' => 5000], json_decode($fetch->getRequestOptions()['body'], true)['content']);
    }

    public function testFetchReportsIncompletePages()
    {
        $page = [
            'url' => 'https://example.com',
            'content' => 'Example',
            'truncated' => true,
            'total_chars' => 30000,
            'stale' => true,
            'answer_error' => ['code' => 'summary_failed', 'message' => 'the answer could not be generated'],
            'warnings' => [['code' => 'prompt_input_truncated', 'path' => '/content/prompt', 'message' => 'read only the first 500,000']],
        ];
        $keenable = new Keenable(new MockHttpClient(new JsonMockResponse(['results' => [$page]])));

        $this->assertEquals([$page], $keenable->fetch(['https://example.com'], new SourceCollection()));
    }

    public function testFetchReturnsPagesAndErrors()
    {
        $keenable = new Keenable(new MockHttpClient(JsonMockResponse::fromFile(__DIR__.'/Fixtures/fetch.json')));

        $sourceCollection = new SourceCollection();
        $pages = $keenable->fetch(['https://symfony.com/doc/current/ai/index.html', 'https://symfony.com/nope-404-xyz'], $sourceCollection);

        $this->assertCount(2, $pages);
        $this->assertSame('Symfony AI Documentation', $pages[0]['title']);
        $this->assertStringStartsWith('# Symfony AI Documentation', $pages[0]['content']);
        $this->assertTrue($pages[0]['truncated']);
        $this->assertArrayNotHasKey('favicon', $pages[0]);
        $this->assertSame([
            'url' => 'https://symfony.com/nope-404-xyz',
            'error' => 'The page does not exist at this URL. Check that the URL is correct.',
        ], $pages[1]);

        $sources = $sourceCollection->all();
        $this->assertCount(1, $sources);
        $this->assertSame('Symfony AI Documentation', $sources[0]->getName());
        $this->assertSame('https://symfony.com/doc/current/ai/index.html', $sources[0]->getReference());
    }

    public function testFetchUsesUrlAsSourceNameOfPagesWithoutTitle()
    {
        $keenable = new Keenable(new MockHttpClient(new JsonMockResponse(['results' => [
            ['url' => 'https://example.com/report.pdf', 'content' => 'Report'],
        ]])));

        $sources = new SourceCollection();
        $keenable->fetch(['https://example.com/report.pdf'], $sources);

        $this->assertSame('https://example.com/report.pdf', $sources->all()[0]->getName());
    }

    public function testFailedRequestTellsTheModelWhy()
    {
        $keenable = new Keenable(new MockHttpClient(JsonMockResponse::fromFile(__DIR__.'/Fixtures/error.json', ['http_code' => 403])));

        $this->expectException(ToolErrorException::class);
        $this->expectExceptionMessage('The Keenable "fetch" failed with HTTP status 403: "Fetching from private/internal hosts is not allowed"');

        $keenable->fetch(['http://localhost/'], new SourceCollection());
    }

    public function testFailedRequestWithoutJsonBody()
    {
        $keenable = new Keenable(new MockHttpClient(new MockResponse('<html>Bad Gateway</html>', ['http_code' => 502])));

        $this->expectException(ToolErrorException::class);
        $this->expectExceptionMessage('The Keenable "search" failed with HTTP status 502: "Unknown error"');

        $keenable->search('Symfony', new SourceCollection());
    }

    public function testToolDefinitions()
    {
        $tools = [];
        foreach ((new ReflectionToolFactory())->getTool(Keenable::class) as $tool) {
            $tools[$tool->getName()] = $tool;
        }

        $this->assertSame(['keenable_search', 'keenable_fetch'], array_keys($tools));

        foreach ($tools as $tool) {
            $this->assertSame([Effect::ReadOnly, Effect::OpenWorld], $tool->getEffects());
        }

        $this->assertSame(['query', 'maxResults'], array_keys($tools['keenable_search']->getParameters()['properties']));
        $this->assertSame(['query'], $tools['keenable_search']->getParameters()['required']);
        $this->assertSame(['urls'], array_keys($tools['keenable_fetch']->getParameters()['properties']));
        $this->assertSame(['urls'], $tools['keenable_fetch']->getParameters()['required']);
        $this->assertSame(10, $tools['keenable_fetch']->getParameters()['properties']['urls']['maxItems']);
    }
}
