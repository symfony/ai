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

use Symfony\AI\Store\Exception\ExceptionInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\RuntimeException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @internal
 */
final class HttpExceptionConverter
{
    /**
     * Converts an exception of the HTTP client, or of decoding a response, into one of the component.
     */
    public static function convert(HttpClientExceptionInterface|\JsonException $exception): ExceptionInterface
    {
        if ($exception instanceof HttpExceptionInterface) {
            return new RuntimeException(self::describeResponse($exception->getResponse()), $exception->getCode(), $exception);
        }

        // the HTTP client marks an invalid URL or option as transport error too
        if ($exception instanceof \InvalidArgumentException) {
            return new InvalidArgumentException(self::removeCredentials(self::removeInvalidValues($exception->getMessage())), previous: $exception);
        }

        $message = self::removeCredentials($exception->getMessage());

        if ($exception instanceof \JsonException) {
            $message = 'Invalid JSON: '.$message;
        }

        return new RuntimeException($message, previous: $exception);
    }

    private static function describeResponse(ResponseInterface $response): string
    {
        $url = $response->getInfo('url');
        $message = \sprintf('HTTP %d returned for "%s"', $response->getInfo('http_code'), self::removeCredentials(\is_string($url) ? $url : ''));

        try {
            $body = trim(mb_scrub($response->getContent(false), 'UTF-8'));
        } catch (HttpClientExceptionInterface) {
            $body = '';
        }

        if ('' === $body) {
            return $message.'.';
        }

        return $message.': '.(preg_replace('/^(.{500}).+$/su', '$1...', $body) ?? $body);
    }

    /**
     * Drops the quoted URL, header or token, as an invalid one has no reliable structure to remove only its credentials.
     */
    private static function removeInvalidValues(string $message): string
    {
        return preg_replace(['~".*@[^"]*~s', '~( found in |"auth_bearer": )".*"~s'], ['"...', '$1"..."'], $message) ?? '';
    }

    /**
     * Drops the user info and the query of URLs, which may carry credentials.
     */
    private static function removeCredentials(string $message): string
    {
        return preg_replace(['~://[^\s"/?]+@~', '~\?[^"]+~'], ['://', ''], $message) ?? '';
    }
}
