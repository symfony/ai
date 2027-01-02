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

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\ContentFilterException;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Exception\RetryableExceptionInterface;
use Symfony\AI\Platform\Exception\ValidationException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\CompositeModelCatalog;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\ModelRouter\RoutingDecision;
use Symfony\AI\Platform\ProviderInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Asks the providers of the given decisions in order, until one of them answers.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class FailoverProvider implements ProviderInterface
{
    /**
     * @var list<ProviderInterface>
     */
    private readonly array $providers;

    /**
     * @var \WeakMap<ProviderInterface, LimiterInterface>
     */
    private readonly \WeakMap $limiters;

    /**
     * @param list<RoutingDecision>            $decisions          The providers to ask, each with the model and options to use instead of the requested ones
     * @param RateLimiterFactoryInterface|null $rateLimiterFactory Limits the failures of a provider, one that reached the limit is only asked when no other is left
     */
    public function __construct(
        private readonly array $decisions,
        ?RateLimiterFactoryInterface $rateLimiterFactory = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        $providers = [];
        $numbers = [];
        $this->limiters = new \WeakMap();

        foreach ($decisions as $decision) {
            $provider = $decision->getProvider();

            if (\in_array($provider, $providers, true)) {
                continue;
            }

            if (null !== $rateLimiterFactory) {
                // The number tells apart providers of the same name
                $number = $numbers[$provider->getName()] = ($numbers[$provider->getName()] ?? -1) + 1;
                $this->limiters[$provider] = $rateLimiterFactory->create($provider->getName().'.'.$number);
            }

            $providers[] = $provider;
        }

        $this->providers = $providers;
    }

    public function getName(): string
    {
        return 'failover';
    }

    public function supports(string|Model $model): bool
    {
        return $this->getCandidates($model, new \ArrayObject())->valid();
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        $failedAttempts = new \ArrayObject();
        $attempts = $this->attempt($model, $input, $options, $failedAttempts);

        return new DeferredResult(
            new FailoverResultConverter($attempts),
            new FailoverRawResult($attempts, $attempts->current()->getRawResult(), $failedAttempts),
            $options,
        );
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return new CompositeModelCatalog(\array_map(
            static fn (ProviderInterface $provider): ModelCatalogInterface => $provider->getModelCatalog(),
            $this->providers,
        ));
    }

    /**
     * Yields the result of the first provider that accepts the invocation. Throwing the failure of
     * reading it into the generator goes on with the next provider.
     *
     * @param array<mixed>|string|object         $input
     * @param array<string, mixed>               $options
     * @param \ArrayObject<int, FailoverAttempt> $failedAttempts
     *
     * @return \Generator<FailoverAttempt, DeferredResult, mixed, void>
     */
    private function attempt(string|Model $model, array|string|object $input, array $options, \ArrayObject $failedAttempts): \Generator
    {
        $failure = null;

        $candidates = $this->getCandidates($model, $failedAttempts);

        foreach ($candidates as $candidate) {
            try {
                yield $this->createAttempt($candidate, $model) => $candidate->getProvider()->invoke($candidate->getModel() ?? $model, $input, $candidate->getOptions() ?? $options);

                return;
            } catch (ContentFilterException|MaxOutputTokensException|ValidationException $exception) {
                // The model did answer, it is up to the caller what to do with that answer
                $failedAttempts[] = $this->createAttempt($candidate, $model, $exception);

                throw $exception;
            } catch (\Exception $failure) {
                $failedAttempts[] = $attempt = $this->createAttempt($candidate, $model, $failure);
                $this->logFailure($attempt, $failure);

                if ($this->isUnavailable($failure)) {
                    $this->countFailure($candidate->getProvider());
                }
            }
        }

        throw $failure ?? new ModelNotFoundException(\sprintf('No provider found for model "%s" or its fallback models.', $model instanceof Model ? $model->getName() : $model), previous: $candidates->getReturn());
    }

    /**
     * @param \ArrayObject<int, FailoverAttempt> $failedAttempts
     *
     * @return \Generator<int, RoutingDecision, mixed, \Exception|null> Returns the last failure of a catalog
     */
    private function getCandidates(string|Model $model, \ArrayObject $failedAttempts): \Generator
    {
        $candidates = $this->decisions;
        $skipped = [];
        $failure = null;

        while ([] !== $candidates || [] !== $skipped) {
            $isLastResort = [] === $candidates;
            $candidate = $isLastResort ? array_shift($skipped) : array_shift($candidates);

            if (!$isLastResort && $this->isLimitReached($candidate->getProvider())) {
                $skipped[] = $candidate;

                continue;
            }

            try {
                if (!$candidate->getProvider()->supports($candidate->getModel() ?? $model)) {
                    continue;
                }
            } catch (\Exception $failure) {
                // Catalogs asking an API fail when the provider is down
                $failedAttempts[] = $attempt = $this->createAttempt($candidate, $model, $failure);
                $this->logFailure($attempt, $failure);
                $this->countFailure($candidate->getProvider());

                continue;
            }

            yield $candidate;
        }

        return $failure;
    }

    private function isLimitReached(ProviderInterface $provider): bool
    {
        return isset($this->limiters[$provider]) && 0 === $this->limiters[$provider]->consume(0)->getRemainingTokens();
    }

    private function createAttempt(RoutingDecision $decision, string|Model $requestedModel, ?\Exception $failure = null): FailoverAttempt
    {
        $model = $decision->getModel() ?? $requestedModel;

        return new FailoverAttempt($decision->getProvider()->getName(), $model instanceof Model ? $model->getName() : $model, $failure);
    }

    private function logFailure(FailoverAttempt $attempt, \Exception $exception): void
    {
        $this->logger->warning('The provider "{provider}" failed for the model "{model}": {message}', [
            'provider' => $attempt->getProvider(),
            'model' => $attempt->getModel(),
            'message' => $exception->getMessage(),
            'exception' => $exception,
        ]);
    }

    /**
     * Other failures are caused by the request or the model, the provider works for others.
     */
    private function isUnavailable(\Exception $exception): bool
    {
        return $exception instanceof RetryableExceptionInterface
            || $exception instanceof AuthenticationException
            || $exception instanceof TransportExceptionInterface
            || $exception instanceof ServerExceptionInterface;
    }

    private function countFailure(ProviderInterface $provider): void
    {
        if (isset($this->limiters[$provider])) {
            $this->limiters[$provider]->consume();
        }
    }
}
