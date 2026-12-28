<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store;

use Symfony\AI\Platform\Vector\NullVector;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Query\SimilarQuery;
use Symfony\AI\Store\Query\VectorQuery;

/**
 * Answers a SimilarQuery with a vector query on the vector of the document returned by StoreInterface::find().
 *
 * @template T of VectorDocumentInterface = VectorDocumentInterface
 *
 * @author Grégoire Pineau <lyrixx@lyrixx.info>
 */
trait SimilarQueryTrait
{
    /**
     * @param array<string, mixed> $options
     *
     * @return list<T>
     */
    private function querySimilar(SimilarQuery $query, array $options): array
    {
        $document = $this->find($query->getId(), $options);

        if (null === $document || $document->getVector() instanceof NullVector) {
            return [];
        }

        $limit = $options['limit'] ?? null;
        if (null === $limit) {
            return $this->queryNeighbors($document, $options)[0];
        }

        // the document is its own nearest neighbor, so one more is fetched to make up for leaving it out
        $options['limit'] = $limit + 1;
        [$neighbors, $fetched] = $this->queryNeighbors($document, $options);

        // a store that keeps the document several times returns each of them, so more are fetched to get past them
        while (\count($neighbors) < $limit && $fetched >= $options['limit']) {
            $options['limit'] *= 2;
            [$neighbors, $fetched] = $this->queryNeighbors($document, $options);
        }

        return \array_slice($neighbors, 0, $limit);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{list<T>, int} the neighbors without the document itself, and the number of fetched documents
     */
    private function queryNeighbors(VectorDocumentInterface $document, array $options): array
    {
        $neighbors = [];
        $fetched = 0;
        foreach ($this->query(new VectorQuery($document->getVector()), $options) as $neighbor) {
            ++$fetched;

            if ((string) $neighbor->getId() !== (string) $document->getId()) {
                $neighbors[] = $neighbor;
            }
        }

        return [$neighbors, $fetched];
    }
}
