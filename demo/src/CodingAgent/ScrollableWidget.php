<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\CodingAgent;

use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\ContainerWidget;

/**
 * Fills the available rows with a part of its content, and follows the end of it until scrolled up.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ScrollableWidget extends ContainerWidget
{
    /** The first visible line, null to follow the end */
    private ?int $top = null;
    private int $lastTop = 0;
    private int $rows = 1;

    public function __construct()
    {
        $this->expandVertically(true);
    }

    /**
     * @param int $lines negative to scroll up
     */
    public function scroll(int $lines): void
    {
        $top = max(0, ($this->top ?? $this->lastTop) + $lines);
        $this->top = $top < $this->lastTop ? $top : null;
        $this->invalidate();
    }

    /**
     * @param int $pages negative to scroll up
     */
    public function scrollPages(int $pages): void
    {
        // one line of the previous page stays visible
        $this->scroll($pages * max(1, $this->rows - 1));
    }

    public function scrollToEnd(): void
    {
        $this->top = null;
        $this->invalidate();
    }

    public function postRender(array $lines, RenderContext $context): array
    {
        $this->rows = $context->getRows();
        $this->lastTop = max(0, \count($lines) - $this->rows);

        return \array_slice($lines, min($this->top ?? $this->lastTop, $this->lastTop), $this->rows);
    }
}
