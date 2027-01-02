CHANGELOG
=========

1.0
---

 * Add token usage extraction for Nova models
 * Add support for the `reasoningConfig` option of Nova 2 models
 * Add token usage extraction for Llama models

0.14
----

 * Add support for the Bedrock Mantle Chat Completions, Responses, and Anthropic Messages APIs

0.10
----

 * Allow overriding `tool_choice` via caller options instead of always forcing `['type' => 'auto']` for Anthropic Claude models

0.9
---

 * Nova `AssistantMessageNormalizer` interleaves `text` and `toolUse` blocks in their original order instead of dropping text whenever tool calls are present.

0.8
---

 * [BC BREAK] Rename `PlatformFactory` to `Factory` with explicit `createProvider()` and `createPlatform()` methods

0.7
---

 * Add `ai:bedrock:model-list` command to list available foundation models

0.6
---

 * Add structured output support

0.1
---

 * Add the bridge
