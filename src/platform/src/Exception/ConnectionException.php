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
 * Thrown when a provider API cannot be reached due to a network or transport failure.
 *
 * @author Mohannad Elemary <20709195+MohannadElemary@users.noreply.github.com>
 */
class ConnectionException extends RuntimeException implements RetryableExceptionInterface
{
}
