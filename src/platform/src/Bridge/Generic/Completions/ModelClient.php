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
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\JsonBodyEncodingTrait;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\Component\HttpClient\EventSourceHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * This default implementation is based on OpenAI's initial completion endpoint, that got later adopted by other
 * providers as well. It can be used by any bridge or directly with the default Factory.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
class ModelClient implements ModelClientInterface
{
    use JsonBodyEncodingTrait;

    private readonly EventSourceHttpClient $httpClient;
    private readonly string $baseUrl;

    /**
     * @param string $baseUrl Base URL of an OpenAI-compatible endpoint, with or without a trailing slash
     */
    public function __construct(
        HttpClientInterface $httpClient,
        string $baseUrl,
        #[\SensitiveParameter] private readonly ?string $apiKey = null,
        private readonly string $path = '/chat/completions',
    ) {
        $this->httpClient = $httpClient instanceof EventSourceHttpClient ? $httpClient : new EventSourceHttpClient($httpClient);
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function supports(Model $model): bool
    {
        return $model instanceof CompletionsModel;
    }

    public function request(Model $model, array|string $payload, array $options = []): RawHttpResult
    {
        if (\is_string($payload)) {
            throw new InvalidArgumentException(\sprintf('Payload must be an array, but a string was given to "%s".', self::class));
        }

        /** @var array<string, mixed> $httpOptions */
        $httpOptions = $options[PlatformOptions::HTTP_OPTIONS] ?? [];
        unset($options[PlatformOptions::HTTP_OPTIONS]);

        $options = PlatformOptions::toProviderOptions($options, [
            PlatformOptions::STREAM => 'stream',
            PlatformOptions::TOOLS => 'tools',
            PlatformOptions::RESPONSE_FORMAT => 'response_format',
            PlatformOptions::MAX_OUTPUT_TOKENS => 'max_tokens',
            PlatformOptions::TEMPERATURE => 'temperature',
        ]);

        // Request usage stats for streamed responses by default,
        // but preserve explicit stream_options when provided.
        if ($options['stream'] ?? false) {
            if (!\array_key_exists('stream_options', $options)) {
                $options['stream_options'] = ['include_usage' => true];
            }
        }

        // Some OpenAI-compatible providers do not default "tool_choice" to "auto" server-side,
        // which makes the model answer with a text response instead of a proper tool call.
        if ([] !== ($options['tools'] ?? [])) {
            $options['tool_choice'] ??= 'auto';
        }

        // cacheRetention is an internal Symfony AI option consumed by PromptCacheNormalizer
        // (Anthropic-only).  Strip it here so it is never forwarded to OpenAI-compatible
        // endpoints, which reject unknown request body fields with a 400 error.
        unset($options['cacheRetention']);

        return new RawHttpResult($this->httpClient->request('POST', $this->baseUrl.$this->path, [
            'auth_bearer' => $this->apiKey,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => $this->encodeJsonBody(array_merge($options, $payload)),
        ] + $httpOptions));
    }
}
