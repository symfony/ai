<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\CodingAgent;

use App\CodingAgent\ScrollableWidget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TextWidget;

#[CoversClass(ScrollableWidget::class)]
final class ScrollableWidgetTest extends TestCase
{
    private ScrollableWidget $widget;
    private ContainerWidget $root;

    protected function setUp(): void
    {
        $this->widget = new ScrollableWidget();
        $this->root = (new ContainerWidget())->add($this->widget)->add(new TextWidget('input'));
    }

    public function testShortContentStartsAtTheTopWithTheInputAtTheBottom()
    {
        $this->addLines(1, 2);

        $this->assertSame(['1', '2', '', 'input'], $this->render());
    }

    public function testItFollowsTheEnd()
    {
        $this->addLines(1, 5);
        $this->assertSame(['3', '4', '5', 'input'], $this->render());

        $this->addLines(6, 6);
        $this->assertSame(['4', '5', '6', 'input'], $this->render());
    }

    public function testItStaysInPlaceWhileScrolledUp()
    {
        $this->addLines(1, 6);
        $this->render();

        $this->widget->scrollPages(-1);
        $this->assertSame(['2', '3', '4', 'input'], $this->render());

        $this->addLines(7, 8);
        $this->assertSame(['2', '3', '4', 'input'], $this->render());

        $this->widget->scrollToEnd();
        $this->assertSame(['6', '7', '8', 'input'], $this->render());
    }

    public function testItFollowsAgainOnceScrolledBackToTheEnd()
    {
        $this->addLines(1, 5);
        $this->render();

        $this->widget->scroll(-10);
        $this->assertSame(['1', '2', '3', 'input'], $this->render());

        $this->widget->scroll(10);
        $this->render();
        $this->addLines(6, 6);

        $this->assertSame(['4', '5', '6', 'input'], $this->render());
    }

    private function addLines(int $from, int $to): void
    {
        foreach (range($from, $to) as $line) {
            $this->widget->add(new TextWidget((string) $line));
        }
    }

    /**
     * @return list<string>
     */
    private function render(): array
    {
        return \array_map(trim(...), (new Renderer())->renderFrame($this->root, 20, 4)->toArray());
    }
}
