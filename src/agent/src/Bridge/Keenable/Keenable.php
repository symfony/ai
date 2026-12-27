<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\Keenable;

use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Exception\ToolErrorException;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesInterface;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesTrait;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\Component\JsonSchema\Attribute\JsonSchemaConstraint;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Tool integration of keenable.ai, using its public endpoints when no API key is given.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsTool('keenable_search', description: 'Search the web and return matching pages with title, url and snippet', method: 'search', effects: [Effect::ReadOnly, Effect::OpenWorld])]
#[AsTool('keenable_fetch', description: 'Fetch the content of web pages as markdown', method: 'fetch', effects: [Effect::ReadOnly, Effect::OpenWorld])]
final class Keenable implements HasSourcesInterface
{
    use HasSourcesTrait;

    private const BASE_URL = 'https://api.keenable.ai/v1';
    private const DEFAULT_SEARCH_OPTIONS = ['snippet_max_length' => 1000];
    private const DEFAULT_FETCH_OPTIONS = ['content' => ['max_chars' => 20000]];

    /**
     * @var array<string, mixed>
     */
    private readonly array $searchOptions;

    /**
     * @var array<string, mixed>
     */
    private readonly array $fetchOptions;

    /**
     * @param string               $appTitle      Name of the application, sent with requests to the public endpoints
     * @param array<string, mixed> $searchOptions Merged into the defaults, see https://docs.keenable.ai/api-reference/search#request
     * @param array<string, mixed> $fetchOptions  Merged into the defaults, see https://docs.keenable.ai/api-reference/fetch-post#request
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[\SensitiveParameter] private readonly ?string $apiKey = null,
        private readonly string $appTitle = 'Symfony AI',
        array $searchOptions = [],
        array $fetchOptions = [],
    ) {
        $this->searchOptions = array_replace_recursive(self::DEFAULT_SEARCH_OPTIONS, $searchOptions);
        $this->fetchOptions = array_replace_recursive(self::DEFAULT_FETCH_OPTIONS, $fetchOptions);
    }

    /**
     * @param string $query      Plain language description of the pages to find
     * @param int    $maxResults The maximum number of results to return
     *
     * @return list<array{
     *     title: string,
     *     url: string,
     *     snippet: string,
     *     published_at: string|null,
     * }>
     */
    public function search(
        string $query,
        #[JsonSchemaConstraint(minimum: 1, maximum: 50)]
        int $maxResults = 5,
    ): array {
        $data = $this->request('search', array_merge($this->searchOptions, [
            'query' => $query,
            'max_results' => $maxResults,
        ]));

        $results = [];
        foreach ($data['results'] ?? [] as $result) {
            $results[] = [
                'title' => $result['title'],
                'url' => $result['url'],
                'snippet' => $result['snippet'] ?? '',
                'published_at' => $result['published_at'] ?? null,
            ];

            $this->addSource(new Source($result['title'], $result['url'], $result['snippet'] ?? ''));
        }

        return $results;
    }

    /**
     * @param string[] $urls The absolute URLs of the pages to fetch, each listed once
     *
     * @return list<array{
     *     url: string,
     *     title?: string,
     *     content?: string,
     *     truncated?: bool,
     *     total_chars?: int,
     *     stale?: bool,
     *     author?: string,
     *     published_at?: string,
     *     links?: list<array{url: string, text: string|null}>,
     *     images?: list<array{url: string, alt: string|null}>,
     *     structured?: array<string, mixed>,
     *     answer_error?: array{code: string, message: string},
     *     warnings?: list<array{code: string, path: string, message: string}>,
     *     error?: string,
     * }>
     */
    public function fetch(
        // The public endpoint reads 10 URLs per call, the one with API key 20.
        #[JsonSchemaConstraint(minItems: 1, maxItems: 10)]
        array $urls,
    ): array {
        $data = $this->request('fetch', array_merge($this->fetchOptions, ['urls' => $urls]));

        $pages = [];
        foreach ($data['results'] ?? [] as $result) {
            if (isset($result['error'])) {
                $pages[] = ['url' => $result['url'], 'error' => $this->getErrorMessage($result['error'])];

                continue;
            }

            $pages[] = array_intersect_key($result, array_flip([
                'url', 'title', 'content', 'truncated', 'total_chars', 'stale', 'author', 'published_at',
                'links', 'images', 'structured', 'answer_error', 'warnings',
            ]));

            $this->addSource(new Source($result['title'] ?? $result['url'], $result['url'], $result['content']));
        }

        return $pages;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function request(string $endpoint, array $payload): array
    {
        if (null === $this->apiKey || '' === $this->apiKey) {
            $url = \sprintf('%s/%s/public', self::BASE_URL, $endpoint);
            $headers = ['X-Keenable-Title' => $this->appTitle];
        } else {
            $url = \sprintf('%s/%s', self::BASE_URL, $endpoint);
            $headers = ['X-API-Key' => $this->apiKey];
        }

        $response = $this->httpClient->request('POST', $url, ['headers' => $headers, 'json' => $payload]);

        try {
            return $response->toArray();
        } catch (HttpExceptionInterface $e) {
            try {
                $error = $response->toArray(false);
            } catch (DecodingExceptionInterface) {
                $error = [];
            }

            throw new ToolErrorException(\sprintf('The Keenable "%s" failed with HTTP status %d: "%s"', $endpoint, $response->getStatusCode(), $this->getErrorMessage($error)), previous: $e);
        }
    }

    /**
     * @param array{message?: string, error?: string} $error
     */
    private function getErrorMessage(array $error): string
    {
        return $error['message'] ?? $error['error'] ?? 'Unknown error';
    }
}
