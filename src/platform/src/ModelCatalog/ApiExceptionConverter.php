<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\ModelCatalog;

use Symfony\AI\Platform\Exception\ExceptionInterface;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Exception\TransportException;
use Symfony\AI\Platform\Result\HttpStatusErrorHandlingTrait;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Converts what the HTTP client throws while a model catalog calls an API into an exception of the platform.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ApiExceptionConverter
{
    use HttpStatusErrorHandlingTrait;

    /**
     * @param string $provider The name of the provider for the message, e.g. "Ollama"
     */
    public function convert(HttpClientExceptionInterface $exception, string $provider): ExceptionInterface
    {
        // the HTTP client marks an invalid request as transport error, but sending it again never helps
        if ($exception instanceof \InvalidArgumentException) {
            return new InvalidArgumentException(\sprintf('Cannot send the request to the %s API: "%s".', $provider, $exception->getMessage()), previous: $exception);
        }

        if ($exception instanceof TransportExceptionInterface) {
            return new TransportException(\sprintf('Cannot connect to the %s API: "%s".', $provider, $exception->getMessage()), previous: $exception);
        }

        if (!$exception instanceof HttpExceptionInterface) {
            return new RuntimeException(\sprintf('The %s API returned a malformed response.', $provider), previous: $exception);
        }

        $response = $exception->getResponse();

        try {
            $statusCode = $response->getStatusCode();
            $message = \sprintf('Cannot retrieve models from the %s API: %s', $provider, $this->buildHttpErrorMessage($response));

            if (429 === $statusCode) {
                return new RateLimitExceededException($this->extractRetryAfter($response), $message, $exception);
            }
        } catch (TransportExceptionInterface $transportException) {
            return $this->convert($transportException, $provider);
        }

        if ($statusCode >= 500) {
            return new ServerException($statusCode, $message, $exception);
        }

        // a 404 is a wrong endpoint here, a ModelNotFoundException would make CompositeModelCatalog skip it
        return new RuntimeException($message, previous: $exception);
    }
}
