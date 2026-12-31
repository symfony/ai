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

use Symfony\AI\Agent\Toolbox\Exception\InvalidToolCallArgumentsException;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Resolves the value of a single tool parameter.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
interface ToolArgumentResolverInterface
{
    public function supports(\ReflectionParameter $parameter): bool;

    /**
     * Whether the value comes from the arguments of the tool call; if not, the parameter is hidden from the model.
     */
    public function isProvidedByModel(): bool;

    /**
     * @return iterable<mixed> The value as only item, or nothing to use the default of the parameter
     *
     * @throws InvalidToolCallArgumentsException When the arguments of the tool call don't fit the parameter
     */
    public function resolve(\ReflectionParameter $parameter, ToolCall $toolCall): iterable;
}
