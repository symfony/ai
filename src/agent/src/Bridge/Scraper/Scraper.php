<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\Scraper;

use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesInterface;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesTrait;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Platform\Tool\ToolEffectHints;
use Symfony\Component\DomCrawler\Crawler as DomCrawler;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsTool('scraper', 'Loads the visible text and title of a website by URL.', effectHints: new ToolEffectHints(true))]
final class Scraper implements HasSourcesInterface
{
    use HasSourcesTrait;

    private readonly HttpClientInterface $httpClient;

    /**
     * @param HttpClientInterface|null $httpClient  Defaults to a client that cannot reach private networks
     * @param int                      $maxReadSize Maximum size of a page in bytes
     */
    public function __construct(
        ?HttpClientInterface $httpClient = null,
        private readonly int $maxReadSize = 10485760,
    ) {
        if (!class_exists(DomCrawler::class)) {
            throw new RuntimeException('For using the Scraper tool, the symfony/dom-crawler package is required. Try running "composer require symfony/dom-crawler".');
        }

        $this->httpClient = $httpClient ?? new NoPrivateNetworkHttpClient(HttpClient::create(['max_duration' => 30]));
    }

    /**
     * @param string $url the URL of the page to load data from
     *
     * @return array{title: string, content: string}
     */
    public function __invoke(string $url): array
    {
        $response = $this->httpClient->request('GET', $url);
        // Throws on error status codes, which reading the chunks alone does not
        $response->getHeaders();

        $html = '';
        foreach ($this->httpClient->stream($response) as $chunk) {
            $html .= $chunk->getContent();

            if (\strlen($html) > $this->maxReadSize) {
                $response->cancel();

                throw new RuntimeException(\sprintf('Page "%s" exceeds maximum read size of %d bytes.', $url, $this->maxReadSize));
            }
        }

        $crawler = new DomCrawler($html);

        $title = $crawler->filter('title')->text();
        $content = $crawler->filter('body')->text();

        $this->addSource(new Source($title, $url, $content));

        return [
            'title' => $title,
            'content' => $content,
        ];
    }
}
