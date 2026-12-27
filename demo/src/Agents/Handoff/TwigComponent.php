<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Agents\Handoff;

use App\Conversation\Conversations;
use App\Conversation\ConversationTrait;
use Symfony\AI\Platform\Message\Message;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsLiveComponent('handoff')]
final class TwigComponent
{
    use ConversationTrait;
    use DefaultActionTrait;

    private const CHAT = 'handoff';

    #[LiveProp(writable: true)]
    public ?string $message = null;

    public function __construct(
        private readonly Conversations $conversations,
    ) {
    }

    #[LiveAction]
    public function submit(): void
    {
        if (null === $this->message || '' === trim($this->message)) {
            return;
        }

        $this->conversations->ask(self::CHAT, Message::ofUser($this->message));

        $this->message = null;
    }

    #[LiveAction]
    public function reset(): void
    {
        $this->conversations->reset(self::CHAT);
    }
}
