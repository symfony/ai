<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Generic\Embeddings;

use Symfony\AI\Platform\Bridge\Generic\EmbeddingsModel;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\BadRequestException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Symfony\AI\Platform\Vector\Vector;

/**
 * This default result converter assumes the same response format as OpenAI's embeddings endpoint.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 * @author Tim Lochmüller <tim@fruit-lab.de>
 */
class ResultConverter implements ResultConverterInterface
{
    public function supports(Model $model): bool
    {
        return $model instanceof EmbeddingsModel;
    }

    public function convert(RawResultInterface $result, array $options = []): VectorResult
    {
        $response = $result->getObject();

        if (401 === $response->getStatusCode()) {
            $error = json_decode($response->getContent(false), true);
            $errorMessage = $error['error']['message'] ?? $error['message'] ?? null;
            throw new AuthenticationException(\is_string($errorMessage) ? $errorMessage : 'Authentication failed.');
        }

        if (400 === $response->getStatusCode() || 404 === $response->getStatusCode()) {
            $error = json_decode($response->getContent(false), true);
            $errorMessage = $error['error']['message'] ?? $error['message'] ?? null;
            $errorCode = $error['error']['code'] ?? $error['code'] ?? null;
            $errorType = $error['error']['type'] ?? $error['type'] ?? null;

            throw new BadRequestException(\is_string($errorMessage) ? $errorMessage : 'Bad Request', providerCode: \is_string($errorCode) ? $errorCode : null, errorType: \is_string($errorType) ? $errorType : null);
        }

        if (429 === $response->getStatusCode()) {
            $retryAfter = $response->getHeaders(false)['retry-after'][0] ?? null;
            $error = json_decode($response->getContent(false), true);
            $errorMessage = $error['error']['message'] ?? $error['message'] ?? null;
            throw new RateLimitExceededException(null !== $retryAfter && ctype_digit($retryAfter) ? (int) $retryAfter : null, \is_string($errorMessage) ? $errorMessage : null);
        }

        if (($code = $response->getStatusCode()) >= 500) {
            $error = json_decode($response->getContent(false), true);
            $errorMessage = $error['error']['message'] ?? $error['message'] ?? null;
            throw new ServerException($code, \is_string($errorMessage) ? $errorMessage : null);
        }

        $data = $result->getData();

        if (!isset($data['data'][0]['embedding'])) {
            throw new RuntimeException('Response does not contain data.');
        }

        return new VectorResult(
            array_map(
                static fn (array $item): Vector => new Vector($item['embedding']),
                $data['data'],
            ),
        );
    }

    public function getTokenUsageExtractor(): TokenUsageExtractorInterface
    {
        return new TokenUsageExtractor();
    }
}
