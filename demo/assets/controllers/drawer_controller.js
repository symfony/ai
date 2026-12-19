import { Controller } from '@hotwired/stimulus';

/**
 * Slides the "How it works" drawer over the chat, below the bar of the demo.
 */
export default class extends Controller {
    static targets = ['opener', 'scrim', 'panel'];

    connect() {
        // the bar wraps on small screens, and the live component renders it again
        this.observer = new ResizeObserver(() => this.measure());
        this.observeBar();
        this.onRender = () => this.observeBar();
        document.addEventListener('live:render', this.onRender);

        this.onOutsideClick = (event) => {
            if (!this.panelTarget.hidden && !this.panelTarget.contains(event.target) && !this.openerTarget.contains(event.target)) {
                this.close(false);
            }
        };
        document.addEventListener('click', this.onOutsideClick);
    }

    disconnect() {
        this.observer.disconnect();
        document.removeEventListener('live:render', this.onRender);
        document.removeEventListener('click', this.onOutsideClick);
    }

    open() {
        this.panelTarget.hidden = false;
        this.scrimTarget.hidden = false;
        this.openerTarget.hidden = true;
        this.openerTarget.setAttribute('aria-expanded', 'true');
        this.panelTarget.querySelector('.drawer-close').focus();
    }

    close(returnFocus = true) {
        this.panelTarget.hidden = true;
        this.scrimTarget.hidden = true;
        this.openerTarget.hidden = false;
        this.openerTarget.setAttribute('aria-expanded', 'false');

        // a click elsewhere moves the focus there itself
        if (false !== returnFocus) {
            this.openerTarget.focus();
        }
    }

    closeOnEscape(event) {
        if ('Escape' === event.key) {
            this.close();
        }
    }

    observeBar() {
        const bar = this.element.querySelector('.chat-bar');
        if (null === bar || bar === this.bar) {
            return;
        }

        this.observer.disconnect();
        this.bar = bar;
        this.observer.observe(bar);
    }

    measure() {
        this.element.style.setProperty('--bar-height', `${this.bar.offsetHeight}px`);
    }
}
