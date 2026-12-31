<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Voyage;

use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\JsonBodyEncodingTrait;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ModelClient implements ModelClientInterface
{
    use JsonBodyEncodingTrait;

    private readonly string $baseUrl;

    /**
     * @param string $baseUrl Base URL of a Voyage-compatible endpoint, with or without a trailing slash
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[\SensitiveParameter] private readonly string $apiKey,
        string $baseUrl = 'https://api.voyageai.com',
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function supports(Model $model): bool
    {
        return $model instanceof Voyage;
    }

    /**
     * @param array{input_type?: 'query'|'document'|null, truncation?: bool, dimensions?: int, encoding?: string, http_options?: array<string, mixed>} $options
     */
    public function request(Model $model, object|string|array $payload, array $options = []): RawHttpResult
    {
        /** @var array<string, mixed> $httpOptions */
        $httpOptions = $options[PlatformOptions::HTTP_OPTIONS] ?? [];
        unset($options[PlatformOptions::HTTP_OPTIONS]);

        [$inputKey, $endpoint] = $model->supports(Capability::INPUT_MULTIMODAL)
            ? ['inputs', 'multimodalembeddings']
            : ['input', 'embeddings'];

        $body = [
            'model' => $model->getName(),
            $inputKey => $payload,
            'input_type' => $options['input_type'] ?? null,
            'truncation' => $options['truncation'] ?? true,
        ];

        if ($model->supports(Capability::INPUT_MULTIMODAL)) {
            $body['output_encoding'] = $options['encoding'] ?? null;
        } else {
            $body['output_dimension'] = $options['dimensions'] ?? null;
            $body['encoding_format'] = $options['encoding'] ?? null;
        }

        return new RawHttpResult($this->httpClient->request('POST', \sprintf('%s/v1/%s', $this->baseUrl, $endpoint), [
            'auth_bearer' => $this->apiKey,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => $this->encodeJsonBody($body),
        ] + $httpOptions));
    }
}
