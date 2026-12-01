<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\ContextDev;

use Symfony\AI\Agent\Exception\InvalidArgumentException;
use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesInterface;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesTrait;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Michael Ryaboy <michael@context.dev>
 */
#[AsTool('context_search', description: 'Search the web and return matching pages with query-relevant highlights')]
final class ContextDev implements HasSourcesInterface
{
    use HasSourcesTrait;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[\SensitiveParameter] private readonly string $apiKey,
    ) {
    }

    /**
     * @param string $query      The search query
     * @param int    $numResults The maximum number of results to return
     *
     * @return list<array{title: string, url: string, description: string}>
     */
    public function __invoke(
        #[Schema(minLength: 1, maxLength: 500)]
        string $query,
        #[Schema(minimum: 1, maximum: 100)]
        int $numResults = 10,
    ): array {
        if ('' === trim($query) || mb_strlen($query) > 500 || $numResults < 1 || $numResults > 100) {
            throw new InvalidArgumentException('Context.dev search requires a query of 1 to 500 characters and 1 to 100 results.');
        }

        try {
            $response = $this->httpClient->request('POST', 'https://api.context.dev/v1/web/search', [
                'auth_bearer' => $this->apiKey,
                'max_redirects' => 0,
                'max_duration' => 30,
                'json' => [
                    'query' => $query,
                    'numResults' => $numResults,
                    'highlightsOptions' => ['enabled' => true],
                ],
            ]);
            $status = $response->getStatusCode();
            if (200 !== $status) {
                $response->cancel();
                throw new RuntimeException(\sprintf('Context.dev search failed (HTTP %d).', $status));
            }
            $data = $response->toArray();
        } catch (ExceptionInterface) {
            throw new RuntimeException('Context.dev search failed. Check the connection and API configuration.');
        }

        if (!isset($data['results']) || !\is_array($data['results']) || !array_is_list($data['results']) || ($data['partial'] ?? false)) {
            throw new RuntimeException('Context.dev search failed: incomplete or invalid response.');
        }

        $results = [];
        foreach ($data['results'] as $item) {
            if (!\is_array($item) || !isset($item['url']) || !\is_string($item['url']) || '' === $item['url']) {
                throw new RuntimeException('Context.dev search failed: invalid result.');
            }

            $title = \is_string($item['title'] ?? null) ? $item['title'] : '';
            $description = \is_string($item['description'] ?? null) ? $item['description'] : '';
            $highlights = $item['highlights']['highlights'] ?? null;
            if ('SUCCESS' === ($item['highlights']['code'] ?? null) && \is_array($highlights) && [] !== $highlights && \count(array_filter($highlights, \is_string(...))) === \count($highlights)) {
                $description = implode("\n", $highlights);
            } else {
                $description = trim('Highlights unavailable. '.$description);
            }

            $results[] = ['title' => $title, 'url' => $item['url'], 'description' => $description];
            $this->addSource(new Source($title, $item['url'], $description));
        }

        return $results;
    }
}
