<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor\Exception;

use Symfony\AI\Platform\Exception\RuntimeException;

/**
 * @author Gumbraise
 */
final class CliNotFoundException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The "cursor-agent" CLI binary was not found. Install the Cursor CLI or provide the path to the binary.');
    }
}
