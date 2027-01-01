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

use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\AI\Platform\Exception\MalformedToolCallException;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\FinishReason\FinishReasonAwareTrait;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\MetadataDelta;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\Result\Stream\Delta\ToolInputDelta;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

/**
 * Shared streaming and tool-call conversion logic for OpenAI-compatible completions APIs.
 *
 * Used by bridges whose response format follows the OpenAI chat completions schema
 * (choices[].delta.tool_calls, choices[].finish_reason, etc.).
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
trait CompletionsConversionTrait
{
    use FinishReasonAwareTrait;

    private const TOOL_CALL_TRUNCATED_MESSAGE = 'Model truncated the response inside a tool call after reaching the output token limit. Raise the output token budget or reduce the request scope.';

    protected function convertStream(RawResultInterface $result): \Generator
    {
        $toolCalls = [];
        $sawToolCallComplete = false;
        $reasoning = '';
        $sawChunk = false;
        $finishReason = null;
        $usage = null;

        foreach ($result->getDataStream() as $data) {
            if (isset($data['error'])) {
                $message = \is_array($data['error']) ? ($data['error']['message'] ?? 'Unknown error') : (string) $data['error'];
                $code = \is_array($data['error']) ? ($data['error']['code'] ?? null) : null;
                $type = \is_array($data['error']) ? ($data['error']['type'] ?? null) : null;
                $errorMessage = \sprintf('Stream error: "%s".', $message);

                if ($this->isRateLimitError($code, $type)) {
                    throw new RateLimitExceededException(null, $errorMessage);
                }

                if ($this->isServerError($code, $type)) {
                    throw new ServerException(null, $errorMessage);
                }

                throw new RuntimeException($errorMessage);
            }

            $sawChunk = true;

            // A non-null finish_reason on the leading choice marks the terminal content chunk.
            // It is null on every non-final chunk, yet OpenRouter repeats it on the trailing usage chunk.
            // With n > 1 every choice terminates in its own chunk; the leading one wins, matching
            // the buffered path where the metadata of the first choice surfaces on the result.
            if (null !== ($data['choices'][0]['finish_reason'] ?? null)) {
                $finishReason ??= FinishReasonMapper::map($data['choices'][0]['finish_reason']);
            }

            if (isset($data['usage'])) {
                // Usage describes the whole request, even when reported on multiple chunks.
                $usage = $this->convertStreamUsage($data['usage'], $data['model'] ?? null);
            }

            yield from $this->yieldChunkMetadata($data);

            $delta = $data['choices'][0]['delta'] ?? [];
            $reasoning = yield from $this->yieldContentDeltas($delta, $reasoning);

            if ($this->streamIsToolCall($data)) {
                // ToolCallStart closes the listener's open thinking part; a later completion would repeat the reasoning.
                if ('' !== $reasoning && [] !== $delta['tool_calls']) {
                    yield new ThinkingComplete($reasoning);
                    $reasoning = '';
                }

                yield from $this->yieldToolCallDeltas($toolCalls, $data);
                $toolCalls = $this->convertStreamToToolCalls($toolCalls, $data);
            }

            if (!$sawToolCallComplete && [] !== $toolCalls && $this->isToolCallsStreamFinished($data)) {
                if ('length' === ($data['choices'][0]['finish_reason'] ?? null)) {
                    throw new MaxOutputTokensException(self::TOOL_CALL_TRUNCATED_MESSAGE);
                }

                // ToolCallComplete closes the listener's open thinking part; a later completion would repeat the reasoning.
                if ('' !== $reasoning) {
                    yield new ThinkingComplete($reasoning);
                    $reasoning = '';
                }

                $sawToolCallComplete = true;
                yield new ToolCallComplete(array_map($this->convertToolCall(...), $toolCalls));
            }
        }

        if ('' !== $reasoning) {
            yield new ThinkingComplete($reasoning);
        }

        if ($sawChunk && null === $finishReason) {
            throw new IncompleteStreamException('Completions stream ended before a finish reason was received.');
        }

        if (null !== $usage) {
            yield $usage;
        }

        // Emitted last so the reason never precedes the visible deltas of the chunk that carried it:
        // providers such as Mistral bundle the final content token and the finish_reason in one chunk.
        if (null !== $finishReason) {
            yield new MetadataDelta('finish_reason', $finishReason);
        }
    }

    /**
     * @param array<string, mixed> $delta     The `choices[0].delta` payload
     * @param string               $reasoning Reasoning accumulated by the previous chunks
     *
     * @return \Generator<int, ThinkingDelta|ThinkingComplete|TextDelta, mixed, string> Yields the content deltas; returns the updated reasoning
     */
    protected function yieldContentDeltas(array $delta, string $reasoning): \Generator
    {
        $reasoningContent = $delta['reasoning_content'] ?? $delta['reasoning'] ?? null;
        if (null !== $reasoningContent && '' !== $reasoningContent) {
            $reasoning .= $reasoningContent;
            yield new ThinkingDelta($reasoningContent);
        }

        if ('' !== $reasoning && isset($delta['content']) && '' !== $delta['content']) {
            yield new ThinkingComplete($reasoning);
            $reasoning = '';
        }

        if (isset($delta['content'])) {
            yield new TextDelta($delta['content']);
        }

        return $reasoning;
    }

    /**
     * Extension point for the provider-specific payload a stream chunk carries beyond the
     * OpenAI-compatible schema, e.g. Albert reporting the carbon footprint of the call.
     *
     * What is yielded here is promoted to result metadata and skipped from the visible stream
     * by {@see \Symfony\AI\Platform\Metadata\StreamListener}.
     *
     * @param array<string, mixed> $data The decoded chunk
     *
     * @return \Generator<MetadataDelta>
     */
    protected function yieldChunkMetadata(array $data): \Generator
    {
        yield from [];
    }

    /**
     * @param array<string, mixed> $usage
     */
    protected function convertStreamUsage(array $usage, ?string $model = null): TokenUsage
    {
        return (new TokenUsageExtractor())->extractFromArray($usage, $model);
    }

    /**
     * @param array<int, array<string, mixed>> $toolCalls
     * @param array<string, mixed>             $data
     *
     * @return array<int, array<string, mixed>>
     */
    protected function convertStreamToToolCalls(array $toolCalls, array $data): array
    {
        if (!isset($data['choices'][0]['delta']['tool_calls'])) {
            return $toolCalls;
        }

        $slots = $this->resolveToolCallSlots($toolCalls, $data);

        foreach ($data['choices'][0]['delta']['tool_calls'] as $i => $toolCall) {
            [$index, $starts] = $slots[$i];

            if ($starts) {
                // initialize tool call
                $toolCalls[$index] = [
                    'id' => $toolCall['id'] ?? '',
                    'function' => $toolCall['function'] ?? [],
                ];
                continue;
            }

            // The name usually rides the id chunk, but some providers send the id first and the name in a
            // later chunk. Capture it the first time it appears so the finished tool call is never nameless.
            if (isset($toolCall['function']['name']) && '' !== $toolCall['function']['name']
                && '' === ($toolCalls[$index]['function']['name'] ?? '')
            ) {
                $toolCalls[$index]['function']['name'] = $toolCall['function']['name'];
            }

            // add arguments delta to tool call
            if (isset($toolCall['function']['arguments'])) {
                if (!isset($toolCalls[$index]['function']['arguments'])) {
                    $toolCalls[$index]['function']['arguments'] = '';
                }

                $toolCalls[$index]['function']['arguments'] .= $toolCall['function']['arguments'];
            }
        }

        return $toolCalls;
    }

    /**
     * @param array<int, array<string, mixed>> $toolCalls Already-accumulated tool calls (before this chunk)
     * @param array<string, mixed>             $data
     *
     * @return \Generator<ToolCallStart|ToolInputDelta>
     */
    protected function yieldToolCallDeltas(array $toolCalls, array $data): \Generator
    {
        $slots = $this->resolveToolCallSlots($toolCalls, $data);

        foreach ($data['choices'][0]['delta']['tool_calls'] ?? [] as $i => $toolCall) {
            [$index, $starts] = $slots[$i];

            $id = $toolCalls[$index]['id'] ?? '';
            $name = $toolCalls[$index]['function']['name'] ?? '';

            if ($starts && isset($toolCall['id']) && '' !== $toolCall['id']) {
                $id = $toolCall['id'];
                $name = $toolCall['function']['name'] ?? '';
                yield new ToolCallStart($id, $name);
            }

            // The start chunk may carry arguments too, e.g. the opening "{" from llama.cpp
            if (isset($toolCall['function']['arguments']) && '' !== $toolCall['function']['arguments']) {
                yield new ToolInputDelta($id, $name, $toolCall['function']['arguments']);
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function streamIsToolCall(array $data): bool
    {
        return isset($data['choices'][0]['delta']['tool_calls']);
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function isToolCallsStreamFinished(array $data): bool
    {
        return null !== ($data['choices'][0]['finish_reason'] ?? null);
    }

    /**
     * @param array{
     *     index: int,
     *     message: array{
     *         role: 'assistant',
     *         content?: ?string,
     *         tool_calls?: list<array{
     *             id: string,
     *             type: 'function',
     *             function: array{
     *                 name: string,
     *                 arguments: string
     *             },
     *         }>,
     *         refusal: ?mixed
     *     },
     *     logprobs: string,
     *     finish_reason: 'stop'|'length'|'tool_calls'|'content_filter',
     * } $choice
     */
    protected function convertChoice(array $choice): ToolCallResult|TextResult
    {
        if ([] !== ($choice['message']['tool_calls'] ?? [])) {
            if ('length' === $choice['finish_reason']) {
                throw new MaxOutputTokensException(self::TOOL_CALL_TRUNCATED_MESSAGE);
            }

            return $this->withFinishReason(new ToolCallResult(array_map([$this, 'convertToolCall'], $choice['message']['tool_calls'])), FinishReasonMapper::map($choice['finish_reason']));
        }

        // LiteLLM-style gateways report structured output as finish_reason "tool_calls" but place the
        // payload in message.content; the branch above already ruled out an actual tool call.
        if ('tool_calls' === $choice['finish_reason'] && isset($choice['message']['content'])) {
            return $this->withFinishReason(new TextResult($choice['message']['content']), FinishReasonMapper::map($choice['finish_reason']));
        }

        if (\in_array($choice['finish_reason'], ['stop', 'length'], true)) {
            return $this->withFinishReason(new TextResult($choice['message']['content'] ?? ''), FinishReasonMapper::map($choice['finish_reason']));
        }

        throw new RuntimeException(\sprintf('Unsupported finish reason "%s".', $choice['finish_reason']));
    }

    /**
     * @param array{
     *     id: string,
     *     type: 'function',
     *     function: array{
     *         name: string,
     *         arguments?: string
     *     }
     * } $toolCall
     *
     * @throws MalformedToolCallException
     */
    protected function convertToolCall(array $toolCall): ToolCall
    {
        if (isset($toolCall['function']['arguments']) && '' !== $toolCall['function']['arguments']) {
            try {
                $arguments = json_decode($toolCall['function']['arguments'], true, flags: \JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new MalformedToolCallException(\sprintf('Model returned malformed JSON arguments for the "%s" tool: "%s"', $toolCall['function']['name'] ?? '', $e->getMessage()), 0, $e);
            }
        } else {
            $arguments = [];
        }

        return new ToolCall($toolCall['id'], $toolCall['function']['name'] ?? '', $arguments);
    }

    /**
     * Maps each `delta.tool_calls` entry of a chunk to its tool call slot, and whether it starts that call.
     *
     * Only a non-empty id that differs from the slot's id starts a call: Qwen / DashScope repeat the id as "" on
     * continuations. Without `index`, a known id selects its slot and a new id or a name opens the next one.
     * An argument-only fragment without an id or index falls back to the last opened slot.
     *
     * @param array<int, array<string, mixed>> $toolCalls Already-accumulated tool calls (before this chunk)
     * @param array<string, mixed>             $data
     *
     * @return array<int, array{0: int, 1: bool}>
     */
    private function resolveToolCallSlots(array $toolCalls, array $data): array
    {
        $ids = array_map(static fn (array $toolCall): string => $toolCall['id'] ?? '', $toolCalls);
        $slots = [];

        foreach ($data['choices'][0]['delta']['tool_calls'] ?? [] as $i => $toolCall) {
            $id = $toolCall['id'] ?? '';
            $last = array_key_last($ids);

            if (isset($toolCall['index'])) {
                $slot = $toolCall['index'];
                $starts = '' !== $id && $id !== ($ids[$slot] ?? null);
            } else {
                $knownSlot = '' !== $id ? array_search($id, $ids, true) : false;
                $starts = false === $knownSlot && ('' !== $id || '' !== ($toolCall['function']['name'] ?? ''));

                if (false !== $knownSlot) {
                    $slot = $knownSlot;
                } elseif ($starts) {
                    $slot = null === $last ? 0 : max(array_keys($ids)) + 1;
                } else {
                    $slot = $last ?? 0;
                }
            }

            if ($starts) {
                $ids[$slot] = $id;
            }

            $slots[$i] = [$slot, $starts];
        }

        return $slots;
    }

    private function isRateLimitError(mixed $code, mixed $type): bool
    {
        return \in_array($code, ['rate_limit_exceeded', 'rate_limit_error', 'too_many_requests'], true)
            || \in_array($type, ['rate_limit_exceeded', 'rate_limit_error', 'too_many_requests'], true);
    }

    private function isServerError(mixed $code, mixed $type): bool
    {
        return \in_array($code, ['server_error', 'internal_error'], true)
            || \in_array($type, ['server_error', 'internal_error'], true);
    }
}
