CHANGELOG
=========

1.0
---

 * [BC BREAK] Make the `$prefix` of `McpToolbox` nullable: `null` (the new default) prefixes with `<server>_`, an empty string leaves the remote tool names unchanged
 * Add typed tool effect hints populated from remote MCP annotations

0.15
----

 * `McpToolbox::getTools()` carries a remote tool's `readOnlyHint`, `destructiveHint`, `idempotentHint` and `openWorldHint` annotations into `Tool::getMetadata()`, keyed by their MCP spec field names, instead of discarding them
 * `McpToolbox` implements `ResetInterface`: `reset()` forgets the tool list, so the next listing asks the server again

0.14
----

 * Add the bridge
