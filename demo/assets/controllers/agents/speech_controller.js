import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';
import { describeMicrophoneError, startRecording } from '../../lib/audio_recorder.js';

export default class extends Controller {
    async initialize() {
        this.component = await getComponent(this.element);
        this.scrollToBottom();

        const startButton = document.getElementById('micro-start');
        const stopButton = document.getElementById('micro-stop');
        const botThinkingButton = document.getElementById('bot-thinking');
        const error = document.getElementById('micro-error');

        startButton.addEventListener('click', async (event) => {
            event.preventDefault();
            error.hidden = true;

            // a second click while the browser asks for the microphone would start a second, unstoppable recording
            startButton.disabled = true;
            try {
                this.recording = await startRecording();
            } catch (e) {
                error.textContent = describeMicrophoneError(e);
                error.hidden = false;

                return;
            } finally {
                startButton.disabled = false;
            }

            startButton.classList.add('d-none');
            stopButton.classList.remove('d-none');
        });
        stopButton.addEventListener('click', async (event) => {
            event.preventDefault();
            stopButton.classList.add('d-none');
            botThinkingButton.classList.remove('d-none');

            const { audio, format } = await this.recording.stop();
            this.recording = null;
            await this.component.action('submit', { audio, format });
        });

        this.component.on('loading.state:started', (e,r) => {
            if (r.actions.includes('reset')) {
                // Answers pushed via Mercure are not removed by the live component's re-render
                this.element.querySelectorAll('.speech-message, .message-failed').forEach((answer) => answer.remove());
                return;
            }
            document.getElementById('welcome')?.remove();
        });

        this.component.on('render:finished', () => {
            this.scrollToBottom();
        });
    };

    connect() {
        this.onStreamRender = (event) => {
            const render = event.detail.render;
            event.detail.render = async (stream) => {
                await render(stream);
                this.scrollToBottom();

                if (null === this.element.querySelector('[data-pending]')) {
                    document.getElementById('bot-thinking').classList.add('d-none');
                    document.getElementById('micro-start').classList.remove('d-none');
                }
            };
        };
        document.addEventListener('turbo:before-stream-render', this.onStreamRender);

        // Turbo caches a clone of the page, and browsers autoplay cloned audio even while it is detached
        this.onBeforeCache = () => {
            this.element.querySelectorAll('audio[autoplay]').forEach((audio) => audio.removeAttribute('autoplay'));
        };
        document.addEventListener('turbo:before-cache', this.onBeforeCache);
    }

    disconnect() {
        document.removeEventListener('turbo:before-stream-render', this.onStreamRender);
        document.removeEventListener('turbo:before-cache', this.onBeforeCache);
    }

    scrollToBottom() {
        const chatBody = document.getElementById('chat-body');
        chatBody.scrollTop = chatBody.scrollHeight;
    }
}
