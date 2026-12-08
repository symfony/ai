<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Generic\Completions;

use Symfony\AI\Platform\Bridge\Generic\CompletionsModel;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\BadRequestException;
use Symfony\AI\Platform\Exception\ContentFilterException;
use Symfony\AI\Platform\Exception\ExceedContextSizeException;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\ChoiceResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;

/**
 * This default implementation is based on the OpenAI GPT completion API.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 * @author Denis Zunke <denis.zunke@gmail.com>
 */
class ResultConverter implements ResultConverterInterface
{
    use CompletionsConversionTrait;

    public function supports(Model $model): bool
    {
        return $model instanceof CompletionsModel;
    }

    public function convert(RawResultInterface|RawHttpResult $result, array $options = []): ResultInterface
    {
        $response = $result->getObject();

        if (401 === $response->getStatusCode()) {
            throw new AuthenticationException($this->extractErrorMessage($response->getContent(false)) ?? 'Authentication failed.');
        }

        if (403 === $response->getStatusCode()) {
            throw new AuthenticationException($this->extractErrorMessage($response->getContent(false)) ?? 'Access forbidden.');
        }

        if (404 === $response->getStatusCode()) {
            throw new ModelNotFoundException($this->extractErrorMessage($response->getContent(false)) ?? 'The requested resource was not found.');
        }

        if (400 === $response->getStatusCode() || 422 === $response->getStatusCode()) {
            $error = json_decode($response->getContent(false), true);
            $errorCode = $error['error']['code'] ?? $error['code'] ?? null;
            $errorMessage = $this->extractErrorMessage($response->getContent(false)) ?? 'Bad Request';

            if ('context_length_exceeded' === $errorCode || preg_match('/context[_ ]length[_ ]exceeded/i', $errorMessage)) {
                throw new ExceedContextSizeException($errorMessage);
            }

            $errorType = $error['error']['type'] ?? $error['type'] ?? null;

            throw new BadRequestException($errorMessage, providerCode: \is_string($errorCode) ? $errorCode : null, errorType: \is_string($errorType) ? $errorType : null);
        }

        if (429 === $response->getStatusCode()) {
            throw new RateLimitExceededException(null, $this->extractErrorMessage($response->getContent(false)));
        }

        if (($code = $response->getStatusCode()) >= 500) {
            throw new ServerException($code, $this->extractErrorMessage($response->getContent(false)));
        }

        if ($options['stream'] ?? false) {
            if (($code = $response->getStatusCode()) >= 400) {
                throw new RuntimeException(\sprintf('Unexpected response code %d: "%s"', $code, $response->getContent(false)));
            }

            return new StreamResult($this->convertStream($result));
        }

        $data = $result->getData();

        if (isset($data['error']['code']) && 'content_filter' === $data['error']['code']) {
            throw new ContentFilterException($data['error']['message']);
        }

        if (isset($data['error'])) {
            // A plain string error (e.g. Text Generation Inference's {"error": "..."}) would otherwise
            // be read as an array and lost, leaving the placeholder message Error "-"-- (-): "-".
            if (\is_string($data['error'])) {
                throw new RuntimeException(\sprintf('Error: "%s".', $data['error']));
            }

            throw new RuntimeException(\sprintf('Error "%s"-%s (%s): "%s".', $data['error']['code'] ?? '-', $data['error']['type'] ?? '-', $data['error']['param'] ?? '-', $data['error']['message'] ?? '-'));
        }

        if (!isset($data['choices'])) {
            throw new RuntimeException('Response does not contain choices.');
        }

        $choices = array_map($this->convertChoice(...), $data['choices']);

        return 1 === \count($choices) ? $choices[0] : new ChoiceResult($choices);
    }

    public function getTokenUsageExtractor(): ?TokenUsageExtractorInterface
    {
        return new TokenUsageExtractor();
    }

    /**
     * Reads a human-readable message from an error response body, accepting the nested
     * {"error":{"message":...}}, the top-level {"message":...} and {"detail":...} shapes, and a
     * plain string {"error":"..."} (as Text Generation Inference's ErrorResponse returns). A body
     * that is not JSON, or carries no string message, yields null so the caller uses its default.
     */
    private function extractErrorMessage(string $content): ?string
    {
        $body = json_decode($content, true);

        if (!\is_array($body)) {
            return null;
        }

        if (\is_string($body['error'] ?? null)) {
            return $body['error'];
        }

        $message = $body['error']['message'] ?? $body['message'] ?? $body['detail'] ?? null;

        return \is_string($message) ? $message : null;
    }
}
