<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Encoding;

/**
 * Masks secrets in the data that tools hand over to the AI: values stored under a
 * sensitive key, and secrets embedded in free text such as log messages or URLs.
 *
 * @author Grégoire Pineau <lyrixx@lyrixx.info>
 *
 * @internal
 */
final class SecretRedactor
{
    private const REDACTED = '***REDACTED***';
    private const WITHHELD = self::REDACTED.' (text withheld: scrubbing failed)';

    /**
     * Key-name substrings (case-insensitive, hyphens read as underscores). Bare `KEY`
     * and `AUTH` are excluded to avoid redacting common non-sensitive keys (`key`,
     * `author`); the narrower `AUTHORIZATION`/`AUTHENTICATION`/`OAUTH` cover the real cases.
     *
     * @var list<string>
     */
    private const SENSITIVE_KEY_PATTERNS = [
        'PASSWORD',
        'PASSWD',
        'PASSPHRASE',
        'PWD',
        'SECRET',
        'TOKEN',
        'JWT',
        'API_KEY',
        'APIKEY',
        'ACCESS_KEY',
        'SIGNING_KEY',
        'ENCRYPTION_KEY',
        'OAUTH',
        'AUTHORIZATION',
        'AUTHENTICATION',
        'CREDENTIAL',
        'PRIVATE',
        'BEARER',
        'CSRF',
        'XSRF',
        'SESSION',
        'SESSID',
        'SIGNATURE',
        'SALT',
        'COOKIE',
        'OTP',
    ];

    /**
     * Narrower than SENSITIVE_KEY_PATTERNS, since free text uses words like `session`
     * or `token_count` for other things: these words may sit anywhere in a key...
     *
     * @var list<string>
     */
    private const SENSITIVE_TEXT_KEY_WORDS = [
        'PASSWORD',
        'PASSWD',
        'PASSPHRASE',
        'SECRET',
    ];

    /**
     * ... and these only at its end, so that `tokenizer` or `max_tokens` stay readable.
     *
     * @var list<string>
     */
    private const SENSITIVE_TEXT_KEY_SUFFIXES = [
        'PWD',
        'TOKEN',
        'JWT',
        'API_KEY',
        'ACCESS_KEY',
        'PRIVATE_KEY',
        'SIGNING_KEY',
        'ENCRYPTION_KEY',
        'AUTHORIZATION',
        'CREDENTIAL',
        'CREDENTIALS',
        'BEARER',
        'COOKIE',
        'SESSID',
        'SESSION_ID',
        'SIGNATURE',
        'OTP',
    ];

    public static function isSensitiveKey(string $key): bool
    {
        $upperKey = str_replace('-', '_', strtoupper($key));
        foreach (self::SENSITIVE_KEY_PATTERNS as $pattern) {
            if (str_contains($upperKey, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Redacts the values stored under a sensitive key and masks the secrets embedded
     * in the other strings, recursively.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, mixed> $data
     *
     * @return array<TKey, mixed>
     */
    public static function redactArray(array $data): array
    {
        foreach ($data as $key => $value) {
            if (\is_string($key) && self::isSensitiveKey($key)) {
                $data[$key] = self::REDACTED;
                continue;
            }

            if (\is_array($value)) {
                $data[$key] = self::redactArray($value);
            } elseif (\is_string($value)) {
                $data[$key] = self::redactText($value);
            }
        }

        return $data;
    }

    /**
     * Masks high-confidence secret shapes in free text: URL passwords, Authorization
     * and Cookie header values, auth scheme tokens, the value of any `key=value`,
     * `key: value` or `key => value` pair whose key is sensitive, which covers JSON
     * fields and PHP arrays, and the URLs as redactUrls() does.
     */
    public static function redactText(string $text): string
    {
        // DSN password, the user may be empty: redis://:pass@host; before the URLs, as a password may contain a quote
        $text = preg_replace('#([a-z][a-z0-9+.\-]*://[^/\s:@]*:)[^/\s@]+(@)#i', '$1'.self::REDACTED.'$2', $text);
        if (null === $text) {
            return self::WITHHELD;
        }

        $text = self::redactUrls($text);

        $patterns = [
            '/\b((?:Authorization|(?:Set-)?Cookie)[ \t]*:(?!:)[ \t]*)[^\r\n"\']+/i' => '$1'.self::REDACTED,
            // Lowercase "basic" and "digest" are ordinary words in log messages
            '/\b((?i:Bearer)|Basic|Digest)\s+[A-Za-z0-9+\/=._\-]+/' => '$1 '.self::REDACTED,
            // Not after a slash (file:line, host:port), a namespace separator or a `::`, nor on a value masked above; a secret may contain `,` or `;`
            '/(?:(?<![\w.\/\\\\-])|(?<=\\\\)(?-i:(?![A-Z])))([\w.\-]*(?:(?:'.self::textKeyAlternation(self::SENSITIVE_TEXT_KEY_WORDS).')[\w.\-]*|(?:'.self::textKeyAlternation(self::SENSITIVE_TEXT_KEY_SUFFIXES).')))(["\']?\s*(?:=>|=|:(?!:))\s*)(?!'.preg_quote(self::REDACTED, '/').')(?:"(?:[^"\\\\]|\\\\.)*+"|\'(?:[^\'\\\\]|\\\\.)*+\'|\S+)/i' => '$1$2'.self::REDACTED,
        ];

        foreach ($patterns as $pattern => $replacement) {
            $result = preg_replace($pattern, $replacement, $text);
            if (null === $result) {
                // Fail closed, e.g. when a pathological text hits the backtrack limit
                return self::WITHHELD;
            }

            $text = $result;
        }

        return $text;
    }

    /**
     * Masks with redactUrl() the URLs found in free text: the absolute URLs that
     * have a host, and the bare targets of request lines such as `GET /v1/me?token=…`.
     */
    public static function redactUrls(string $text): string
    {
        $text = preg_replace_callback(
            '~[a-z][a-z0-9+.\-]*://[^/\s\'"<>][^\s\'"<>]*~i',
            static fn (array $match): string => self::redactUrl($match[0]),
            $text,
        ) ?? self::WITHHELD;

        // Only a word that starts with a slash and has a query, so that prose ending in a question mark is left alone
        return preg_replace_callback(
            '~(?<![^\s\'"])/[^\s\'"?<>]*\?[^\s\'"<>]+~',
            static fn (array $match): string => self::redactUrl($match[0]),
            $text,
        ) ?? self::WITHHELD;
    }

    /**
     * Drops the userinfo and the fragment of an absolute or relative URL, and masks
     * its whole query string, where credentials and one-time tokens commonly live,
     * and the path segments that look like tokens.
     */
    public static function redactUrl(string $url): string
    {
        $parts = parse_url($url);
        if (false === $parts || (isset($parts['scheme']) && !isset($parts['host']))) {
            return self::REDACTED;
        }

        $origin = '';
        if (isset($parts['host'])) {
            $origin = (isset($parts['scheme']) ? $parts['scheme'].':' : '').'//'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        }

        $query = '' !== ($parts['query'] ?? '') ? '?'.self::REDACTED : '';

        return $origin.self::redactPath($parts['path'] ?? '').$query;
    }

    /**
     * @param list<string> $patterns
     */
    private static function textKeyAlternation(array $patterns): string
    {
        return implode('|', array_map(
            static fn (string $pattern): string => str_replace('_', '[_-]?', $pattern),
            $patterns,
        ));
    }

    private static function redactPath(string $path): string
    {
        $segments = explode('/', $path);
        foreach ($segments as $index => $segment) {
            if (self::looksLikeToken($segment)) {
                $segments[$index] = self::REDACTED;
            }
        }

        return implode('/', $segments);
    }

    private static function looksLikeToken(string $value): bool
    {
        if (\strlen($value) < 16) {
            return false;
        }

        // Lowercase slugs are kept, hex, base64, UUIDs and mixed-case strings are tokens
        return 1 !== preg_match('/^[a-z][a-z0-9]*(?:[_-][a-z][a-z0-9]*)+$/', $value);
    }
}
