<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Anthropic;

use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\JsonBodyEncodingTrait;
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
    use JsonSchemaSanitizerTrait;
    use PromptCachingTrait;

    /**
     * Anthropic requires a versioned `type` per server tool, so only tools whose
     * result blocks the converter can round-trip are mapped here. Anything else
     * stays reachable through the raw `tools` option.
     *
     * @var array<string, array{type: string, name: string}>
     */
    private const SERVER_TOOLS = [
        'web_search' => ['type' => 'web_search_20250305', 'name' => 'web_search'],
        'code_execution' => ['type' => 'code_execution_20250825', 'name' => 'code_execution'],
        'tool_search_tool_bm25' => ['type' => 'tool_search_tool_bm25_20251119', 'name' => 'tool_search_tool_bm25'],
        'tool_search_tool_regex' => ['type' => 'tool_search_tool_regex_20251119', 'name' => 'tool_search_tool_regex'],
    ];

    private readonly EventSourceHttpClient $httpClient;
    private readonly string $baseUrl;

    /**
     * @param 'none'|'short'|'long' $cacheRetention Controls Anthropic prompt-caching retention:
     *                                              - 'short': 5-minute cache window (default Anthropic ephemeral TTL)
     *                                              - 'long':  1-hour cache window; only available on api.anthropic.com
     *                                              - 'none':  prompt caching disabled
     * @param string                $baseUrl        Base URL of an Anthropic-compatible endpoint, without trailing slash
     */
    public function __construct(
        HttpClientInterface $httpClient,
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly string $cacheRetention = 'short',
        string $baseUrl = 'https://api.anthropic.com',
    ) {
        if (!\in_array($cacheRetention, ['none', 'short', 'long'], true)) {
            throw new InvalidArgumentException(\sprintf('Invalid cache retention "%s". Supported values are "none", "short" and "long".', $cacheRetention));
        }

        $this->httpClient = $httpClient instanceof EventSourceHttpClient ? $httpClient : new EventSourceHttpClient($httpClient);
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function supports(Model $model): bool
    {
        return $model instanceof Claude;
    }

    public function request(Model $model, array|string $payload, array $options = []): RawHttpResult
    {
        if (\is_string($payload)) {
            throw new InvalidArgumentException(\sprintf('Payload must be an array, but a string was given to "%s".', self::class));
        }

        /** @var array<string, mixed> $httpOptions */
        $httpOptions = $options[PlatformOptions::HTTP_OPTIONS] ?? [];
        unset($options[PlatformOptions::HTTP_OPTIONS]);

        $headers = [
            'x-api-key' => $this->apiKey,
            'anthropic-version' => '2023-06-01',
            'content-type' => 'application/json',
        ];

        // Anthropic expects "max_tokens"; an explicit one wins over the canonical option
        if (isset($options[PlatformOptions::MAX_OUTPUT_TOKENS])) {
            $options['max_tokens'] ??= $options[PlatformOptions::MAX_OUTPUT_TOKENS];
            unset($options[PlatformOptions::MAX_OUTPUT_TOKENS]);
        }

        $payload = $this->dropOrphanedToolSearches($payload, $options['tools'] ?? []);

        $cacheControl = $this->getCacheControl($this->cacheRetention);
        $payload = $this->injectMessagesCacheControl($payload, $cacheControl);
        $payload = $this->injectSystemCacheControl($payload, $cacheControl);

        if (isset($options['tools'])) {
            $options['tool_choice'] ??= ['type' => 'auto'];
            $options['tools'] = $this->injectToolsCacheControl($options['tools'], $cacheControl);
        }

        if (isset($options['server_tools'])) {
            $serverTools = $this->mapServerTools($options['server_tools']);
            unset($options['server_tools']);

            if ([] !== $serverTools) {
                $options['tools'] = array_merge($options['tools'] ?? [], $serverTools);
                $options['tool_choice'] ??= ['type' => 'auto'];
            }
        }

        if ($this->hasDeferredTools($options['tools'] ?? []) && !$this->hasToolSearchTool($options['tools'])) {
            $options['tools'][] = self::SERVER_TOOLS['tool_search_tool_bm25'];
        }

        // Adaptive thinking enables interleaved thinking on its own; the beta
        // header is only needed for the legacy enabled/budget_tokens format.
        if ('enabled' === ($options['thinking']['type'] ?? null)) {
            $options['beta_features'][] = 'interleaved-thinking-2025-05-14';
        }

        if (isset($options['response_format'])) {
            $schema = $options['response_format']['json_schema']['schema'] ?? [];
            $options['output_config']['format'] = [
                'type' => 'json_schema',
                'schema' => \is_array($schema) ? $this->normalizeStructuredOutputSchema($schema) : $schema,
            ];
            unset($options['response_format']);
        }

        if (isset($options['beta_features']) && \is_array($options['beta_features']) && \count($options['beta_features']) > 0) {
            $headers['anthropic-beta'] = implode(',', $options['beta_features']);
            unset($options['beta_features']);
        }

        return new RawHttpResult($this->httpClient->request('POST', $this->baseUrl.'/v1/messages', [
            'headers' => $headers,
            'body' => $this->encodeJsonBody(array_merge($options, $payload)),
        ] + $httpOptions));
    }

    /**
     * Anthropic rejects a replayed tool search whose found tools are not part of the request.
     *
     * @param array<string, mixed>       $payload
     * @param list<array<string, mixed>> $tools
     *
     * @return array<string, mixed>
     */
    private function dropOrphanedToolSearches(array $payload, array $tools): array
    {
        if (!\is_array($payload['messages'] ?? null)) {
            return $payload;
        }

        $available = [];
        foreach ($tools as $tool) {
            if (\is_string($tool['name'] ?? null)) {
                $available[$tool['name']] = true;
            }
        }

        foreach ($payload['messages'] as $messageIndex => $message) {
            if (!\is_array($message) || !\is_array($message['content'] ?? null)) {
                continue;
            }

            $orphaned = [];
            foreach ($message['content'] as $block) {
                if ('tool_search_tool_result' !== ($block['type'] ?? null) || !\is_string($block['tool_use_id'] ?? null)) {
                    continue;
                }

                foreach ($block['content']['tool_references'] ?? [] as $reference) {
                    if (!isset($available[$reference['tool_name'] ?? ''])) {
                        $orphaned[$block['tool_use_id']] = true;
                    }
                }
            }

            if ([] === $orphaned) {
                continue;
            }

            $payload['messages'][$messageIndex]['content'] = array_values(array_filter(
                $message['content'],
                static fn (mixed $block): bool => !isset($orphaned[$block['id'] ?? $block['tool_use_id'] ?? '']),
            ));
        }

        return $payload;
    }

    /**
     * @param list<array<string, mixed>> $tools
     */
    private function hasDeferredTools(array $tools): bool
    {
        foreach ($tools as $tool) {
            if (true === ($tool['defer_loading'] ?? false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $tools
     */
    private function hasToolSearchTool(array $tools): bool
    {
        foreach ($tools as $tool) {
            if (\is_string($tool['type'] ?? null) && str_starts_with($tool['type'], 'tool_search_tool_')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, array<string, mixed>|bool|null> $serverTools Name => params, `true` for "enabled, no params", falsy to skip
     *
     * @return list<array<string, mixed>>
     */
    private function mapServerTools(array $serverTools): array
    {
        $tools = [];

        foreach ($serverTools as $tool => $params) {
            if (!$params) {
                continue;
            }

            if (!isset(self::SERVER_TOOLS[$tool])) {
                throw new InvalidArgumentException(\sprintf('Unsupported Anthropic server tool "%s". Supported server tools are "%s". Use the "tools" option to pass an unmapped tool through verbatim.', $tool, implode('", "', array_keys(self::SERVER_TOOLS))));
            }

            $tools[] = \is_array($params) ? array_merge(self::SERVER_TOOLS[$tool], $params) : self::SERVER_TOOLS[$tool];
        }

        return $tools;
    }
}
