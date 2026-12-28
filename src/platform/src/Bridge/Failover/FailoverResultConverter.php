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

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Reads the result of the provider that was asked, and the one of the next provider when that fails.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @internal
 */
final class FailoverResultConverter implements ResultConverterInterface
{
    private ?\Exception $failure = null;

    /**
     * @param \Generator<FailoverAttempt, DeferredResult, mixed, void> $attempts Asks the next provider when the failure of the current one is thrown into it
     */
    public function __construct(
        private readonly \Generator $attempts,
    ) {
    }

    public function supports(Model $model): bool
    {
        return true;
    }

    public function convert(RawResultInterface $result, array $options = []): ResultInterface
    {
        while (null === $this->failure) {
            $deferredResult = $this->attempts->current();

            try {
                return $deferredResult->getResult();
            } catch (\Exception $exception) {
                $this->askNextProvider($deferredResult, $exception);
            }
        }

        throw $this->failure;
    }

    public function getTokenUsageExtractor(): ?TokenUsageExtractorInterface
    {
        // The result of the provider already carries its token usage
        return null;
    }

    private function askNextProvider(DeferredResult $deferredResult, \Exception $exception): void
    {
        $response = $deferredResult->getRawResult()->getObject();

        if ($response instanceof ResponseInterface && true === $response->getInfo('canceled')) {
            $this->failure = $exception;

            return;
        }

        try {
            $this->attempts->throw($exception);
        } catch (\Exception $failure) {
            $this->failure = $failure;
        }
    }
}
