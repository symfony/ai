<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\Scraper\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Bridge\Scraper\Scraper;
use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\ToolFactory\ReflectionToolFactory;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class ScraperTest extends TestCase
{
    public function testInvoke()
    {
        $htmlContent = file_get_contents(__DIR__.'/Fixtures/page.html');
        $response = new MockResponse($htmlContent);
        $httpClient = new MockHttpClient($response);

        $scraper = new Scraper($httpClient);

        $result = $scraper('https://example.com', new SourceCollection());

        $this->assertArrayHasKey('title', $result);
        $this->assertArrayHasKey('content', $result);
        $this->assertSame('Example Page Title', $result['title']);
        $this->assertStringContainsString('Welcome to Example Page', $result['content']);
        $this->assertStringContainsString('This is some visible text content.', $result['content']);
    }

    public function testSourceIsAdded()
    {
        $htmlContent = file_get_contents(__DIR__.'/Fixtures/page.html');
        $response = new MockResponse($htmlContent);
        $httpClient = new MockHttpClient($response);

        $scraper = new Scraper($httpClient);

        $sourceCollection = new SourceCollection();
        $scraper('https://example.com', $sourceCollection);

        $sources = $sourceCollection->all();
        $this->assertCount(1, $sources);
        $this->assertSame('Example Page Title', $sources[0]->getName());
        $this->assertSame('https://example.com', $sources[0]->getReference());
        $this->assertStringContainsString('Welcome to Example Page', $sources[0]->getContent());
    }

    #[TestWith(['http://127.0.0.1/'])]
    #[TestWith(['http://10.0.0.1/'])]
    #[TestWith(['http://169.254.169.254/'])]
    #[TestWith(['http://[::1]/'])]
    public function testDefaultHttpClientBlocksPrivateNetworks(string $url)
    {
        $scraper = new Scraper();

        $this->expectException(TransportExceptionInterface::class);
        $this->expectExceptionMessage('is blocked');

        $scraper($url, new SourceCollection());
    }

    public function testGivenHttpClientIsUsedAsIs()
    {
        $httpClient = new MockHttpClient(new MockResponse(file_get_contents(__DIR__.'/Fixtures/page.html')));

        $scraper = new Scraper($httpClient);

        $this->assertSame('Example Page Title', $scraper('http://127.0.0.1/', new SourceCollection())['title']);
    }

    public function testPageLargerThanMaxReadSizeIsRejected()
    {
        $response = new MockResponse(['<html><head><title>Title</title></head>', '<body>'.str_repeat('a', 100).'</body></html>']);
        $httpClient = new MockHttpClient($response);

        $scraper = new Scraper($httpClient, 64);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Page "https://example.com" exceeds maximum read size of 64 bytes.');

        $scraper('https://example.com', new SourceCollection());
    }

    public function testPageOfMaxReadSizeIsLoaded()
    {
        $htmlContent = file_get_contents(__DIR__.'/Fixtures/page.html');
        $httpClient = new MockHttpClient(new MockResponse(str_split($htmlContent, 100)));

        $scraper = new Scraper($httpClient, \strlen($htmlContent));

        $this->assertSame('Example Page Title', $scraper('https://example.com', new SourceCollection())['title']);
    }

    public function testErrorStatusCodeIsNotScraped()
    {
        $response = new MockResponse(file_get_contents(__DIR__.'/Fixtures/page.html'), ['http_code' => 404]);
        $httpClient = new MockHttpClient($response);

        $scraper = new Scraper($httpClient);

        $this->expectException(ClientExceptionInterface::class);

        $scraper('https://example.com', new SourceCollection());
    }

    public function testEffects()
    {
        $tools = iterator_to_array((new ReflectionToolFactory())->getTool(Scraper::class), false);

        $this->assertCount(1, $tools);
        $this->assertSame([Effect::ReadOnly, Effect::OpenWorld], $tools[0]->getEffects());
    }
}
