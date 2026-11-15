<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Ovh\Decision;

use Symfony\AI\Platform\Bridge\Ovh\DecisionModel;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Sends decisions to the "POST /api/v1/systemone" endpoint of OVHcloud AI Endpoints.
 *
 * @see https://oai.endpoints.kepler.ai.cloud.ovh.net/doc/clef-flash/openapi.json
 *
 * @author Loïc Sapone <loic@sapone.fr>
 */
final class ModelClient implements ModelClientInterface
{
    private readonly string $baseUrl;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[\SensitiveParameter] private readonly string $apiKey,
        string $baseUrl = 'https://oai.endpoints.kepler.ai.cloud.ovh.net',
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function supports(Model $model): bool
    {
        return $model instanceof DecisionModel;
    }

    public function request(Model $model, array|string $payload, array $options = []): RawHttpResult
    {
        if (!isset($options['questions'])) {
            throw new InvalidArgumentException(\sprintf('The decision model "%s" requires the "questions" option.', $model->getName()));
        }

        if (!\is_array($payload) || !isset($payload['state'])) {
            throw new InvalidArgumentException(\sprintf('The decision model "%s" requires a string, an array, a "Text" or a "Collection" input.', $model->getName()));
        }

        /** @var array<string, mixed> $httpOptions */
        $httpOptions = $options[PlatformOptions::HTTP_OPTIONS] ?? [];

        return new RawHttpResult($this->httpClient->request('POST', $this->baseUrl.'/api/v1/systemone', [
            'auth_bearer' => $this->apiKey,
            'json' => ['model' => $model->getName()] + $payload + ['questions' => (object) $options['questions']],
        ] + $httpOptions));
    }
}
