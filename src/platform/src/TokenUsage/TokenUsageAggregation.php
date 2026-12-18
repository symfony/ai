<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\TokenUsage;

use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Metadata\MergeableMetadataInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class TokenUsageAggregation implements TokenUsageInterface, MergeableMetadataInterface
{
    /**
     * @param TokenUsageInterface[] $tokenUsages
     */
    public function __construct(
        private array $tokenUsages = [],
    ) {
    }

    public function add(TokenUsageInterface $tokenUsage): void
    {
        $this->tokenUsages[] = $tokenUsage;
    }

    /**
     * The individual usages this aggregation sums up, in the order they were reported.
     *
     * @return TokenUsageInterface[]
     */
    public function getTokenUsages(): array
    {
        return $this->tokenUsages;
    }

    public function merge(MergeableMetadataInterface $metadata): self
    {
        if (!$metadata instanceof TokenUsageInterface) {
            throw new InvalidArgumentException(\sprintf('Cannot merge "%s" with "%s".', self::class, $metadata::class));
        }

        return new self([...$this->tokenUsages, $metadata]);
    }

    public function count(): int
    {
        $total = 0;
        foreach ($this->tokenUsages as $usage) {
            ++$total;
            if ($usage instanceof self) {
                $total += $usage->count() - 1;
            }
        }

        return $total;
    }

    public function getPromptTokens(): ?int
    {
        return $this->sum(static fn (TokenUsageInterface $usage) => $usage->getPromptTokens());
    }

    public function getCompletionTokens(): ?int
    {
        return $this->sum(static fn (TokenUsageInterface $usage) => $usage->getCompletionTokens());
    }

    public function getThinkingTokens(): ?int
    {
        return $this->sum(static fn (TokenUsageInterface $usage) => $usage->getThinkingTokens());
    }

    public function getToolTokens(): ?int
    {
        return $this->sum(static fn (TokenUsageInterface $usage) => $usage->getToolTokens());
    }

    public function getCachedTokens(): ?int
    {
        return $this->sum(static fn (TokenUsageInterface $usage) => $usage->getCachedTokens());
    }

    public function getCacheCreationTokens(): ?int
    {
        return $this->sum(static fn (TokenUsageInterface $usage) => $usage->getCacheCreationTokens());
    }

    public function getCacheReadTokens(): ?int
    {
        return $this->sum(static fn (TokenUsageInterface $usage) => $usage->getCacheReadTokens());
    }

    public function getRemainingTokens(): ?int
    {
        return $this->min(static fn (TokenUsageInterface $usage) => $usage->getRemainingTokens());
    }

    public function getRemainingTokensMinute(): ?int
    {
        return $this->min(static fn (TokenUsageInterface $usage) => $usage->getRemainingTokensMinute());
    }

    public function getRemainingTokensMonth(): ?int
    {
        return $this->min(static fn (TokenUsageInterface $usage) => $usage->getRemainingTokensMonth());
    }

    public function getTotalTokens(): ?int
    {
        return $this->sum(static fn (TokenUsageInterface $usage) => $usage->getTotalTokens());
    }

    /**
     * The model shared by every usage in this aggregation, or null when they disagree - a run that
     * mixes a chat model with an embeddings one has no single model, and no single price either.
     *
     * Iterate {@see self::getTokenUsages()} to price such a run per call.
     */
    public function getModel(): ?string
    {
        $models = array_unique(array_filter(array_map(
            static fn (TokenUsageInterface $usage) => $usage->getModel(),
            $this->tokenUsages,
        ), static fn (?string $model) => null !== $model));

        if (1 !== \count($models)) {
            return null;
        }

        return reset($models);
    }

    private function sum(\Closure $mapFunction): ?int
    {
        $array = $this->reportedValues($mapFunction);

        if ([] === $array) {
            return null;
        }

        return array_sum($array);
    }

    private function min(\Closure $mapFunction): ?int
    {
        $array = $this->reportedValues($mapFunction);

        if ([] === $array) {
            return null;
        }

        return min($array);
    }

    /**
     * @return int[]
     */
    private function reportedValues(\Closure $mapFunction): array
    {
        return array_filter(
            array_map($mapFunction, $this->tokenUsages),
            static fn (?int $value): bool => null !== $value,
        );
    }
}
