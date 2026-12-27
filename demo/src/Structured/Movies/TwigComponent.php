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

use App\Conversation\Conversations;
use App\Conversation\ConversationTrait;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent('movies')]
final class TwigComponent
{
    use ConversationTrait;
    use DefaultActionTrait;

    private const CHAT = 'movies';

    #[LiveProp(writable: true)]
    public ?string $message = null;

    /**
     * Slug of the movie whose details are shown in the modal, null when the modal is closed.
     */
    #[LiveProp]
    public ?string $detailSlug = null;

    public function __construct(
        private readonly Conversations $conversations,
        private readonly MovieRepository $movies,
        private readonly Watchlist $watchlist,
    ) {
    }

    /**
     * The message whose tool calls wait for the approval of the user, null when the agent waits for nothing.
     */
    public function getWaitingMessage(): ?AssistantMessage
    {
        $messages = $this->conversations->load(self::CHAT);

        return [] !== Conversations::getWaitingToolCalls($messages) ? $messages->latestAs(Role::Assistant) : null;
    }

    /**
     * @return list<ToolCall>
     */
    public function getWaitingToolCalls(): array
    {
        return Conversations::getWaitingToolCalls($this->conversations->load(self::CHAT));
    }

    /**
     * The steps before the user decided on the suspended tool calls, while the agent resumes after the decision.
     *
     * @return list<array<string, mixed>>
     */
    public function getResumedSteps(): array
    {
        $messages = $this->conversations->load(self::CHAT);

        if (!$this->conversations->isReplying(self::CHAT) || [] === $messages->getOpenToolCalls(ToolCallState::Approved, ToolCallState::Rejected, ToolCallState::Fulfilled)) {
            return [];
        }

        return $messages->latestAs(Role::Assistant)->getMetadata()->get('steps', []);
    }

    /**
     * @return list<Movie>
     */
    public function getWatchlist(): array
    {
        return $this->watchlist->getMovies($this->conversations->getId(self::CHAT));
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
        if (null === $this->message || '' === trim($this->message)) {
            return;
        }

        $this->conversations->ask(self::CHAT, Message::ofUser($this->message));

        $this->message = null;
        $this->detailSlug = null;
    }

    #[LiveAction]
    public function approve(#[LiveArg] string $toolCall): void
    {
        $this->conversations->decide(self::CHAT, $toolCall, true);
    }

    #[LiveAction]
    public function reject(#[LiveArg] string $toolCall): void
    {
        $this->conversations->decide(self::CHAT, $toolCall, false);
    }

    #[LiveAction]
    public function reset(): void
    {
        $this->conversations->reset(self::CHAT);
        $this->detailSlug = null;
    }
}
