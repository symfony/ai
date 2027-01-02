<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Albert;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ApiExceptionConverter;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ApiClient
{
    public function __construct(
        private readonly string $apiUrl,
        #[\SensitiveParameter] private readonly string $apiKey,
        private ?HttpClientInterface $httpClient = null,
    ) {
        $this->httpClient = $httpClient ?? HttpClient::create();
    }

    /**
     * @return Model[]
     */
    public function getModels(): array
    {
        try {
            $models = $this->httpClient->request('GET', \sprintf('%s/v1/models', rtrim($this->apiUrl, '/')), [
                'auth_bearer' => $this->apiKey,
            ])->toArray()['data'];
        } catch (HttpClientExceptionInterface $e) {
            throw (new ApiExceptionConverter())->convert($e, 'Albert');
        }

        return \array_map(static fn (array $model) => new Model($model['id']), $models);
    }
}
