<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Structured\Movies;

use App\DataFixtures\MovieFixtures;
use App\Structured\Movies\MovieRepository;
use App\Structured\Movies\Watchlist;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Uid\UuidV7;

final class WatchlistTest extends TestCase
{
    private Watchlist $watchlist;

    protected function setUp(): void
    {
        $inception = MovieFixtures::fromFile(__DIR__.'/../../../../fixtures/movies/inception.md');
        $movies = $this->createStub(MovieRepository::class);
        $movies->method('find')->willReturnCallback(static fn (mixed $id): ?object => 1 === $id ? $inception : null);

        $this->watchlist = new Watchlist(new ArrayAdapter(), $movies);
    }

    public function testMovieIsAddedToTheWatchlistOfTheConversation()
    {
        $conversation = new UuidV7();
        $this->watchlist->open($conversation);

        $this->assertSame('Added "Inception" to the watchlist.', $this->watchlist->add(1));
        // adding it again keeps it once
        $this->watchlist->add(1);

        $this->assertSame(['Inception'], \array_map(static fn (object $movie): string => $movie->title, $this->watchlist->getMovies($conversation)));
        $this->assertSame([], $this->watchlist->getMovies(new UuidV7()));
    }

    public function testUnknownMovieIsNotAdded()
    {
        $conversation = new UuidV7();
        $this->watchlist->open($conversation);

        $this->assertSame('There is no movie with the id 2.', $this->watchlist->add(2));
        $this->assertSame([], $this->watchlist->getMovies($conversation));
    }

    public function testResetClosesTheWatchlist()
    {
        $this->watchlist->open(new UuidV7());
        $this->watchlist->reset();

        $this->assertSame('The watchlist is not available.', $this->watchlist->add(1));
    }
}
