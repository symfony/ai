<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Message;

use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\TimeBasedUidInterface;

/**
 * Where a conversation branched from its parent, see {@see MessageBag::branch()}.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class BranchPoint
{
    public function __construct(
        private readonly AbstractUid&TimeBasedUidInterface $conversationId,
        private readonly (AbstractUid&TimeBasedUidInterface)|null $messageId,
    ) {
    }

    public function getConversationId(): AbstractUid&TimeBasedUidInterface
    {
        return $this->conversationId;
    }

    /**
     * The last message of the parent that the branch covers, null if it starts before the first one.
     */
    public function getMessageId(): (AbstractUid&TimeBasedUidInterface)|null
    {
        return $this->messageId;
    }
}
