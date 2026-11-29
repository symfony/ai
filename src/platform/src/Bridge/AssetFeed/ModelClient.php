<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\AssetFeed;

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
        return $model instanceof AssetFeed;
    }

    /**
     * @param array{input_type?: 'query'|'document'|null, dimensions?: int, encoding_format?: string} $options
     */
    public function request(Model $model, object|string|array $payload, array $options = []): RawHttpResult
    {
        $body = [
            'model' => $model->getName(),
            'input' => $payload,
        ];

        foreach (['dimensions', 'input_type', 'encoding_format'] as $option) {
            if (isset($options[$option])) {
                $body[$option] = $options[$option];
            }
        }

        return new RawHttpResult($this->httpClient->request('POST', $this->baseUrl.'/api/v1/models/embeddings', [
            'auth_bearer' => $this->apiKey,
            'json' => $body,
        ]));
    }
}
