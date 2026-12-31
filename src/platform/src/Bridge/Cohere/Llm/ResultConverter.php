<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cohere\Llm;

use Symfony\AI\Platform\Bridge\Cohere\Cohere;
use Symfony\AI\Platform\Exception\ExceedContextSizeException;
use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\AI\Platform\Exception\MalformedToolCallException;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\FinishReason\FinishReasonAwareTrait;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\HttpStatusErrorHandlingTrait;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\MetadataDelta;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\Result\Stream\Delta\ToolInputDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\ResultConverterInterface;

/**
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class ResultConverter implements ResultConverterInterface
{
    use FinishReasonAwareTrait;

    use HttpStatusErrorHandlingTrait;

    public function supports(Model $model): bool
    {
        return $model instanceof Cohere;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function convert(RawResultInterface|RawHttpResult $result, array $options = []): ResultInterface
    {
        $httpResponse = $result->getObject();

        if (400 === $httpResponse->getStatusCode()) {
            $body = json_decode($httpResponse->getContent(false), true) ?? [];
            $message = $body['error']['message'] ?? $body['message'] ?? '';

            if (str_contains(strtolower($message), 'too many tokens')) {
                throw new ExceedContextSizeException('' !== $message ? $message : 'Context size exceeded');
            }
        }

        $this->throwOnHttpError($httpResponse);

        if ($options['stream'] ?? false) {
            if (($code = $httpResponse->getStatusCode()) >= 400) {
                throw new RuntimeException(\sprintf('Unexpected response code %d: "%s"', $code, $httpResponse->getContent(false)));
            }

            return new StreamResult($this->convertStream($result, $options));
        }

        if (200 !== $code = $httpResponse->getStatusCode()) {
            throw new RuntimeException(\sprintf('Unexpected response code %d: "%s"', $code, $httpResponse->getContent(false)));
        }

        $data = $result->getData();

        $finishReason = $data['finish_reason'] ?? null;

        if (\in_array($finishReason, ['COMPLETE', 'MAX_TOKENS', 'STOP_SEQUENCE'], true)) {
            $text = '';
            foreach ($data['message']['content'] ?? [] as $part) {
                if (isset($part['text']) && 'text' === ($part['type'] ?? 'text')) {
                    $text .= $part['text'];
                }
            }

            if ('MAX_TOKENS' === $finishReason && ([] !== ($data['message']['tool_calls'] ?? []) || '' === $text)) {
                throw new MaxOutputTokensException('Model truncated the response before any text or inside a tool call after reaching the output token limit. Raise the output token budget or reduce the request scope.');
            }

            return $this->withFinishReason(new TextResult($text), FinishReasonMapper::map($finishReason));
        }

        if ('TOOL_CALL' === $finishReason) {
            $this->throwIfToolCallReachedOutputLimit($options, $data['usage']['tokens']['output_tokens'] ?? null);

            return $this->withFinishReason(new ToolCallResult(array_map($this->convertToolCall(...), $data['message']['tool_calls'] ?? [])), FinishReasonMapper::map($finishReason));
        }

        throw new RuntimeException(\sprintf('Unsupported finish reason "%s".', $finishReason));
    }

    public function getTokenUsageExtractor(): TokenUsageExtractor
    {
        return new TokenUsageExtractor();
    }

    /**
     * @param array<string, mixed> $options
     */
    private function convertStream(RawResultInterface $result, array $options): \Generator
    {
        $streamFinishReason = null;
        $toolCalls = [];
        $sawChunk = false;
        $sawMessageEnd = false;
        foreach ($result->getDataStream() as $data) {
            $sawChunk = true;
            $type = $data['type'] ?? null;

            if ('content-delta' === $type) {
                yield new TextDelta($data['delta']['message']['content']['text'] ?? '');
                continue;
            }

            if ('tool-call-start' === $type) {
                $toolCall = $data['delta']['message']['tool_calls'] ?? null;
                if (null !== $toolCall) {
                    $id = $toolCall['id'] ?? '';
                    $name = $toolCall['function']['name'] ?? '';
                    $toolCalls[] = [
                        'id' => $id,
                        'function' => [
                            'name' => $name,
                            'arguments' => $toolCall['function']['arguments'] ?? '',
                        ],
                    ];

                    if ('' !== $id) {
                        yield new ToolCallStart($id, $name);
                    }
                }
                continue;
            }

            if ('tool-call-delta' === $type) {
                if ([] !== $toolCalls) {
                    $lastIndex = \count($toolCalls) - 1;
                    $partialJson = $data['delta']['message']['tool_calls']['function']['arguments'] ?? '';
                    $toolCalls[$lastIndex]['function']['arguments'] .= $partialJson;

                    if ('' !== $partialJson && '' !== $toolCalls[$lastIndex]['id']) {
                        yield new ToolInputDelta($toolCalls[$lastIndex]['id'], $toolCalls[$lastIndex]['function']['name'], $partialJson);
                    }
                }
                continue;
            }

            if ('message-end' === $type) {
                $sawMessageEnd = true;

                $error = $data['delta']['error'] ?? null;
                $finishReason = $data['delta']['finish_reason'] ?? null;
                if (null !== $error || 'ERROR' === $finishReason) {
                    $message = \is_array($error) ? ($error['message'] ?? 'Unknown error') : ($error ?? 'Unknown error');

                    throw new RuntimeException(\sprintf('Cohere stream error: "%s".', $message));
                }

                if ('MAX_TOKENS' === $finishReason && [] !== $toolCalls) {
                    throw new MaxOutputTokensException('Model truncated a tool call after reaching the output token limit. Raise the output token budget or reduce the request scope.');
                }

                if ('TOOL_CALL' === $finishReason) {
                    $this->throwIfToolCallReachedOutputLimit($options, $data['delta']['usage']['tokens']['output_tokens'] ?? null);
                }

                if ([] !== $toolCalls) {
                    yield new ToolCallComplete(array_map($this->convertToolCall(...), $toolCalls));
                }

                if (null !== $finishReason) {
                    $streamFinishReason = FinishReasonMapper::map($finishReason);
                }
            }
        }

        if ($sawChunk && !$sawMessageEnd) {
            throw new IncompleteStreamException('Cohere stream ended before message-end.');
        }

        if (null !== $streamFinishReason) {
            yield new MetadataDelta('finish_reason', $streamFinishReason);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function throwIfToolCallReachedOutputLimit(array $options, mixed $outputTokens): void
    {
        $maxTokens = $options['max_tokens'] ?? $options[PlatformOptions::MAX_OUTPUT_TOKENS] ?? null;

        // Cohere may report TOOL_CALL instead of MAX_TOKENS even for truncated calls.
        // At the explicit limit, prefer rejecting an ambiguous call to executing incomplete arguments.
        if (\is_int($maxTokens) && 0 < $maxTokens && (\is_int($outputTokens) || \is_float($outputTokens)) && $outputTokens >= $maxTokens) {
            throw new MaxOutputTokensException('Model may have truncated a tool call after reaching the output token limit. Raise the output token budget or reduce the request scope.');
        }
    }

    /**
     * @param array{
     *     id: string,
     *     function: array{
     *         name: string,
     *         arguments: string
     *     }
     * } $toolCall
     *
     * @throws MalformedToolCallException
     */
    private function convertToolCall(array $toolCall): ToolCall
    {
        $argumentsJson = (string) $toolCall['function']['arguments'];
        $arguments = [];
        if ('' !== $argumentsJson) {
            try {
                $arguments = json_decode($argumentsJson, true, flags: \JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new MalformedToolCallException(\sprintf('Cohere returned malformed JSON arguments for the "%s" tool: "%s"', $toolCall['function']['name'], $e->getMessage()), 0, $e);
            }
        }

        return new ToolCall($toolCall['id'], $toolCall['function']['name'], $arguments);
    }
}
