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
 * Injects the current tool call.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ToolCallResolver implements ToolArgumentResolverInterface
{
    public function supports(\ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof \ReflectionNamedType && ToolCall::class === $type->getName();
    }

    public function isProvidedByModel(): bool
    {
        return false;
    }

    public function resolve(\ReflectionParameter $parameter, ToolCall $toolCall): iterable
    {
        yield $toolCall;
    }
}
