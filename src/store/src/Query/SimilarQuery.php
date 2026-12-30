<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Store\Query;

/**
 * Searches for the documents nearest to a document of the store, leaving that document out.
 *
 * The options are the ones of a vector query, and the "limit" option does not count the document itself.
 * Without it, the default limit of the store applies, and the document may count in it.
 * There are no similar documents to a document that the store does not have, or has without a vector.
 *
 * @author Grégoire Pineau <lyrixx@lyrixx.info>
 */
final class SimilarQuery implements QueryInterface
{
    public function __construct(
        private readonly string $id,
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }
}
