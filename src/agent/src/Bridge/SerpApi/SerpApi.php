<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\SerpApi;

use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesInterface;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesTrait;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Platform\Tool\ToolEffectHints;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsTool(name: 'serpapi', description: 'search for information on the internet', effectHints: new ToolEffectHints(true))]
final class SerpApi implements HasSourcesInterface
{
    use HasSourcesTrait;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $apiKey,
    ) {
    }

    /**
     * @param string $query The search query to use
     *
     * @return array{title: string, link: string, content: string}[]
     */
    public function __invoke(string $query): array
    {
        try {
            $data = $this->httpClient->request('GET', 'https://serpapi.com/search', [
                'query' => [
                    'q' => $query,
                    'api_key' => $this->apiKey,
                ],
            ])->toArray();
        } catch (HttpExceptionInterface $e) {
            throw new RuntimeException(\sprintf('The SerpApi request failed with HTTP status %d.', $e->getResponse()->getStatusCode()));
        } catch (HttpClientExceptionInterface) {
            throw new RuntimeException('The SerpApi request failed.');
        }

        $results = [];
        foreach ($data['organic_results'] as $result) {
            $results[] = [
                'title' => $result['title'],
                'link' => $result['link'],
                'content' => $result['snippet'],
            ];

            $this->addSource(new Source($result['title'], $result['link'], $result['snippet']));
        }

        return $results;
    }
}
