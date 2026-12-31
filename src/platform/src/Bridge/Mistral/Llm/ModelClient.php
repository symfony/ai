<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Mistral\Llm;

use Symfony\AI\Platform\Bridge\Mistral\Batch\BatchClient;
use Symfony\AI\Platform\Bridge\Mistral\Mistral;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\JsonBodyEncodingTrait;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\Component\HttpClient\EventSourceHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ModelClient implements ModelClientInterface
{
    use JsonBodyEncodingTrait;

    public const BATCH = 'batch';

    /**
     * The endpoint this model family talks to, and therefore the one its batches are submitted to.
     */
    public const PATH = '/v1/chat/completions';

    private readonly EventSourceHttpClient $httpClient;
    private readonly string $baseUrl;
    private readonly BatchClient $batchClient;

    /**
     * @param string $baseUrl Base URL of a Mistral-compatible endpoint, with or without a trailing slash
     */
    public function __construct(
        HttpClientInterface $httpClient,
        #[\SensitiveParameter] private readonly string $apiKey,
        string $baseUrl = 'https://api.mistral.ai',
    ) {
        $this->httpClient = $httpClient instanceof EventSourceHttpClient ? $httpClient : new EventSourceHttpClient($httpClient);
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->batchClient = new BatchClient($this->httpClient, $apiKey, $this->baseUrl, self::PATH);
    }

    public function supports(Model $model): bool
    {
        return $model instanceof Mistral;
    }

    public function request(Model $model, array|string $payload, array $options = []): RawHttpResult
    {
        if (\is_string($payload)) {
            throw new InvalidArgumentException(\sprintf('Payload must be an array, but a string was given to "%s".', self::class));
        }

        /** @var array<string, mixed> $httpOptions */
        $httpOptions = $options[PlatformOptions::HTTP_OPTIONS] ?? [];
        unset($options[PlatformOptions::HTTP_OPTIONS]);

        $batch = $options[PlatformOptions::PROVIDER_OPTIONS][self::BATCH] ?? false;
        unset($options[PlatformOptions::PROVIDER_OPTIONS][self::BATCH]);

        if ($batch) {
            return $this->submitBatch($model, $payload, $options, $httpOptions);
        }

        return new RawHttpResult($this->httpClient->request('POST', $this->baseUrl.self::PATH, [
            'auth_bearer' => $this->apiKey,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'body' => $this->encodeJsonBody($this->createBody($payload, $options)),
        ] + $httpOptions));
    }

    /**
     * The request body of a single chat completion, separate from sending it so a batch can build one per line.
     *
     * @param array<string|int, mixed> $payload
     * @param array<string, mixed>     $options
     *
     * @return array<string|int, mixed>
     */
    private function createBody(array $payload, array $options): array
    {
        $options = PlatformOptions::toProviderOptions($options, [
            PlatformOptions::STREAM => 'stream',
            PlatformOptions::TOOLS => 'tools',
            PlatformOptions::RESPONSE_FORMAT => 'response_format',
            PlatformOptions::MAX_OUTPUT_TOKENS => 'max_tokens',
            PlatformOptions::TEMPERATURE => 'temperature',
        ]);

        return array_merge($options, $payload);
    }

    /**
     * Turns the normalized inputs into one request body each, keyed by the identifier to report it back under.
     *
     * @param array<string|int, mixed> $payload
     * @param array<string, mixed>     $options
     * @param array<string, mixed>     $httpOptions
     */
    private function submitBatch(Model $model, array $payload, array $options, array $httpOptions): RawHttpResult
    {
        if ([] === $payload) {
            throw new InvalidArgumentException('A batch invocation expects a non-empty array of inputs.');
        }

        if ($options['stream'] ?? false) {
            throw new InvalidArgumentException('A batch is answered as a file later on, so it cannot be streamed.');
        }

        $requests = [];

        foreach ($payload as $customId => $input) {
            // A single input normalizes into the keys of one chat completion request, not into a map of them.
            if (\in_array($customId, ['messages', 'model'], true)) {
                throw new InvalidArgumentException('A batch invocation expects an array of inputs, keyed by the identifier to report each result under, and not a single input.');
            }

            if (!\is_array($input) || !\is_array($input['messages'] ?? null)) {
                throw new InvalidArgumentException(\sprintf('The input "%s" of the batch did not normalize into a request, a batch takes the same inputs as any other invocation - a "%s", for instance - one per identifier.', $customId, MessageBag::class));
            }

            $requests[$customId] = $this->createBody($input, $options);
        }

        return $this->batchClient->submit($model->getName(), $requests, $httpOptions);
    }
}
