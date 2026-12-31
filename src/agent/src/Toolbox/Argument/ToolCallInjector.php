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
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @internal
 */
final class ToolCallInjector implements ArgumentInjectorInterface
{
    public function supports(\ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof \ReflectionNamedType && ToolCall::class === $type->getName();
    }

    public function inject(ToolCall $toolCall): ToolCall
    {
        return $toolCall;
    }
}
