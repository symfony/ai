<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Structured\Movies;

use App\Structured\Movies\Data\MovieSuggestion;
use Twig\Attribute\AsTwigFunction;

/**
 * Resolves the movies the agent suggested to the movies of the collection, ready to render as cards.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class Suggestions
{
    public function __construct(
        private readonly MovieRepository $movies,
    ) {
    }

    /**
     * Skips suggestions still being streamed, their id is only complete once the reason follows.
     *
     * @param iterable<MovieSuggestion> $suggestions
     *
     * @return list<array{movie: Movie, reason: string}>
     */
    #[AsTwigFunction('movie_suggestions')]
    public function resolve(iterable $suggestions): array
    {
        $resolved = [];
        foreach ($suggestions as $suggestion) {
            if (!isset($suggestion->id, $suggestion->reason) || !ctype_digit($suggestion->id)) {
                continue;
            }

            $movie = $this->movies->find((int) $suggestion->id);
            if (null !== $movie) {
                $resolved[] = ['movie' => $movie, 'reason' => $suggestion->reason];
            }
        }

        return $resolved;
    }

    /**
     * Resolves the movie of a tool call, e.g. the one the agent wants to add to the watchlist.
     */
    #[AsTwigFunction('movie')]
    public function find(int|string $id): ?Movie
    {
        return $this->movies->find((int) $id);
    }
}
