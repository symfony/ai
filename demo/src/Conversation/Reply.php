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

/**
 * Asks the worker to reply to the latest user message of a conversation.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class Reply
{
    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        public readonly string $chat,
        public readonly string $conversationId,
        public readonly string $topic,
        public readonly array $options = [],
    ) {
    }
}
