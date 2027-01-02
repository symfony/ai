<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\DeepSeek;

use Symfony\AI\Platform\Bridge\Generic\Completions\CompletionsConversionTrait;
use Symfony\AI\Platform\Exception\ContentFilterException;
use Symfony\AI\Platform\Exception\ExceedContextSizeException;
use Symfony\AI\Platform\Exception\InvalidRequestException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\ChoiceResult;
use Symfony\AI\Platform\Result\HttpStatusErrorHandlingTrait;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

/**
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class ResultConverter implements ResultConverterInterface
{
    use CompletionsConversionTrait;
    use HttpStatusErrorHandlingTrait;

    public function supports(Model $model): bool
    {
        return $model instanceof DeepSeek;
    }

    public function convert(RawResultInterface|RawHttpResult $result, array $options = []): ResultInterface
    {
        if ($result instanceof RawHttpResult) {
            $response = $result->getObject();

            if (400 === $response->getStatusCode()) {
                $body = json_decode($response->getContent(false), true) ?? [];
                $code = $body['error']['code'] ?? $body['code'] ?? null;
                $message = $body['error']['message'] ?? $body['message'] ?? '';

                // DeepSeek tags context overflows as a generic "invalid_request_error" code, so detection
                // relies on the message; the "context_length_exceeded" code is kept as an OpenAI-compatible fallback.
                if ('context_length_exceeded' === $code || str_contains($message, 'context length')) {
                    throw new ExceedContextSizeException('' !== $message ? $message : 'Context size exceeded');
                }
            }

            $this->throwOnHttpError($response);
        }

        if ($options['stream'] ?? false) {
            if ($result instanceof RawHttpResult && ($status = $result->getObject()->getStatusCode()) >= 400) {
                throw new RuntimeException(\sprintf('Unexpected response code %d: "%s"', $status, $result->getObject()->getContent(false)));
            }

            return new StreamResult($this->convertStream($result));
        }

        $data = $result->getData();

        if (isset($data['error']['code']) && 'content_filter' === $data['error']['code']) {
            throw new ContentFilterException($data['error']['message']);
        }

        if (isset($data['error']['code'])) {
            match ($data['error']['code']) {
                'content_filter' => throw new ContentFilterException($data['error']['message']),
                'invalid_request_error' => throw new InvalidRequestException($data['error']['message']),
                default => throw new RuntimeException($data['error']['message']),
            };
        }

        $choices = \array_map($this->convertChoice(...), $data['choices']);

        return 1 === \count($choices) ? $choices[0] : new ChoiceResult($choices);
    }

    public function getTokenUsageExtractor(): TokenUsageExtractor
    {
        return new TokenUsageExtractor();
    }

    /**
     * @param array<string, mixed> $usage
     */
    protected function convertStreamUsage(array $usage, ?string $model = null): TokenUsage
    {
        return $this->getTokenUsageExtractor()->extractFromArray($usage, $model);
    }
}
