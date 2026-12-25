<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Tests\Document\Loader;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Store\Document\Loader\RssFeedLoader;
use Symfony\AI\Store\Document\TextDocument;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\Uuid;

/**
 * @author Niklas Grießer <niklas@griesser.me>
 */
final class RssFeedLoaderTest extends TestCase
{
    public function testLoadWithNullSource()
    {
        $httpClient = new MockHttpClient([]);
        $loader = new RssFeedLoader($httpClient);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('"%s" requires a URL as source, null given.', RssFeedLoader::class));

        iterator_to_array($loader->load(null));
    }

    public function testLoadWithValidRssFeed()
    {
        $httpClient = new MockHttpClient([MockResponse::fromFile(__DIR__.'/../../Fixtures/symfony-blog.rss')]);
        $loader = new RssFeedLoader($httpClient);

        $documents = iterator_to_array($loader->load('https://feeds.feedburner.com/symfony/blog'));
        $this->assertCount(10, $documents);

        $firstDocument = $documents[0];
        $this->assertInstanceOf(TextDocument::class, $firstDocument);
        $this->assertStringStartsWith('Title: Save the date, SymfonyDay Montreal 2026!', $firstDocument->getContent());
        $this->assertStringContainsString('Date: 2025-09-11 14:30', $firstDocument->getContent());
        $this->assertStringContainsString('SymfonyDay Montreal is happening on', $firstDocument->getContent());

        $firstMetadata = $firstDocument->getMetadata();
        $this->assertSame('Save the date, SymfonyDay Montreal 2026!', $firstMetadata['title']);
        $this->assertSame('https://symfony.com/blog/save-the-date-symfonyday-montreal-2026?utm_source=Symfony%20Blog%20Feed&utm_medium=feed', $firstMetadata['link']);
        $this->assertSame('Paola Suárez', $firstMetadata['author']);
        $this->assertSame('2025-09-11 14:30', $firstMetadata['date']);
    }

    public function testLoadWithInvalidRssFeed()
    {
        $httpClient = new MockHttpClient([new MockResponse('not XML at all')]);
        $loader = new RssFeedLoader($httpClient);

        $documents = iterator_to_array($loader->load('https://feeds.feedburner.com/symfony/blog'));
        $this->assertCount(0, $documents);
    }

    public function testLoadWithHttpError()
    {
        $httpClient = new MockHttpClient([new MockResponse('Page not found', ['http_code' => 404])]);
        $loader = new RssFeedLoader($httpClient);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Failed to fetch RSS feed/');

        iterator_to_array($loader->load('https://feeds.feedburner.com/symfony/blog'));
    }

    public function testLoadWithEmptyFeed()
    {
        $emptyFeedXml = <<<XML
<?xml version="1.0" encoding="UTF-8" ?>
<rss version="2.0">
    <channel>
        <title>Empty Feed</title>
        <link>https://example.com/</link>
        <description>An empty RSS feed</description>
    </channel>
</rss>
XML;

        $httpClient = new MockHttpClient([new MockResponse($emptyFeedXml)]);
        $loader = new RssFeedLoader($httpClient);

        $documents = iterator_to_array($loader->load('https://example.com/feed.xml'));
        $this->assertCount(0, $documents);
    }

    public function testLoadWithHttpClientException()
    {
        $httpClient = new MockHttpClient([new MockResponse('', ['http_code' => 404])]);
        $loader = new RssFeedLoader($httpClient);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Failed to fetch RSS feed/');

        iterator_to_array($loader->load('https://example.com/non-existent-feed.xml'));
    }

    public function testLoadWithMalformedXml()
    {
        $httpClient = new MockHttpClient([new MockResponse('Not XML at all')]);
        $loader = new RssFeedLoader($httpClient);

        $documents = iterator_to_array($loader->load('https://example.com/malformed-feed.xml'));
        $this->assertCount(0, $documents);
    }

    public function testLoadReturnsIterableOfTextDocuments()
    {
        $httpClient = new MockHttpClient([MockResponse::fromFile(__DIR__.'/../../Fixtures/symfony-blog.rss')]);
        $loader = new RssFeedLoader($httpClient);
        $result = $loader->load('https://feeds.feedburner.com/symfony/blog');

        foreach ($result as $document) {
            $this->assertInstanceOf(TextDocument::class, $document);
            $this->assertTrue(Uuid::isValid($document->getId()));
            $this->assertNotEmpty($document->getContent());
        }
    }

    public function testLoadGeneratesConsistentUuids()
    {
        $httpClient = new MockHttpClient([MockResponse::fromFile(__DIR__.'/../../Fixtures/symfony-blog.rss')]);
        $loader = new RssFeedLoader($httpClient);
        $documents1 = iterator_to_array($loader->load('https://feeds.feedburner.com/symfony/blog'));

        // Load same feed again
        $httpClient2 = new MockHttpClient([MockResponse::fromFile(__DIR__.'/../../Fixtures/symfony-blog.rss')]);
        $loader2 = new RssFeedLoader($httpClient2);
        $documents2 = iterator_to_array($loader2->load('https://feeds.feedburner.com/symfony/blog'));

        $this->assertCount(10, $documents1);
        $this->assertCount(10, $documents2);

        // UUIDs should be identical for same content
        $this->assertEquals($documents1[0]->getId(), $documents2[0]->getId());
        $this->assertEquals($documents1[1]->getId(), $documents2[1]->getId());
    }

    #[DataProvider('provideGuids')]
    public function testLoadGeneratesSameIdWhenLoadingSameFeedTwice(?string $guid)
    {
        $firstId = $this->loadSingleDocumentId('https://feed-a.example/feed.xml', $guid);
        $secondId = $this->loadSingleDocumentId('https://feed-a.example/feed.xml', $guid);

        $this->assertTrue(Uuid::isValid($firstId));
        $this->assertSame($firstId, $secondId);
    }

    #[DataProvider('provideGuids')]
    public function testLoadGeneratesDifferentIdsForSameItemInDifferentFeeds(?string $guid)
    {
        $firstFeedId = $this->loadSingleDocumentId('https://feed-a.example/feed.xml', $guid);
        $secondFeedId = $this->loadSingleDocumentId('https://feed-b.example/feed.xml', $guid);

        $this->assertNotSame($firstFeedId, $secondFeedId);
    }

    #[DataProvider('provideGuids')]
    public function testLoadDerivesIdsFromUuidNamespaceOption(?string $guid)
    {
        $defaultId = $this->loadSingleDocumentId('https://feed-a.example/feed.xml', $guid);
        $namespacedId = $this->loadSingleDocumentId('https://feed-a.example/feed.xml', $guid, [
            RssFeedLoader::OPTION_UUID_NAMESPACE => '6ba7b811-9dad-11d1-80b4-00c04fd430c8',
        ]);

        $this->assertNotSame($defaultId, $namespacedId);
        if (null !== $guid) {
            $this->assertNotSame($guid, $namespacedId);
        }
    }

    #[DataProvider('provideNamespaceDeclarations')]
    public function testLoadFeedNotDeclaringTheNamespacesOfOptionalElements(string $namespaces)
    {
        $feed = <<<XML
            <?xml version="1.0" encoding="UTF-8" ?>
            <rss version="2.0"{$namespaces}>
                <channel>
                    <title>Feed</title>
                    <link>https://example.com/</link>
                    <description>Feed</description>
                    <item>
                        <title>Post</title>
                        <link>https://example.com/post-1</link>
                        <pubDate>Tue, 01 Dec 2026 10:00:00 +0000</pubDate>
                        <description>Post content</description>
                    </item>
                </channel>
            </rss>
            XML;

        $loader = new RssFeedLoader(new MockHttpClient([new MockResponse($feed)]));
        $documents = iterator_to_array($loader->load('https://example.com/feed.xml'));

        $this->assertCount(1, $documents);
        $this->assertSame('Post', $documents[0]->getMetadata()['title']);
        $this->assertNull($documents[0]->getMetadata()['author']);
        $this->assertNull($documents[0]->getMetadata()['content']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideNamespaceDeclarations(): iterable
    {
        yield 'no namespace' => [''];
        yield 'dc only' => [' xmlns:dc="http://purl.org/dc/elements/1.1/"'];
        yield 'content only' => [' xmlns:content="http://purl.org/rss/1.0/modules/content/"'];
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function provideGuids(): iterable
    {
        yield 'uuid guid' => ['0b2a3c5e-8f1d-4a6b-9c7e-2d4f6a8b0c1e'];
        yield 'url guid' => ['https://example.com/post-1'];
        yield 'no guid' => [null];
    }

    /**
     * @param array{uuid_namespace?: string} $options
     */
    private function loadSingleDocumentId(string $feedUrl, ?string $guid, array $options = []): string
    {
        $guidElement = null !== $guid ? '<guid isPermaLink="false">'.$guid.'</guid>' : '';
        $feed = <<<XML
            <?xml version="1.0" encoding="UTF-8" ?>
            <rss version="2.0" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:content="http://purl.org/rss/1.0/modules/content/">
                <channel>
                    <title>Feed</title>
                    <link>https://example.com/</link>
                    <description>Feed</description>
                    <item>
                        <title>Post</title>
                        <link>https://example.com/post-1</link>
                        {$guidElement}
                        <pubDate>Tue, 01 Dec 2026 10:00:00 +0000</pubDate>
                        <description>Post content</description>
                    </item>
                </channel>
            </rss>
            XML;

        $loader = new RssFeedLoader(new MockHttpClient([new MockResponse($feed)]));
        $documents = iterator_to_array($loader->load($feedUrl, $options));
        $this->assertCount(1, $documents);

        return (string) $documents[0]->getId();
    }
}
