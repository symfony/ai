<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Document;

use Symfony\AI\Platform\Exception\ExceptionInterface as PlatformExceptionInterface;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Exception\RuntimeException;

/**
 * Interface for vectorizing strings and documents into Vectors and VectorDocuments.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
interface VectorizerInterface
{
    /**
     * Vectorizes strings or documents into Vectors or VectorDocuments.
     *
     * @param string|\Stringable|DocumentInterface|array<string|\Stringable>|array<DocumentInterface> $values  The values to vectorize
     * @param array<string, mixed>                                                                    $options Options to pass to the underlying platform
     *
     * @return Vector|VectorDocumentInterface|array<Vector>|array<VectorDocumentInterface>
     *
     * @phpstan-return (
     *     $values is string|\Stringable ? Vector : (
     *         $values is DocumentInterface ? VectorDocumentInterface : (
     *             $values is array<string|\Stringable> ? array<Vector> : array<VectorDocumentInterface>
     *         )
     *     )
     * )
     *
     * @throws RuntimeException           when the values are of different types or the model returns no vector
     * @throws PlatformExceptionInterface when the call of the model fails
     */
    public function vectorize(string|\Stringable|DocumentInterface|array $values, array $options = []): Vector|VectorDocumentInterface|array;
}
