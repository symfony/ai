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

use Symfony\AI\Platform\Exception\ContentFilterException;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Exception\ValidationException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Reads the result of the platform that was asked, and the one of the next platform when that fails.
 *
 * Most platforms send the request without waiting for the response, so a rate limit or a server error
 * only shows up here and not while invoking the platform.
 *
 * @author Andrei Fedoseev <skybleak333@gmail.com>
 *
 * @internal
 */
final class FailoverResultConverter implements ResultConverterInterface
{
    private ?\Throwable $failure = null;

    /**
     * @param \Generator<int, DeferredResult, mixed, void> $attempts  Moves on to the next platform when the failure of the current one is thrown into it
     * @param FailoverRawResult                            $rawResult Kept in line with the platform that was asked
     */
    public function __construct(
        private readonly \Generator $attempts,
        private readonly FailoverRawResult $rawResult,
    ) {
    }

    public function supports(Model $model): bool
    {
        return true;
    }

    public function convert(RawResultInterface $result, array $options = []): ResultInterface
    {
        if (null !== $this->failure) {
            throw $this->failure;
        }

        while (true) {
            $deferredResult = $this->attempts->current();

            try {
                return $deferredResult->getResult();
            } catch (ContentFilterException|MaxOutputTokensException|ValidationException $exception) {
                // The platform did answer, it is up to the caller what to do with that answer
                throw $exception;
            } catch (\Throwable $exception) {
                if ($this->isCanceled()) {
                    throw $exception;
                }

                $this->askNextPlatform($exception);
            }
        }
    }

    public function getTokenUsageExtractor(): ?TokenUsageExtractorInterface
    {
        // The result of the platform already carries its token usage
        return null;
    }

    private function askNextPlatform(\Throwable $exception): void
    {
        try {
            $deferredResult = $this->attempts->throw($exception);
        } catch (\Throwable $failure) {
            throw $this->failure = $failure;
        }

        $this->rawResult->replace($deferredResult->getRawResult());
    }

    private function isCanceled(): bool
    {
        $response = $this->rawResult->getObject();

        return $response instanceof ResponseInterface && true === $response->getInfo('canceled');
    }
}
