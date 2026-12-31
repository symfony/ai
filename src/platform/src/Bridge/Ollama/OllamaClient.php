<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Ollama;

use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\JsonBodyEncodingTrait;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\Stream\NdjsonStream;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class OllamaClient implements ModelClientInterface
{
    use JsonBodyEncodingTrait;

    private const CHAT_TOP_LEVEL_KEYS = [
        'stream',
        'format',
        'keep_alive',
        'tools',
        'think',
        'logprobs',
        'top_logprobs',
    ];

    private const EMBED_TOP_LEVEL_KEYS = [
        'truncate',
        'keep_alive',
        'dimensions',
    ];

    /**
     * @param positive-int|null $numCtx The context window chat models are loaded with when a call sets no "num_ctx" option
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ?int $numCtx = null,
    ) {
    }

    public function supports(Model $model): bool
    {
        return $model instanceof Ollama && !$model instanceof Decision && !$model instanceof TextToSpeech;
    }

    public function request(Model $model, array|string $payload, array $options = []): RawHttpResult
    {
        /** @var array<string, mixed> $httpOptions */
        $httpOptions = $options[PlatformOptions::HTTP_OPTIONS] ?? [];
        unset($options[PlatformOptions::HTTP_OPTIONS]);

        return match (true) {
            $model->supports(Capability::INPUT_MESSAGES) => $this->doCompletionRequest($payload, $options, $httpOptions),
            $model->supports(Capability::EMBEDDINGS) => $this->doEmbeddingsRequest($model, $payload, $options, $httpOptions),
            default => throw new InvalidArgumentException(\sprintf('Unsupported model "%s": "%s".', $model::class, $model->getName())),
        };
    }

    /**
     * @param array<string|int, mixed> $payload
     * @param array<string, mixed>     $options
     * @param array<string, mixed>     $httpOptions
     */
    private function doCompletionRequest(array|string $payload, array $options = [], array $httpOptions = []): RawHttpResult
    {
        if (\is_string($payload)) {
            throw new InvalidArgumentException(\sprintf('Payload must be an array, but a string was given to "%s".', self::class));
        }

        $options = PlatformOptions::toProviderOptions($options, [
            PlatformOptions::STREAM => 'stream',
            PlatformOptions::TOOLS => 'tools',
            PlatformOptions::RESPONSE_FORMAT => 'response_format',
            PlatformOptions::TEMPERATURE => 'temperature',
        ]);

        // Revert Ollama's default streaming behavior
        $options['stream'] ??= false;

        if (isset($options['response_format']['json_schema']['schema'])) {
            $options['format'] = $options['response_format']['json_schema']['schema'];
            unset($options['response_format']);
        }

        $options = $this->normalizeOllamaOptions($options, self::CHAT_TOP_LEVEL_KEYS);

        if (null !== $this->numCtx) {
            $options['options']['num_ctx'] ??= $this->numCtx;
        }

        $response = $this->httpClient->request('POST', 'api/chat', [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => $this->encodeJsonBody(array_merge($options, $payload)),
        ] + $httpOptions);

        return new RawHttpResult($response, new NdjsonStream());
    }

    /**
     * @param array<string|int, mixed> $payload
     * @param array<string, mixed>     $options
     * @param array<string, mixed>     $httpOptions
     */
    private function doEmbeddingsRequest(Model $model, array|string $payload, array $options = [], array $httpOptions = []): RawHttpResult
    {
        $options = self::normalizeOllamaOptions(PlatformOptions::toProviderOptions($options), self::EMBED_TOP_LEVEL_KEYS);

        return new RawHttpResult($this->httpClient->request('POST', 'api/embed', [
            'json' => array_merge($options, [
                'model' => $model->getName(),
                'input' => $payload,
            ]),
        ] + $httpOptions));
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string>        $topLevelKeys
     *
     * @return array<string, mixed>
     */
    private static function normalizeOllamaOptions(array $options, array $topLevelKeys): array
    {
        $topLevelOptions = [];
        $nested = [];

        if (isset($options['options']) && \is_array($options['options'])) {
            $nested = $options['options'];
        }

        foreach ($options as $key => $value) {
            if ('options' === $key) {
                continue;
            }

            if (\in_array($key, $topLevelKeys, true)) {
                $topLevelOptions[$key] = $value;
            } else {
                $nested[$key] ??= $value;
            }
        }

        if ([] !== $nested) {
            $topLevelOptions['options'] = $nested;
        }

        return $topLevelOptions;
    }
}
