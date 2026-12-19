<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Multimodal\ImageEdit;

use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\UserMessage;

/**
 * Finds the pictures in the conversation of the image editing.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class Pictures
{
    /**
     * The picture the next edit starts from: the latest edited one, or the one the conversation started with.
     */
    public static function latest(MessageBag $messages): ?Image
    {
        foreach (array_reverse($messages->getMessages()) as $message) {
            $picture = self::of($message);
            if (null !== $picture) {
                return $picture;
            }
        }

        return null;
    }

    public static function of(MessageInterface $message): ?Image
    {
        if ($message instanceof AssistantMessage && \is_string($message->getMetadata()->get('picture'))) {
            return Image::fromDataUrl($message->getMetadata()->get('picture'));
        }

        if ($message instanceof UserMessage) {
            foreach ($message->getContent() as $content) {
                if ($content instanceof Image) {
                    return $content;
                }
            }
        }

        return null;
    }
}
