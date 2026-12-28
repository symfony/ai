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

use Amp\DeferredFuture;
use Symfony\Component\Tui\Event\InputEvent;
use Symfony\Component\Tui\Event\SelectEvent;
use Symfony\Component\Tui\Event\SubmitEvent;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Style\Border;
use Symfony\Component\Tui\Style\BorderPattern;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\Tui\Widget\LoaderWidget;
use Symfony\Component\Tui\Widget\SelectListWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\Tui\Widget\Util\StringUtils;

/**
 * The full-screen terminal UI of the coding agent: a scrollable log, and a box with the input or a question at the bottom.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class Screen
{
    private readonly Tui $tui;
    private readonly Keybindings $keybindings;
    private readonly ScrollableWidget $log;
    private readonly ContainerWidget $footer;
    private readonly ContainerWidget $box;
    private readonly LoaderWidget $status;
    private readonly InputWidget $input;

    public function __construct()
    {
        $this->keybindings = new Keybindings([
            'page_up' => [Key::PAGE_UP],
            'page_down' => [Key::PAGE_DOWN],
            'line_up' => [Key::UP],
            'line_down' => [Key::DOWN],
        ]);
        $this->tui = new Tui(keybindings: $this->keybindings);
        $this->log = new ScrollableWidget();
        $this->footer = new ContainerWidget();
        $this->box = (new ContainerWidget())->setStyle(Style::border(Border::all(1, BorderPattern::ROUNDED, 'gray')));
        $this->status = new LoaderWidget('');
        $this->input = (new InputWidget())->setPrompt('> ');

        $this->box->add($this->input);
        $this->footer->add($this->box);
        $this->tui->add($this->log)->add($this->footer)->setFocus($this->input);
        $this->tui->addListener($this->scroll(...));
    }

    /**
     * Blocks until {@see self::stop()} is called, while the event loop runs.
     *
     * @param \Closure(string): void $onSubmit
     * @param \Closure(): void       $onCancel
     */
    public function run(\Closure $onSubmit, \Closure $onCancel): void
    {
        $this->input->onSubmit(function (SubmitEvent $event) use ($onSubmit): void {
            $this->input->setValue('');
            if (!$event->isBlank()) {
                $this->log->scrollToEnd();
                $onSubmit(trim($event->getValue()));
            }
        });
        $this->input->onCancel($onCancel);

        // the alternate screen, which leaves the previous content of the terminal untouched
        $this->tui->getTerminal()->write("\x1b[?1049h\x1b[H");
        try {
            $this->tui->run();
        } finally {
            $this->tui->getTerminal()->write("\x1b[?1049l");
        }
    }

    public function stop(): void
    {
        $this->tui->stop();
    }

    public function print(string $text, string $color = 'default'): TextWidget
    {
        $widget = (new TextWidget())->setStyle((new Style())->withColor($color));
        $this->log->add($widget);
        $this->update($widget, $text);

        return $widget;
    }

    public function update(TextWidget $widget, string $text): void
    {
        $widget->setText(StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($text)));
        $this->tui->requestRender();
    }

    public function status(?string $message): void
    {
        if (null === $message) {
            $this->status->stop();
            $this->footer->remove($this->status);
        } else {
            if (!$this->status->isRunning()) {
                $this->footer->clear()->add($this->status)->add($this->box);
                $this->status->start();
            }
            $this->status->setMessage($message);
        }

        $this->tui->requestRender();
    }

    /**
     * Replaces the input with a question, while the event loop keeps running.
     */
    public function confirm(string $question): bool
    {
        $answer = new DeferredFuture();
        $this->status(null);
        $this->print($question, 'yellow');
        $this->log->scrollToEnd();

        $list = new SelectListWidget([['value' => 'yes', 'label' => 'Allow'], ['value' => 'no', 'label' => 'Reject']]);
        $list->onSelect(static fn (SelectEvent $event) => $answer->complete('yes' === $event->getValue()));
        $list->onCancel(static fn () => $answer->complete(false));

        $this->box->clear()->add($list);
        $this->tui->setFocus($list)->requestRender();

        $confirmed = $answer->getFuture()->await();

        $this->log->scrollToEnd();
        $this->box->clear()->add($this->input);
        $this->tui->setFocus($this->input)->requestRender();

        return $confirmed;
    }

    private function scroll(InputEvent $event): void
    {
        $matches = fn (string $action): bool => $this->keybindings->matches($event->getData(), $action);

        if ($matches('page_up')) {
            $this->log->scrollPages(-1);
        } elseif ($matches('page_down')) {
            $this->log->scrollPages(1);
        } elseif ($this->tui->getFocus() !== $this->input) {
            // the arrow keys select the answer of a question
            return;
        } elseif ($matches('line_up')) {
            $this->log->scroll(-1);
        } elseif ($matches('line_down')) {
            $this->log->scroll(1);
        } else {
            return;
        }

        $event->stopPropagation();
        $this->tui->requestRender();
    }
}
