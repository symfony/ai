<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform;

/**
 * Names of the invocation options the platform knows; everything else goes under PROVIDER_OPTIONS.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class PlatformOptions
{
    public const MAX_OUTPUT_TOKENS = 'max_output_tokens';
    public const TEMPERATURE = 'temperature';
    public const LANGUAGE = 'language';

    public const STREAM = 'stream';
    public const TOOLS = 'tools';
    public const RESPONSE_FORMAT = 'response_format';
    public const QUESTIONS = 'questions';

    /**
     * Options of the HTTP request sent to the provider, like "timeout" or "max_duration".
     *
     * The bridge's own request options, like "headers", cannot be overridden, and the payload
     * options "body" and "json" are not supported.
     */
    public const HTTP_OPTIONS = 'http_options';

    public const PROVIDER_OPTIONS = 'provider_options';

    private const NAMES = [
        self::MAX_OUTPUT_TOKENS,
        self::TEMPERATURE,
        self::LANGUAGE,
        self::STREAM,
        self::TOOLS,
        self::RESPONSE_FORMAT,
        self::QUESTIONS,
        self::HTTP_OPTIONS,
        self::PROVIDER_OPTIONS,
    ];

    private function __construct()
    {
    }

    public static function isPlatformOption(string $name): bool
    {
        return \in_array($name, self::NAMES, true);
    }

    /**
     * Moves the options that are not platform options under PROVIDER_OPTIONS.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public static function nest(array $options): array
    {
        $nested = [];
        $providerOptions = [];

        foreach ($options as $name => $value) {
            if (self::isPlatformOption($name)) {
                $nested[$name] = $value;
            } else {
                $providerOptions[$name] = $value;
            }
        }

        if ([] !== $providerOptions) {
            $nested[self::PROVIDER_OPTIONS] = [...$providerOptions, ...$nested[self::PROVIDER_OPTIONS] ?? []];
        }

        return $nested;
    }

    /**
     * Merges the options, the provider options one by one, with the overriding ones winning.
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    public static function merge(array $options, array $overrides): array
    {
        $merged = array_merge($options, $overrides);

        if (\is_array($options[self::PROVIDER_OPTIONS] ?? null) && \is_array($overrides[self::PROVIDER_OPTIONS] ?? null)) {
            $merged[self::PROVIDER_OPTIONS] = array_merge($options[self::PROVIDER_OPTIONS], $overrides[self::PROVIDER_OPTIONS]);
        }

        return $merged;
    }

    /**
     * Translates the options into the ones the provider expects, in their order with the renamed ones last.
     *
     * Platform options without a wire field are dropped. A provider option wins over a platform
     * option for the same wire field, but lists like the tools are appended to it. Dots in a wire field
     * nest it, like "generationConfig.maxOutputTokens".
     *
     * @param array<string, mixed>  $options    the invocation options
     * @param array<string, string> $wireFields wire field per platform option, like [self::MAX_OUTPUT_TOKENS => 'max_tokens']
     *
     * @return array<string, mixed>
     */
    public static function toProviderOptions(array $options, array $wireFields = []): array
    {
        $providerOptions = [];
        $renamed = array_filter($options, static fn (string $name): bool => isset($wireFields[$name]) && $name !== $wireFields[$name], \ARRAY_FILTER_USE_KEY);

        foreach ([...array_diff_key($options, $renamed), ...$renamed] as $name => $value) {
            if (self::PROVIDER_OPTIONS === $name) {
                foreach ($value as $key => $providerValue) {
                    $providerOptions[$key] = self::combine($providerOptions[$key] ?? null, $providerValue);
                }

                continue;
            }

            if (null === $value || !isset($wireFields[$name])) {
                continue;
            }

            $target = &$providerOptions;
            $path = explode('.', $wireFields[$name]);
            $last = array_pop($path);

            foreach ($path as $key) {
                if (!isset($target[$key]) || !\is_array($target[$key])) {
                    $target[$key] = [];
                }
                $target = &$target[$key];
            }

            $target[$last] = \array_key_exists($last, $target) ? self::combine($value, $target[$last]) : $value;
            unset($target);
        }

        return $providerOptions;
    }

    private static function combine(mixed $platformValue, mixed $providerValue): mixed
    {
        if (\is_array($platformValue) && \is_array($providerValue) && array_is_list($platformValue) && array_is_list($providerValue)) {
            return [...$platformValue, ...$providerValue];
        }

        return $providerValue;
    }
}
