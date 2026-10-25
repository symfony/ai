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

use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\AI\Store\Exception\UnsupportedFeatureException;
use Symfony\AI\Store\Exception\UnsupportedQueryTypeException;
use Symfony\AI\Store\Query\QueryInterface;

/**
 * Every store accepts {@see StoreOptions::HTTP_OPTIONS} in add(), remove(), clear(), find() and query().
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
interface StoreInterface extends \Countable
{
    /**
     * Adds documents to the store, so they can be queried afterwards.
     *
     * @param VectorDocumentInterface|VectorDocumentInterface[] $documents
     * @param array<string, mixed>                              $options
     *
     * @throws InvalidArgumentException if an option is not supported
     */
    public function add(VectorDocumentInterface|array $documents, array $options = []): void;

    /**
     * Removes the documents with the given ids from the store.
     *
     * @param string|array<string> $ids
     * @param array<string, mixed> $options
     *
     * @throws InvalidArgumentException    if an option is not supported
     * @throws UnsupportedFeatureException if the store cannot remove documents
     */
    public function remove(string|array $ids, array $options = []): void;

    /**
     * Removes all documents from the store, but keeps the store usable.
     *
     * @param array<string, mixed> $options
     *
     * @throws InvalidArgumentException if an option is not supported
     */
    public function clear(array $options = []): void;

    /**
     * Returns the document with the given id, with its vector, or null when the store has none.
     *
     * @param array<string, mixed> $options
     */
    public function find(string $id, array $options = []): ?VectorDocumentInterface;

    /**
     * Returns the documents of the store matching the given query.
     *
     * The "limit" option caps the number of returned documents.
     *
     * @param array<string, mixed> $options
     *
     * @return iterable<VectorDocumentInterface>
     *
     * @throws UnsupportedQueryTypeException if query type not supported
     */
    public function query(QueryInterface $query, array $options = []): iterable;

    /**
     * Tells whether the store supports the given query type.
     *
     * @param class-string<QueryInterface> $queryClass The query class to check
     */
    public function supports(string $queryClass): bool;
}
