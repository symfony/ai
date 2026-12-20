<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\AiBundle\Tests\Fixture\Tool;

use Symfony\Component\VarExporter\LazyObjectInterface;

final class LazyToolProxy implements LazyToolInterface, LazyObjectInterface
{
    public function __construct(
        private readonly LazyToolInterface $realInstance,
    ) {
    }

    public function __invoke(): string
    {
        return ($this->realInstance)();
    }

    public function isLazyObjectInitialized(bool $partial = false): bool
    {
        return true;
    }

    public function initializeLazyObject(): LazyToolInterface
    {
        return $this->realInstance;
    }

    public function resetLazyObject(): bool
    {
        return false;
    }
}
