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

class InvalidRequestException extends InvalidArgumentException implements ErrorCodeAwareInterface
{
    public function getErrorCode(): string
    {
        return 'bad_request';
    }
}
