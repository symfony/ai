<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Conversation;

use Symfony\AI\Platform\Message\MessageInterface;

/**
 * The conversation of a live component with a "CHAT" constant and the {@see Conversations} as "$conversations".
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
trait ConversationTrait
{
    /**
     * @return MessageInterface[]
     */
    public function getMessages(): array
    {
        return $this->conversations->load(self::CHAT)->withoutSystemMessage()->withoutToolMessages()->getMessages();
    }

    public function getConversationId(): string
    {
        return $this->conversations->getId(self::CHAT)->toRfc4122();
    }

    public function getTopic(): string
    {
        return $this->conversations->getTopic(self::CHAT);
    }

    public function isReplying(): bool
    {
        return $this->conversations->isReplying(self::CHAT);
    }
}
