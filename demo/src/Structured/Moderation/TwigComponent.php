<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Structured\Moderation;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * @phpstan-type Comment array{text: string, decision: string, probability: float, reactions: array<string, float>}
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsLiveComponent('moderation')]
final class TwigComponent
{
    use DefaultActionTrait;

    public const POST_TITLE = 'Decision models land in Symfony AI';
    public const POST_TEASER = 'Ask a model typed questions and get answers your code can branch on: a choice, a yes or no, or a score.';

    private const SESSION_KEY = 'moderation-comments';

    #[LiveProp(writable: true)]
    public ?string $comment = null;

    public function __construct(
        private readonly Moderator $moderator,
        private readonly RequestStack $requestStack,
    ) {
    }

    /**
     * @return list<Comment>
     */
    public function getComments(): array
    {
        return $this->requestStack->getSession()->get(self::SESSION_KEY, []);
    }

    #[LiveAction]
    public function submit(): void
    {
        $text = trim($this->comment ?? '');

        if ('' === $text) {
            return;
        }

        $comments = $this->getComments();
        $comments[] = ['text' => $text] + $this->moderator->moderate(self::POST_TITLE.': '.self::POST_TEASER, $text);

        $this->requestStack->getSession()->set(self::SESSION_KEY, $comments);
        $this->comment = null;
    }

    #[LiveAction]
    public function reset(): void
    {
        $this->requestStack->getSession()->remove(self::SESSION_KEY);
    }
}
