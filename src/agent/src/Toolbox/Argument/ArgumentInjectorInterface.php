<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Toolbox\Argument;

use Symfony\AI\Platform\Result\ToolCall;

/**
 * Supplies the value of a tool parameter the model must not see.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @internal
 */
interface ArgumentInjectorInterface
{
    public function supports(\ReflectionParameter $parameter): bool;

    public function inject(ToolCall $toolCall): mixed;
}
