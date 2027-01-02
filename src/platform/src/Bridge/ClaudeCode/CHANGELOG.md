CHANGELOG
=========

1.0
---

 * Add PDF input support for `Document` and `DocumentUrl`
 * Add image input support via `--input-format stream-json` stdin content blocks and throw `MissingModelSupportException` on audio input
 * Add structured output support through the Claude Code CLI's `--json-schema` option

0.12
----

 * Throw a clear exception for malformed tool call arguments

0.10
----

 * Throw `IncompleteStreamException` when a stream ends before `message_stop`

0.9
---

 * Add `ToolCallStart`, `ToolInputDelta` and `ToolCallComplete` deltas to streaming responses

0.8
---

 * [BC BREAK] `ClaudeCodeContract::create()` no longer accepts variadic `NormalizerInterface` arguments; pass an array instead
 * [BC BREAK] Rename `PlatformFactory` to `Factory` with explicit `createProvider()` and `createPlatform()` methods

0.7
---

 * [BC BREAK] Streaming responses now yield `TextDelta` instead of raw strings

0.6
---

 * Add the bridge
