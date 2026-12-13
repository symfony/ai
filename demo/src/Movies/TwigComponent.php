<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Movies;

use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent('movies')]
final class TwigComponent
{
    use DefaultActionTrait;

    #[LiveProp(writable: true)]
    public ?string $message = null;

    /**
     * Slug of the movie whose details are shown in the modal, null when the modal is closed.
     */
    #[LiveProp]
    public ?string $detailSlug = null;

    public function __construct(
        private readonly Chat $chat,
        private readonly MovieRepository $movies,
        private readonly Suggestions $suggestions,
    ) {
    }

    /**
     * @return MessageInterface[]
     */
    public function getMessages(): array
    {
        return $this->chat->loadMessages()->withoutSystemMessage()->withoutToolMessages()->getMessages();
    }

    public function getConversationId(): string
    {
        return $this->chat->getConversationId();
    }

    public function getTopic(): string
    {
        return $this->chat->getTopic();
    }

    public function isAnswering(): bool
    {
        return $this->chat->isAnswering();
    }

    /**
     * Resolve the movies stored on an assistant message to real movies, ready to render as cards.
     *
     * @return list<array{movie: Movie, reason: string}>
     */
    public function getMoviesFor(MessageInterface $message): array
    {
        return $this->suggestions->resolve($message->getMetadata()->get('movies', []));
    }

    public function getDetailMovie(): ?Movie
    {
        if (null === $this->detailSlug) {
            return null;
        }

        return $this->movies->findOneBySlug($this->detailSlug);
    }

    #[LiveAction]
    public function showDetails(#[LiveArg] string $slug): void
    {
        $this->detailSlug = $slug;
    }

    #[LiveAction]
    public function closeDetails(): void
    {
        $this->detailSlug = null;
    }

    #[LiveAction]
    public function submit(): void
    {
        if (null === $this->message || '' === trim($this->message) || $this->chat->isAnswering()) {
            return;
        }

        $this->chat->submitMessage($this->message);

        $this->message = null;
        $this->detailSlug = null;
    }

    #[LiveAction]
    public function reset(): void
    {
        $this->chat->reset();
        $this->detailSlug = null;
    }
}
