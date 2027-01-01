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

use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Injects a fresh source collection for every tool call.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class SourceCollectionResolver implements ToolArgumentResolverInterface
{
    public function supports(\ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof \ReflectionNamedType && SourceCollection::class === $type->getName();
    }

    public function isProvidedByModel(): bool
    {
        return false;
    }

    public function resolve(\ReflectionParameter $parameter, ToolCall $toolCall): iterable
    {
        yield new SourceCollection();
    }
}
