<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Exception;

use Symfony\AI\Platform\Exception\ErrorCodeAwareInterface;

/**
 * Thrown when an execution ends without producing a result.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class MissingResultException extends RuntimeException implements ErrorCodeAwareInterface
{
    public function __construct(string $message = 'The agent execution finished without producing a result.')
    {
        parent::__construct($message);
    }

    public function getErrorCode(): string
    {
        return 'finished_without_result';
    }
}
