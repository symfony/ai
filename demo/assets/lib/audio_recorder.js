// Records in the browser and leaves the transcription to the server, so no speech service of the browser is needed
export const supportsRecording = () => !!navigator.mediaDevices?.getUserMedia && typeof MediaRecorder !== 'undefined';

const MICROPHONE_ERRORS = {
    NotAllowedError: 'Microphone access was blocked. Allow it in the browser settings.',
    NotFoundError: 'No microphone found.',
    NotReadableError: 'The microphone is in use by another application.',
};

export const describeMicrophoneError = (error) => MICROPHONE_ERRORS[error.name] ?? `Could not start the microphone (${error.message}).`;

const blobToBase64 = (blob) => new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onloadend = () => resolve(String(reader.result).split(',')[1] ?? '');
    reader.onerror = () => reject(reader.error);
    reader.readAsDataURL(blob);
});

/**
 * Starts recording right away, rejects with the error of getUserMedia() if the microphone is not available.
 *
 * @returns {Promise<{stop: () => Promise<{audio: string, format: string}>, discard: () => void}>}
 */
export async function startRecording() {
    const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
    const recorder = new MediaRecorder(stream);
    const chunks = [];

    recorder.addEventListener('dataavailable', (event) => {
        if (event.data.size > 0) chunks.push(event.data);
    });
    const stopped = new Promise((resolve) => {
        recorder.addEventListener('stop', () => {
            stream.getTracks().forEach((track) => track.stop());
            resolve();
        });
    });

    recorder.start();

    return {
        async stop() {
            recorder.stop();
            await stopped;

            const format = recorder.mimeType || chunks[0]?.type || 'audio/webm';

            return { audio: await blobToBase64(new Blob(chunks, { type: format })), format };
        },
        discard() {
            recorder.stop();
        },
    };
}
