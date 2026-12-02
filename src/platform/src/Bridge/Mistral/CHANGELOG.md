CHANGELOG
=========

1.0
---

 * Add batch support: `invoke($model, $inputs, ['batch' => true])` uploads the inputs as a batch of chat completions and returns a `JobHandle`, resolved later through `Batch\JobClient` (`Factory::createJobClient()`), which also reports the batch's progress and can cancel it
 * Add moderation support through the dedicated `/v1/moderations` and `/v1/chat/moderations` endpoints, exposing a `Moderation` model, model client and result converter; a text or a list of texts is moderated as raw text, a `MessageBag` as a conversation, and the `ModerationResult` gives the flagged categories and the score of each one
 * Add `mistral-moderation-latest` and `mistral-moderation-2603` to the model catalog
 * Add Voxtral text-to-speech support through the dedicated `/v1/audio/speech` endpoint, exposing a `TextToSpeech` model, model client and result converter; the `voice` option maps to `voice_id`, and `ref_audio` clones a voice for a single request
 * Route `voxtral-mini-tts-latest` to the speech endpoint instead of chat completions, and add `voxtral-mini-tts-3-0`, `voxtral-mini-tts-3` and `voxtral-mini-tts-2603` to the model catalog
 * Add a `verbose` option to speech-to-text that returns a `Transcript` with timestamped segments and, with `diarize`, their speakers

0.14
----

 * Add model information to token usage extraction

0.13
----

 * Add a Mistral assistant message normalizer that replays a reasoning turn as a `thinking` chunk of the content list, the shape the API accepts and its result converter already reads, instead of the `reasoning_content` of the OpenAI-compatible convention, which Mistral rejects with a 422 `Extra inputs are not permitted`
 * Add a Mistral audio normalizer so `Content\Audio` can be used as a chat message part (audio understanding) with Voxtral models such as `voxtral-small-latest`
 * Add Voxtral speech-to-text support through the dedicated `/v1/audio/transcriptions` endpoint, exposing a `SpeechToText` model, model client, result converter and audio normalizer (opt-in via `new SpeechToText('voxtral-mini-latest')`)

0.11
----

 * Throw `ServerException` on server errors (HTTP 5xx) instead of a generic `RuntimeException`
 * Add a `baseUrl` argument to the model clients and the factory to target Mistral-compatible endpoints
 * Raise a `RuntimeException` on unhandled HTTP error statuses before streaming, instead of returning an empty stream
 * Add OCR support by `mistral-ocr-latest` model and `/v1/ocr` endpoint, returning a typed `OcrResult` with pages, layout images and annotations

0.10
----

 * Throw `ExceedContextSizeException` instead of `BadRequestException` when a 400 response reports a context overflow
 * Throw `IncompleteStreamException` when a stream ends before a finish reason
 * Throw `ModelNotFoundException` when a 404 response reports a missing model

0.8
---

 * [BC BREAK] Rename `PlatformFactory` to `Factory` with explicit `createProvider()` and `createPlatform()` methods
 * HTTP 400/401/429 responses now throw dedicated exceptions (`BadRequestException`, `AuthenticationException`, `RateLimitExceededException`)

0.7
---

 * Add token usage extraction for embeddings
 * [BC BREAK] Streaming completion responses now yield typed deltas from the Generic completions converter (`TextDelta`, `ThinkingDelta`, `ThinkingComplete`, `ToolCallStart`, `ToolInputDelta`, `ToolCallComplete`, `TokenUsage`)

0.1
---

 * Add the bridge
