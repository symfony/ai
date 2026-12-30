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
 * Thrown when a provider cannot be reached, does not answer in time or the connection is lost.
 *
 * @author Mohannad Elemary <20709195+MohannadElemary@users.noreply.github.com>
 */
class TransportException extends RuntimeException implements RetryableExceptionInterface, ErrorCodeAwareInterface
{
    public function getErrorCode(): string
    {
        return 'transport_error';
    }
}
