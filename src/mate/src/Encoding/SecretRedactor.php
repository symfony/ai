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
     * header values, auth scheme tokens and the value of any `key=value` or `key: value`
     * pair whose key is sensitive, which covers URL query parameters and JSON fields.
     */
    public static function redactText(string $text): string
    {
        $patterns = [
            // DSN password, the user may be empty: redis://:pass@host
            '#([a-z][a-z0-9+.\-]*://[^/\s:@]*:)[^/\s@]+(@)#i' => '$1'.self::REDACTED.'$2',
            '/\b(Authorization[ \t]*:(?!:)[ \t]*)[^\r\n"\']+/i' => '$1'.self::REDACTED,
            // Lowercase "basic" and "digest" are ordinary words in log messages
            '/\b((?i:Bearer)|Basic|Digest)\s+[A-Za-z0-9+\/=._\-]+/' => '$1 '.self::REDACTED,
            // Not after a slash (file:line, host:port), a namespace separator or a `::`
            '/(?:(?<![\w.\/\\\\-])|(?<=\\\\)(?-i:(?![A-Z])))([\w.\-]*(?:'.self::sensitiveKeyAlternation().')[\w.\-]*)(["\']?\s*(?:=|:(?!:))\s*)(?:"[^"]*"|\'[^\']*\'|[^\s,;]+)/i' => '$1$2'.self::REDACTED,
        ];

        foreach ($patterns as $pattern => $replacement) {
            $result = preg_replace($pattern, $replacement, $text);
            if (null === $result) {
                // Fail closed, e.g. when a pathological text hits the backtrack limit
                return self::REDACTED.' (text withheld: scrubbing failed)';
            }

            $text = $result;
        }

        return $text;
    }

    /**
     * Drops the userinfo and the fragment of a URL and masks its whole query string,
     * where credentials and one-time tokens commonly live.
     */
    public static function redactUrl(string $url): string
    {
        $url = preg_replace('~(://)[^/@\s]*@~', '$1', $url) ?? $url;
        $url = preg_replace('~\?[^#\s]*~', '?'.self::REDACTED, $url) ?? $url;

        return preg_replace('~#[^\s]*~', '', $url) ?? $url;
    }

    private static function sensitiveKeyAlternation(): string
    {
        return implode('|', array_map(
            static fn (string $pattern): string => str_replace('_', '[_-]?', $pattern),
            self::SENSITIVE_KEY_PATTERNS,
        ));
    }
}
