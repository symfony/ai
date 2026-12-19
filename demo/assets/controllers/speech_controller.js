import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';
import { describeMicrophoneError, startRecording } from '../lib/audio_recorder.js';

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
                return;
            }
            document.getElementById('welcome')?.remove();
            document.getElementById('loading-message').removeAttribute('class');
            this.scrollToBottom();
        });

        this.component.on('loading.state:finished', () => {
            document.getElementById('loading-message').setAttribute('class', 'd-none');
            botThinkingButton.classList.add('d-none');
            startButton.classList.remove('d-none');
        });

        this.component.on('render:finished', () => {
            this.scrollToBottom();
        });
    };

    scrollToBottom() {
        const chatBody = document.getElementById('chat-body');
        chatBody.scrollTop = chatBody.scrollHeight;
    }
}
