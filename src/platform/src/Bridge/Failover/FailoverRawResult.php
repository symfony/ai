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

use Symfony\AI\Platform\Result\RawResultInterface;

/**
 * The raw result of the platform that was asked last.
 *
 * @author Andrei Fedoseev <skybleak333@gmail.com>
 *
 * @internal
 */
final class FailoverRawResult implements RawResultInterface
{
    public function __construct(
        private RawResultInterface $rawResult,
    ) {
    }

    public function replace(RawResultInterface $rawResult): void
    {
        $this->rawResult = $rawResult;
    }

    public function getData(): array
    {
        return $this->rawResult->getData();
    }

    public function getDataStream(): iterable
    {
        return $this->rawResult->getDataStream();
    }

    public function getObject(): object
    {
        return $this->rawResult->getObject();
    }
}
