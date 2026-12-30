<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Bridge\Mcp\Exception;

use Symfony\AI\Agent\Exception\RuntimeException as AgentRuntimeException;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
class RuntimeException extends AgentRuntimeException implements ExceptionInterface
{
}
