<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store;

/**
 * @author Johannes Wachter <johannes@sulu.io>
 *
 * @internal
 */
final class HttpOptions
{
    /**
     * Adds the options given by the caller to the options of a request, the latter winning.
     *
     * @param array<string, mixed> $httpOptions
     * @param array<string, mixed> $requestOptions
     *
     * @return array<string, mixed>
     */
    public static function merge(array $httpOptions, array $requestOptions): array
    {
        if (isset($httpOptions['headers'], $requestOptions['headers'])) {
            $requestOptions['headers'] = self::mergeHeaders($httpOptions['headers'], $requestOptions['headers']);
        }

        return [...$httpOptions, ...$requestOptions];
    }

    /**
     * @param iterable<int|string, mixed> $headers
     * @param array<string, string>       $requestHeaders
     *
     * @return array<int|string, mixed>
     */
    private static function mergeHeaders(iterable $headers, array $requestHeaders): array
    {
        $reserved = array_change_key_case($requestHeaders);
        $merged = [];

        foreach ($headers as $name => $value) {
            // HttpClient also accepts a list of "Name: value" strings
            $headerName = \is_int($name) && \is_string($value) ? explode(':', $value, 2)[0] : $name;

            if (isset($reserved[strtolower((string) $headerName)])) {
                continue;
            }

            if (\is_int($name)) {
                $merged[] = $value;
            } else {
                $merged[$name] = $value;
            }
        }

        foreach ($requestHeaders as $name => $value) {
            $merged[$name] = $value;
        }

        return $merged;
    }
}
