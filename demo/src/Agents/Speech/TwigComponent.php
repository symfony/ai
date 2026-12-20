<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Agents\Speech;

use App\Conversation\Conversations;
use App\Conversation\ConversationTrait;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Message;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent('speech')]
final class TwigComponent
{
    use ConversationTrait;
    use DefaultActionTrait;

    private const CHAT = 'speech';

    public function __construct(
        private readonly Conversations $conversations,
    ) {
    }

    #[LiveAction]
    public function submit(#[LiveArg] string $audio, #[LiveArg] string $format): void
    {
        if ('' === trim($audio)) {
            return;
        }

        $this->conversations->ask(self::CHAT, Message::ofUser(Audio::fromDataUrl(\sprintf('data:%s;base64,%s', $format, $audio))));
    }

    #[LiveAction]
    public function reset(): void
    {
        $this->conversations->reset(self::CHAT);
    }
}
