<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Tests\Double;

use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\UnsupportedFeatureException;
use Symfony\AI\Store\Exception\UnsupportedQueryTypeException;
use Symfony\AI\Store\Query\QueryInterface;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\AI\Store\StoreInterface;

final class TestStore implements StoreInterface
{
    /**
     * @var VectorDocumentInterface[]
     */
    public array $documents = [];

    public int $addCalls = 0;

    /**
     * @var array<string, mixed>
     */
    public array $addOptions = [];

    public function add(VectorDocumentInterface|array $documents, array $options = []): void
    {
        if ($documents instanceof VectorDocumentInterface) {
            $documents = [$documents];
        }

        ++$this->addCalls;
        $this->addOptions = $options;
        $this->documents = array_merge($this->documents, $documents);
    }

    public function remove(string|array $ids, array $options = []): void
    {
        throw new UnsupportedFeatureException('Method not implemented yet.');
    }

    public function clear(array $options = []): void
    {
        $this->documents = [];
    }

    public function find(string $id, array $options = []): ?VectorDocumentInterface
    {
        foreach ($this->documents as $document) {
            if ($id === (string) $document->getId()) {
                return $document;
            }
        }

        return null;
    }

    public function supports(string $queryClass): bool
    {
        return VectorQuery::class === $queryClass;
    }

    public function query(QueryInterface $query, array $options = []): iterable
    {
        if (!$query instanceof VectorQuery) {
            throw new UnsupportedQueryTypeException($query::class, $this);
        }

        return $this->documents;
    }

    public function count(): int
    {
        return \count($this->documents);
    }
}
