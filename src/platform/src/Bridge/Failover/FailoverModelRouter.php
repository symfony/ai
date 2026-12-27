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
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelRouter\RoutingDecision;
use Symfony\AI\Platform\ModelRouterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Routes to every provider supporting the requested model, followed by those supporting its fallback models.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class FailoverModelRouter implements ModelRouterInterface
{
    /**
     * @param array<non-empty-string, list<non-empty-string|Model>> $fallbackModels     The models to try in order when the requested one fails, by the name of the requested model
     * @param RateLimiterFactoryInterface|null                      $rateLimiterFactory Limits the failures of a provider, one that reached the limit is only asked when no other is left
     */
    public function __construct(
        private readonly array $fallbackModels = [],
        private readonly ?RateLimiterFactoryInterface $rateLimiterFactory = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        foreach (array_keys($fallbackModels) as $name) {
            if (str_contains($name, '?')) {
                throw new InvalidArgumentException(\sprintf('The fallback models have to be configured by the name of the requested model without options, "%s" given.', $name));
            }
        }
    }

    public function resolve(string|Model $model, iterable $providers, array|string|object $input, array $options = []): RoutingDecision
    {
        $name = $model instanceof Model ? $model->getName() : $model;
        $providers = iterator_to_array($providers, false);
        $decisions = [];

        foreach ([$model, ...$this->fallbackModels[explode('?', $name, 2)[0]] ?? []] as $candidate) {
            foreach ($providers as $provider) {
                $decisions[] = new RoutingDecision($provider, $candidate);
            }
        }

        return new RoutingDecision(new FailoverProvider($decisions, $this->rateLimiterFactory, $this->logger));
    }
}
