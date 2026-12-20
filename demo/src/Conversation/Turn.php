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

/**
 * The conversation a responder replies to, and the way to push its progress to the browser.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class Turn
{
    /**
     * @param array<string, mixed>                         $options
     * @param \Closure(string, array<string, mixed>): void $publish
     */
    public function __construct(
        public readonly MessageBag $messages,
        public readonly array $options,
        private readonly \Closure $publish,
    ) {
    }

    /**
     * Renders the block of the "<chat>/_reply.html.twig" template as Turbo Stream for the browser.
     *
     * @param array<string, mixed> $context
     */
    public function publish(string $block, array $context = []): void
    {
        ($this->publish)($block, $context);
    }
}
