# Gradium Examples

This directory shows how to call Gradium both for text-to-speech (TTS) and speech-to-text (STT).

The TTS examples write WAV audio to stdout, pipe it into a player such as [ffplay](https://ffmpeg.org/ffplay.html):

```bash
php gradium/text-to-speech.php | ffplay -autoexit -nodisp -
php gradium/text-to-speech-as-stream.php | ffplay -autoexit -nodisp -
```

The STT example writes the transcribed text directly to stdout:

```bash
php gradium/speech-to-text.php
```

Set `GRADIUM_API_KEY` in `.env.local` before running the examples.
