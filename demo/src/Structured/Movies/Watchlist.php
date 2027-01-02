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

use Psr\Cache\CacheItemPoolInterface;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\TimeBasedUidInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The movies the user wants to watch, kept per conversation. The agent needs an approval to add one, see "require_approval".
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class Watchlist implements ResetInterface
{
    private (AbstractUid&TimeBasedUidInterface)|null $conversation = null;

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly MovieRepository $movies,
    ) {
    }

    /**
     * Lets the tool add to the watchlist of this conversation, until the worker resets the service.
     */
    public function open(AbstractUid&TimeBasedUidInterface $conversation): void
    {
        $this->conversation = $conversation;
    }

    /**
     * @param int $id the "id" of the movie, as the search tools returned it
     */
    #[AsTool('add_to_watchlist', 'Add a movie to the watchlist of the user by its "id". The user approves every addition.', effects: Effect::Idempotent)]
    public function add(int $id): string
    {
        $movie = $this->movies->find($id);
        if (null === $movie) {
            return \sprintf('There is no movie with the id %d.', $id);
        }

        if (null === $this->conversation) {
            return 'The watchlist is not available.';
        }

        $item = $this->cache->getItem($this->key($this->conversation));
        $ids = $item->isHit() ? $item->get() : [];
        $ids[] = $id;

        $this->cache->save($item->set(array_values(array_unique($ids)))->expiresAfter(3600));

        return \sprintf('Added "%s" to the watchlist.', $movie->title);
    }

    /**
     * @return list<Movie>
     */
    public function getMovies(AbstractUid&TimeBasedUidInterface $conversation): array
    {
        $item = $this->cache->getItem($this->key($conversation));

        return array_values(array_filter(\array_map($this->movies->find(...), $item->isHit() ? $item->get() : [])));
    }

    public function reset(): void
    {
        $this->conversation = null;
    }

    private function key(AbstractUid&TimeBasedUidInterface $conversation): string
    {
        return 'movies-watchlist-'.$conversation->toRfc4122();
    }
}
