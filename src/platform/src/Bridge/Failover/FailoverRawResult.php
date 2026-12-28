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

use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\RawResultInterface;

/**
 * The raw result of the provider that was asked last.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @internal
 */
final class FailoverRawResult implements RawResultInterface
{
    /**
     * @param \Generator<FailoverAttempt, DeferredResult, mixed, void> $attempts
     * @param \ArrayObject<int, FailoverAttempt>                       $failedAttempts
     */
    public function __construct(
        private readonly \Generator $attempts,
        private RawResultInterface $rawResult,
        private readonly \ArrayObject $failedAttempts,
    ) {
    }

    /**
     * @return list<FailoverAttempt> The failed attempts, and the one that answered as last
     */
    public function getAttempts(): array
    {
        $attempts = array_values($this->failedAttempts->getArrayCopy());

        if ($this->attempts->valid()) {
            $attempts[] = $this->attempts->key();
        }

        return $attempts;
    }

    public function getData(): array
    {
        return $this->current()->getData();
    }

    public function getDataStream(): iterable
    {
        return $this->current()->getDataStream();
    }

    public function getObject(): object
    {
        return $this->current()->getObject();
    }

    private function current(): RawResultInterface
    {
        // Null once all attempts failed, and while the next provider is being asked
        $deferredResult = $this->attempts->current();

        if (null !== $deferredResult) {
            $this->rawResult = $deferredResult->getRawResult();
        }

        return $this->rawResult;
    }
}
