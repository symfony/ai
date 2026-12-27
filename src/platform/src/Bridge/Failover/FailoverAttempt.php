<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Failover;

/**
 * A provider that was asked during a failover, with the failure unless it answered.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @internal
 */
final class FailoverAttempt
{
    public function __construct(
        private readonly string $provider,
        private readonly string $model,
        private readonly ?\Exception $failure = null,
    ) {
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getFailure(): ?\Exception
    {
        return $this->failure;
    }
}
