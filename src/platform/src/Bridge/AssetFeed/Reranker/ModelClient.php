<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\AssetFeed\Reranker;

use Symfony\AI\Platform\Bridge\AssetFeed\Reranker;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Nikolai Vysotskyi <36617970+nikolai-vysotskyi@users.noreply.github.com>
 */
final class ModelClient implements ModelClientInterface
{
    private readonly string $baseUrl;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[\SensitiveParameter] private readonly string $apiKey,
        string $baseUrl = 'https://api.assetfeed.com',
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function supports(Model $model): bool
    {
        return $model instanceof Reranker;
    }

    /**
     * @param array{query?: string, texts?: list<string>}|object|string $payload
     * @param array{top_n?: int}                                        $options
     */
    public function request(Model $model, object|string|array $payload, array $options = []): RawHttpResult
    {
        if (!\is_array($payload) || !isset($payload['query'], $payload['texts'])) {
            throw new InvalidArgumentException('Reranker payload must be an array with "query" and "texts" keys.');
        }

        $body = [
            'model' => $model->getName(),
            'query' => $payload['query'],
            'documents' => $payload['texts'],
        ];

        if (isset($options['top_n'])) {
            $body['top_n'] = $options['top_n'];
        }

        return new RawHttpResult($this->httpClient->request('POST', $this->baseUrl.'/api/v1/models/rerank', [
            'auth_bearer' => $this->apiKey,
            'json' => $body,
        ]));
    }
}
