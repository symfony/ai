<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Knowledge\YouTube;

use App\Knowledge\YouTube\SearchResult;
use App\Knowledge\YouTube\VideoSearch;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class VideoSearchTest extends TestCase
{
    public function testVideosAreFoundBetweenAdsAndShelves()
    {
        $search = new VideoSearch(new MockHttpClient(new MockResponse((string) file_get_contents(__DIR__.'/Fixtures/search.json'))));

        $results = $search('symfony ai');

        $this->assertEquals([
            new SearchResult('aaaaaaaaaaa', 'Symfony AI in ', 'Symfony', '39:45', '10 months ago'),
            new SearchResult('bbbbbbbbbbb', 'Nested in a shelf', 'Other channel', '1:02', '2 years ago'),
            new SearchResult('ccccccccccc', 'Split title'),
        ], $results);
        $this->assertSame('https://i.ytimg.com/vi/aaaaaaaaaaa/mqdefault.jpg', $results[0]->getThumbnail());
    }

    public function testResultsAreLimited()
    {
        $search = new VideoSearch(new MockHttpClient(new MockResponse((string) file_get_contents(__DIR__.'/Fixtures/search.json'))));

        $this->assertCount(2, $search('symfony ai', 2));
    }

    public function testTheWebClientIsAskedForVideosOnly()
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $body = json_decode($options['body'], true);

            $this->assertSame('POST', $method);
            $this->assertStringStartsWith('https://www.youtube.com/youtubei/v1/search', $url);
            $this->assertSame('symfony ai', $body['query']);
            $this->assertSame('WEB', $body['context']['client']['clientName']);
            $this->assertSame('EgIQAQ==', $body['params']);

            return new JsonMockResponse(['contents' => []]);
        });

        $this->assertSame([], (new VideoSearch($httpClient))('symfony ai'));
    }
}
