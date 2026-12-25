<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Distance;

use Symfony\AI\Platform\Vector\VectorInterface;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 */
final class DistanceCalculator
{
    /**
     * @param positive-int $batchSize when set alongside $limit in {@see self::calculate()}, documents are scored in chunks of this size
     */
    public function __construct(
        private readonly DistanceStrategy $strategy = DistanceStrategy::COSINE_DISTANCE,
        private readonly int $batchSize = 100,
    ) {
    }

    /**
     * @param VectorDocumentInterface[] $documents
     * @param ?int                      $limit     If limit is provided, only the top N results will be returned
     *
     * @return VectorDocumentInterface[]
     */
    public function calculate(array $documents, VectorInterface $vector, ?int $limit = null): array
    {
        if (null !== $limit && $this->batchSize <= \count($documents)) {
            return $this->calculateBatched($documents, $vector, $limit);
        }

        return $this->calculateAgainstAll($documents, $vector, $limit);
    }

    /**
     * @param VectorDocumentInterface[] $documents
     *
     * @return VectorDocumentInterface[]
     */
    private function calculateAgainstAll(array $documents, VectorInterface $vector, ?int $limit): array
    {
        $strategy = $this->resolveStrategy();

        $currentEmbeddings = array_map(
            static fn (VectorDocumentInterface $vectorDocument): array => [
                'distance' => $strategy($vectorDocument, $vector),
                'document' => $vectorDocument,
            ],
            $documents,
        );

        usort(
            $currentEmbeddings,
            static fn (array $embedding, array $nextEmbedding): int => $embedding['distance'] <=> $nextEmbedding['distance'],
        );

        if (null !== $limit && $limit < \count($currentEmbeddings)) {
            $currentEmbeddings = \array_slice($currentEmbeddings, 0, $limit);
        }

        return array_map(
            static fn (array $embedding): VectorDocumentInterface => $embedding['document']->withScore($embedding['distance']),
            $currentEmbeddings,
        );
    }

    /**
     * Processes documents in chunks of {@see self::$batchSize}, keeping only the top $limit candidates after each chunk.
     *
     * @param VectorDocumentInterface[] $documents
     * @param positive-int              $limit
     *
     * @return VectorDocumentInterface[]
     */
    private function calculateBatched(array $documents, VectorInterface $vector, int $limit): array
    {
        $strategy = $this->resolveStrategy();

        /** @var array<int, array{distance: float, document: VectorDocumentInterface}> $candidates */
        $candidates = [];

        foreach (array_chunk($documents, $this->batchSize) as $batch) {
            $batchResults = array_map(
                static fn (VectorDocumentInterface $vectorDocument): array => [
                    'distance' => $strategy($vectorDocument, $vector),
                    'document' => $vectorDocument,
                ],
                $batch,
            );

            $candidates = [
                ...$candidates,
                ...$batchResults,
            ];

            usort(
                $candidates,
                static fn (array $a, array $b): int => $a['distance'] <=> $b['distance'],
            );

            if (\count($candidates) > $limit) {
                $candidates = \array_slice($candidates, 0, $limit);
            }
        }

        return array_map(
            static fn (array $embedding): VectorDocumentInterface => $embedding['document']->withScore($embedding['distance']),
            $candidates,
        );
    }

    /**
     * @return \Closure(VectorDocumentInterface, VectorInterface): float
     */
    private function resolveStrategy(): \Closure
    {
        return match ($this->strategy) {
            DistanceStrategy::COSINE_DISTANCE => $this->cosineDistance(...),
            DistanceStrategy::ANGULAR_DISTANCE => $this->angularDistance(...),
            DistanceStrategy::EUCLIDEAN_DISTANCE => $this->euclideanDistance(...),
            DistanceStrategy::MANHATTAN_DISTANCE => $this->manhattanDistance(...),
            DistanceStrategy::CHEBYSHEV_DISTANCE => $this->chebyshevDistance(...),
        };
    }

    private function cosineDistance(VectorDocumentInterface $embedding, VectorInterface $against): float
    {
        return 1 - $this->cosineSimilarity($embedding, $against);
    }

    private function cosineSimilarity(VectorDocumentInterface $embedding, VectorInterface $against): float
    {
        $currentEmbeddingVectors = $embedding->getVector()->getData();

        $dotProduct = array_sum(array: array_map(
            static fn (float $a, float $b): float => $a * $b,
            $currentEmbeddingVectors,
            $against->getData(),
        ));

        $currentEmbeddingLength = sqrt(array_sum(array_map(
            static fn (float $value): float => $value ** 2,
            $currentEmbeddingVectors,
        )));

        $againstLength = sqrt(array_sum(array_map(
            static fn (float $value): float => $value ** 2,
            $against->getData(),
        )));

        return fdiv($dotProduct, $currentEmbeddingLength * $againstLength);
    }

    private function angularDistance(VectorDocumentInterface $embedding, VectorInterface $against): float
    {
        $cosineSimilarity = $this->cosineSimilarity($embedding, $against);
        if (is_finite($cosineSimilarity)) {
            $cosineSimilarity = max(-1.0, min(1.0, $cosineSimilarity));
        }

        return fdiv(acos($cosineSimilarity), \M_PI);
    }

    private function euclideanDistance(VectorDocumentInterface $embedding, VectorInterface $against): float
    {
        return sqrt(array_sum(array_map(
            static fn (float $a, float $b): float => ($a - $b) ** 2,
            $embedding->getVector()->getData(),
            $against->getData(),
        )));
    }

    private function manhattanDistance(VectorDocumentInterface $embedding, VectorInterface $against): float
    {
        return array_sum(array_map(
            static fn (float $a, float $b): float => abs($a - $b),
            $embedding->getVector()->getData(),
            $against->getData(),
        ));
    }

    private function chebyshevDistance(VectorDocumentInterface $embedding, VectorInterface $against): float
    {
        $embeddingData = $embedding->getVector()->getData();
        $againstData = $against->getData();

        if (\count($embeddingData) !== \count($againstData)) {
            throw new InvalidArgumentException('Vectors must have the same number of dimensions.');
        }

        $distance = 0.0;
        foreach ($embeddingData as $i => $value) {
            $distance = max($distance, abs($value - $againstData[$i]));
        }

        return $distance;
    }
}
