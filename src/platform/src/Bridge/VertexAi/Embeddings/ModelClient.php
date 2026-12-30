<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\VertexAi\Embeddings;

use Symfony\AI\Platform\Bridge\VertexAi\RegionAwareTrait;
use Symfony\AI\Platform\JsonBodyEncodingTrait;
use Symfony\AI\Platform\Model as BaseModel;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Junaid Farooq <ulislam.junaid125@gmail.com>
 */
final class ModelClient implements ModelClientInterface
{
    use JsonBodyEncodingTrait;
    use RegionAwareTrait;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ?string $location = null,
        private readonly ?string $projectId = null,
        #[\SensitiveParameter] private readonly ?string $apiKey = null,
    ) {
    }

    public function supports(BaseModel $model): bool
    {
        return $model instanceof Model;
    }

    /**
     * @throws TransportExceptionInterface
     */
    public function request(BaseModel $model, array|string $payload, array $options = []): RawHttpResult
    {
        /** @var array<string, mixed> $httpOptions */
        $httpOptions = $options[PlatformOptions::HTTP_OPTIONS] ?? [];
        unset($options[PlatformOptions::HTTP_OPTIONS]);

        $url = self::getEndpoint($this->location, $this->projectId, $model->getName(), 'predict');

        $headers = ['Content-Type' => 'application/json'];
        if (null !== $this->apiKey) {
            $headers['x-goog-api-key'] = $this->apiKey;
        }

        $modelOptions = $model->getOptions();

        $payload = [
            'instances' => array_map(
                static fn (string $text) => [
                    'content' => $text,
                    'title' => $options['title'] ?? null,
                    'task_type' => $modelOptions['task_type'] ?? TaskType::RETRIEVAL_QUERY,
                ],
                \is_array($payload) ? $payload : [$payload],
            ),
        ];

        unset($modelOptions['task_type']);

        return new RawHttpResult(
            $this->httpClient->request(
                'POST',
                $url,
                [
                    'headers' => $headers,
                    'body' => $this->encodeJsonBody(array_merge($payload, $modelOptions)),
                ] + $httpOptions
            )
        );
    }
}
