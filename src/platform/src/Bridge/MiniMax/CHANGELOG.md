CHANGELOG
=========

1.0
---

 * Add support for MiniMax-M4 chat with image and video inputs
 * Add `ThinkingResult` and, when streaming, `ThinkingDelta` and `ThinkingComplete` for the `reasoning_content` of chat responses
 * Add support for `MiniMax-M3.1-Flash`
 * Add image and video input to `MiniMax-M3`
 * Add `Capability::THINKING` to the chat models and request their thinking separately from the answer, set the `reasoning_split` option to `false` to get the `<think>` tags of `MiniMax-M3` back
 * Add thinking and cached tokens to the token usage
 * Add the token usage of streamed chat responses
 * Remove the models retired by MiniMax:
   * `MiniMax-M2`
   * `MiniMax-M2.1`
   * `MiniMax-M2.5`
   * `MiniMax-M2.7`

0.14
----

 * Add model information to token usage extraction
 * [BC BREAK] Stop polling asynchronous tasks inside `MiniMaxResultConverter`. Video generation and asynchronous speech synthesis now return a `Result\JobResult` carrying a serializable job handle, resolved through the new `MiniMaxJobClient`, built by `Factory::createJobClient()` — see the platform `UPGRADE` notes. `MiniMaxResultConverter` no longer takes an HTTP client, API key, endpoint or clock, only an optional provider name, which it stamps onto the handles it creates

0.11
----

 * Add the bridge
