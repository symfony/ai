<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Result\Stream\Delta;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class ThinkingDelta implements DeltaInterface
{
    public function __construct(
        private readonly string $thinking,
        private readonly ?string $type = null,
    ) {
    }

    public function getThinking(): string
    {
        return $this->thinking;
    }

    public function getType(): ?string
    {
        return $this->type;
    }
}
