<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\Firecrawl;

use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Exception\ToolErrorException;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesInterface;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesTrait;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\Component\Clock\Clock;
use Symfony\Component\JsonSchema\Attribute\JsonSchemaConstraint;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 *
 * @see https://www.firecrawl.dev/
 */
#[AsTool('firecrawl_search', description: 'Search the web and return matching pages with title, url and excerpt', method: 'search', effects: [Effect::ReadOnly, Effect::OpenWorld])]
#[AsTool('firecrawl_scrape', description: 'Allow to scrape website using url', method: 'scrape', effects: [Effect::ReadOnly, Effect::OpenWorld])]
#[AsTool('firecrawl_crawl', description: 'Allow to crawl website using url', method: 'crawl', effects: [Effect::ReadOnly, Effect::OpenWorld])]
#[AsTool('firecrawl_map', description: 'Allow to retrieve all urls from a website using url', method: 'map', effects: [Effect::ReadOnly, Effect::OpenWorld])]
final class Firecrawl implements HasSourcesInterface
{
    use HasSourcesTrait;

    private const SUPPORTED_FORMATS = ['markdown', 'html'];

    /**
     * @param list<'markdown'|'html'> $formats      The formats of the pages returned by scrape() and crawl()
     * @param int                     $crawlTimeout The number of seconds that crawl() waits for a crawl to complete
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly string $endpoint,
        private readonly array $formats = ['markdown'],
        private readonly int $crawlTimeout = 300,
    ) {
        if ([] === $formats) {
            throw new InvalidArgumentException('At least one Firecrawl format must be given.');
        }

        foreach ($formats as $format) {
            if (!\in_array($format, self::SUPPORTED_FORMATS, true)) {
                throw new InvalidArgumentException(\sprintf('The Firecrawl format "%s" is not supported, use one of "%s".', $format, implode('", "', self::SUPPORTED_FORMATS)));
            }
        }

        if ($crawlTimeout < 1) {
            throw new InvalidArgumentException(\sprintf('The Firecrawl crawl timeout must be at least one second, "%d" given.', $crawlTimeout));
        }
    }

    /**
     * @param string $query The search query
     * @param int    $limit The maximum number of results to return
     *
     * @return array<int, array{
     *     title: string,
     *     url: string,
     *     description: string,
     * }>
     */
    public function search(
        #[JsonSchemaConstraint(maxLength: 500)]
        string $query,
        #[JsonSchemaConstraint(minimum: 1, maximum: 20)]
        int $limit = 5,
    ): array {
        $response = $this->httpClient->request('POST', \sprintf('%s/v2/search', $this->endpoint), [
            'auth_bearer' => $this->apiKey,
            'json' => [
                'query' => $query,
                'limit' => $limit,
                'sources' => ['web'],
                'origin' => 'symfony-ai',
            ],
        ]);

        $results = $response->toArray()['data']['web'] ?? [];

        foreach ($results as $result) {
            $this->addSource(new Source($result['title'] ?? '', $result['url'], $result['description'] ?? ''));
        }

        return array_map(static fn (array $result): array => [
            'title' => $result['title'] ?? '',
            'url' => $result['url'],
            'description' => $result['description'] ?? '',
        ], $results);
    }

    /**
     * @return array{
     *     url: string,
     *     markdown?: string,
     *     html?: string,
     * }
     */
    public function scrape(string $url): array
    {
        $response = $this->httpClient->request('POST', \sprintf('%s/v2/scrape', $this->endpoint), [
            'auth_bearer' => $this->apiKey,
            'json' => [
                'url' => $url,
                'formats' => $this->formats,
            ],
        ]);

        return $this->toPage($url, $response->toArray()['data'] ?? []);
    }

    /**
     * @param int $limit The maximum number of pages to crawl
     *
     * @return array<int, array{
     *     url: string,
     *     markdown?: string,
     *     html?: string,
     * }>|array{}
     */
    public function crawl(
        string $url,
        #[JsonSchemaConstraint(minimum: 1, maximum: 50)]
        int $limit = 10,
    ): array {
        $response = $this->httpClient->request('POST', \sprintf('%s/v2/crawl', $this->endpoint), [
            'auth_bearer' => $this->apiKey,
            'json' => [
                'url' => $url,
                'limit' => $limit,
                'scrapeOptions' => [
                    'formats' => $this->formats,
                ],
            ],
        ]);

        $crawlId = $response->toArray()['id'];
        $statusUrl = \sprintf('%s/v2/crawl/%s', $this->endpoint, $crawlId);
        $deadline = Clock::get()->now()->modify(\sprintf('+%d seconds', $this->crawlTimeout));

        try {
            while ('scraping' === ($crawlingPayload = $this->requestCrawlStatus($statusUrl))['status']) {
                if (Clock::get()->now() >= $deadline) {
                    $this->cancelCrawl($statusUrl);

                    throw new ToolErrorException(\sprintf('The Firecrawl crawl "%s" of "%s" did not complete within %d seconds, try again with a lower limit.', $crawlId, $url, $this->crawlTimeout));
                }

                Clock::get()->sleep(2);
            }
        } catch (ExceptionInterface $e) {
            $this->cancelCrawl($statusUrl);

            throw $e;
        }

        if ('completed' !== $crawlingPayload['status']) {
            throw new RuntimeException(\sprintf('The Firecrawl crawl "%s" of "%s" ended with the status "%s".', $crawlId, $url, $crawlingPayload['status']));
        }

        $scrapedItems = $crawlingPayload['data'] ?? [];

        // a completed crawl larger than 10MB is split into several responses
        while (\is_string($crawlingPayload['next'] ?? null) && '' !== $crawlingPayload['next']) {
            $crawlingPayload = $this->requestCrawlStatus($crawlingPayload['next']);
            $scrapedItems = [...$scrapedItems, ...$crawlingPayload['data'] ?? []];
        }

        return array_map(fn (array $scrapedItem): array => $this->toPage(
            $scrapedItem['metadata']['url'] ?? $scrapedItem['metadata']['sourceURL'] ?? '',
            $scrapedItem,
        ), $scrapedItems);
    }

    /**
     * @return array{
     *     url: string,
     *     links: array<string>,
     * }
     */
    public function map(string $url): array
    {
        $response = $this->httpClient->request('POST', \sprintf('%s/v2/map', $this->endpoint), [
            'auth_bearer' => $this->apiKey,
            'json' => [
                'url' => $url,
            ],
        ]);

        return [
            'url' => $url,
            'links' => array_map(static fn (array $link): string => $link['url'], $response->toArray()['links'] ?? []),
        ];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{
     *     url: string,
     *     markdown?: string,
     *     html?: string,
     * }
     */
    private function toPage(string $url, array $data): array
    {
        $page = ['url' => $url];

        foreach ($this->formats as $format) {
            $page[$format] = $data[$format] ?? '';
        }

        return $page;
    }

    /**
     * @return array<string, mixed>
     */
    private function requestCrawlStatus(string $url): array
    {
        return $this->httpClient->request('GET', $url, [
            'auth_bearer' => $this->apiKey,
        ])->toArray();
    }

    private function cancelCrawl(string $url): void
    {
        try {
            $this->httpClient->request('DELETE', $url, [
                'auth_bearer' => $this->apiKey,
            ])->getStatusCode();
        } catch (ExceptionInterface) {
            // Firecrawl still stops the crawl at its page limit
        }
    }
}
