<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Result;

use Symfony\AI\Platform\Exception\ExceptionInterface;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\TransportException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Converts what the HTTP client throws while requesting or reading a response into an exception of the platform.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class HttpExceptionConverter
{
    use HttpStatusErrorHandlingTrait;

    public function convert(HttpClientExceptionInterface|\JsonException $exception): ExceptionInterface
    {
        // the HTTP client marks an invalid request as transport error, but sending it again never helps
        if ($exception instanceof \InvalidArgumentException) {
            return new InvalidArgumentException($this->removeCredentials($exception->getMessage()), previous: $exception);
        }

        if ($exception instanceof TransportExceptionInterface) {
            return new TransportException($this->removeCredentials($exception->getMessage()), previous: $exception);
        }

        if (!$exception instanceof HttpExceptionInterface) {
            // the message of the HTTP client contains the URL, which can include the API key
            $reason = $exception instanceof HttpClientExceptionInterface ? '.' : \sprintf(': "%s".', $exception->getMessage());

            return new RuntimeException('The response of the provider could not be decoded'.$reason, previous: $exception);
        }

        try {
            $this->throwOnHttpError($exception->getResponse(), $exception);

            return new RuntimeException($this->buildHttpErrorMessage($exception->getResponse()), previous: $exception);
        } catch (TransportExceptionInterface $transportException) {
            return new TransportException($this->removeCredentials($transportException->getMessage()), previous: $transportException);
        } catch (ExceptionInterface $platformException) {
            return $platformException;
        }
    }

    /**
     * Drops the query and the user info of the URLs in a message, e.g. the signature of a download URL.
     */
    private function removeCredentials(string $message): string
    {
        return (string) preg_replace('~(?<=//)[^\s"/?#@]+@|[?#][^\s"?#]*=[^\s")]*~', '', $message);
    }
}
