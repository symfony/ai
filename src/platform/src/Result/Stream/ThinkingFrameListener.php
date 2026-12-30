<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Result\Stream;

use Symfony\AI\Platform\Result\Stream\Delta\CommentaryStart;
use Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingSignature;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingStart;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\Result\Stream\Delta\WebSearchComplete;

/**
 * Opens every thinking block with a ThinkingStart and closes it with a ThinkingComplete.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ThinkingFrameListener extends AbstractStreamListener
{
    /**
     * Text of the open block, null while no block is open.
     */
    private ?string $thinking = null;

    private ?string $signature = null;

    public function onStart(StartEvent $event): void
    {
        $this->thinking = null;
        $this->signature = null;
    }

    public function onDelta(DeltaEvent $event): void
    {
        $delta = $event->getDelta();

        if ($delta instanceof ThinkingStart) {
            if (null !== $this->thinking) {
                $event->prepend(new ThinkingComplete($this->thinking, $this->signature));
            }

            $this->thinking = '';
            $this->signature = null;

            return;
        }

        if ($delta instanceof ThinkingDelta || $delta instanceof ThinkingComplete) {
            if (null === $this->thinking) {
                $this->thinking = '';
                $this->signature = null;
                $event->prepend(new ThinkingStart());
            }

            $this->thinking = $delta instanceof ThinkingDelta ? $this->thinking.$delta->getThinking() : null;

            return;
        }

        if (null === $this->thinking) {
            return;
        }

        if ($delta instanceof ThinkingSignature) {
            $this->signature = ($this->signature ?? '').$delta->getSignature();

            return;
        }

        if ($delta instanceof DeltaInterface && $this->closesThinking($delta)) {
            $event->prepend(new ThinkingComplete($this->thinking, $this->signature));
            $this->thinking = null;
        }
    }

    public function onComplete(CompleteEvent $event): void
    {
        if (null === $this->thinking) {
            return;
        }

        $event->append(new ThinkingComplete($this->thinking, $this->signature));
        $this->thinking = null;
    }

    private function closesThinking(DeltaInterface $delta): bool
    {
        // providers send empty content next to their reasoning chunks
        if ($delta instanceof TextDelta) {
            return '' !== $delta->getText();
        }

        return $delta instanceof ToolCallStart
            || $delta instanceof ToolCallComplete
            || $delta instanceof CommentaryStart
            || $delta instanceof WebSearchComplete;
    }
}
