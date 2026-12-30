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
 * @author Mathieu Santostefano <msantostefano@proton.me>
 */
class ExceedContextSizeException extends InvalidArgumentException implements ErrorCodeAwareInterface
{
    public function getErrorCode(): string
    {
        return 'context_length_exceeded';
    }
}
