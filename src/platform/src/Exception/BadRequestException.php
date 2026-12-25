<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Exception;

/**
 * @author Oscar Esteve <oscarsdt@gmail.com>
 */
class BadRequestException extends RuntimeException implements ErrorCodeAwareInterface
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        private readonly ?string $providerCode = null,
        private readonly ?string $errorType = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * The machine-readable code the provider sent with the error, e.g. "tool_use_failed" on Groq.
     */
    public function getProviderCode(): ?string
    {
        return $this->providerCode;
    }

    /**
     * The error type the provider sent with the error, e.g. "invalid_request_error".
     */
    public function getErrorType(): ?string
    {
        return $this->errorType;
    }

    public function getErrorCode(): string
    {
        return 'bad_request';
    }

    public function isRetryable(): bool
    {
        return false;
    }
}
