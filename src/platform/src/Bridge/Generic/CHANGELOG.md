CHANGELOG
=========

1.0
---

 * [BC BREAK] Change the default `completionsPath` and `embeddingsPath` of `Factory` and the model clients from
   `/v1/chat/completions` and `/v1/embeddings` to `/chat/completions` and `/embeddings`, the base URL includes the
   API version now
 * Pass the error `code` and `type` of a 400 response to `BadRequestException`

0.14
----

 * Add model information to token usage extraction
 * Add a `CompletionsConversionTrait::yieldChunkMetadata()` extension point, so a bridge can promote the
   provider-specific payload of a stream chunk to result metadata
 * Read the `detail` key of an authentication error payload, so gateways not using the OpenAI error shape report their own message instead of the generic `Authentication failed.`

0.12
----

 * Throw a clear exception for malformed tool call arguments

0.11
----

 * Throw `ServerException` on server errors (HTTP 5xx) instead of a generic `RuntimeException`
 * Throw typed exceptions on rate limit and server error events mid-stream
 * Normalize the `baseUrl` and tolerate a trailing slash in the completions and embeddings model clients
 * Raise a `RuntimeException` on unhandled HTTP error statuses before streaming, instead of returning an empty stream

0.10
----

 * Throw `ExceedContextSizeException` instead of `BadRequestException` when a 400 response reports a context overflow
 * Request usage stats for streamed responses by default when no `stream_options` provided

0.8
---

 * [BC BREAK] Rename `PlatformFactory` to `Factory` with explicit `createProvider()` and `createPlatform()` methods

0.7
---

 * Add token usage extraction for embeddings responses
 * [BC BREAK] OpenAI-compatible completion streams now yield `TextDelta`, `ThinkingDelta`, `ThinkingComplete`, `ToolCallStart`, `ToolInputDelta`, `ToolCallComplete`, and streamed `TokenUsage` deltas

0.4
---

 * Add support for token usage tracking

0.1
---

 * Add the bridge
