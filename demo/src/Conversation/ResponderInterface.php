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

use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Replies to the latest user message of one chat, registered with #[AsTaggedItem('<chat>')].
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AutoconfigureTag]
interface ResponderInterface
{
    /**
     * @return MessageBag the conversation, ending with the reply
     */
    public function respond(Turn $turn): MessageBag;
}
