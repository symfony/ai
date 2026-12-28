<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\MessageStore;

use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\TimeBasedUidInterface;

/**
 * Finds the stored conversations that belong together, since each one is the continuation of the one before.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ConversationChain
{
    /**
     * Loads the conversation that takes new messages and decisions: the given one, or the latest branch continuing it.
     */
    public static function latest(MessageStoreInterface $store, AbstractUid&TimeBasedUidInterface $id): MessageBag
    {
        $conversation = $store->load($id);
        while (null !== $continuation = $conversation->getContinuation()) {
            $conversation = $store->load($continuation);
        }

        return $conversation;
    }

    /**
     * @return non-empty-list<AbstractUid&TimeBasedUidInterface> the ids of the whole chain the given conversation is part
     *                                                           of, the latest branch first, so that a store deleting them
     *                                                           in this order can repeat an interrupted deletion
     */
    public static function ids(MessageStoreInterface $store, AbstractUid&TimeBasedUidInterface $id): array
    {
        $conversation = $store->load($id);
        $ids = [$id];

        $continuation = $conversation->getContinuation();
        while (null !== $continuation) {
            array_unshift($ids, $continuation);
            $continuation = $store->load($continuation)->getContinuation();
        }

        while (null !== $parentId = $conversation->getParent()?->getConversationId()) {
            $parent = $store->load($parentId);
            // a parent that goes on without the branch is a conversation of its own
            if (!$conversation->getId()->equals($parent->getContinuation())) {
                break;
            }

            $ids[] = $parentId;
            $conversation = $parent;
        }

        return $ids;
    }
}
