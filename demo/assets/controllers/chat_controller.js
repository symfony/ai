import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

/**
 * Shows the question while the worker replies via Mercure, and keeps the chat scrolled to the latest message.
 */
export default class extends Controller {
    static values = { streamed: String, decisions: String };

    async initialize() {
        this.component = await getComponent(this.element);
        this.scrollToBottom();

        this.component.on('loading.state:started', (e,r) => {
            if (r.actions.includes('reset')) {
                // Answers pushed via Mercure are not removed by the live component's re-render
                this.element.querySelectorAll([this.streamedValue, this.decisionsValue, '.message-failed'].filter(Boolean).join(', ')).forEach((answer) => answer.remove());
            }

            if (this.decisionsValue && (r.actions.includes('approve') || r.actions.includes('reject'))) {
                // A decision pushed via Mercure stays otherwise, the re-render shows the calls still waiting for one
                this.element.querySelectorAll(this.decisionsValue).forEach((decision) => decision.remove());
            }

            if (!r.actions.includes('submit')) {
                return;
            }

            document
                .getElementById('loading-message')
                .getElementsByClassName('user-message')[0].innerHTML = this.component.getData('message');
            document.getElementById('welcome')?.remove();
            document.getElementById('loading-message').removeAttribute('class');
            document.getElementById('chat-message').value = '';
            this.scrollToBottom();
        });

        this.component.on('loading.state:finished', () => {
            document.getElementById('loading-message').setAttribute('class', 'd-none');
        });

        this.component.on('render:finished', () => {
            this.scrollToBottom();
        });
    };

    connect() {
        this.onStreamRender = (event) => {
            const render = event.detail.render;
            event.detail.render = async (stream) => {
                const steps = document.getElementById(stream.target)?.querySelector(':scope > .research > .research-steps');
                const height = steps?.offsetHeight ?? 0;
                const id = stream.templateElement.content.firstElementChild?.id;

                await render(stream);

                if ('replace' === stream.action && 0 < height && id) {
                    this.collapse(document.getElementById(id)?.querySelector('.research-log'), height);
                }
                this.scrollToBottom();
            };
        };
        document.addEventListener('turbo:before-stream-render', this.onStreamRender);
    }

    disconnect() {
        document.removeEventListener('turbo:before-stream-render', this.onStreamRender);
    }

    /**
     * Slides the log of a finished answer shut, starting at the height its steps had while they were streamed.
     */
    collapse(log, height) {
        if (!log || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }

        const collapsed = log.offsetHeight;
        log.open = true;
        log.style.overflow = 'clip';

        const timing = { duration: 350, easing: 'cubic-bezier(.4, 0, .2, 1)' };
        log.querySelector('.research-steps').animate({ opacity: [1, 0] }, timing);
        log.animate({ height: [`${height}px`, `${collapsed}px`] }, timing).finished.catch(() => {}).then(() => {
            log.open = false;
            log.style.overflow = '';
        });
    }

    scrollToBottom() {
        const chatBody = document.getElementById('chat-body');
        chatBody.scrollTop = chatBody.scrollHeight;
    }
}
