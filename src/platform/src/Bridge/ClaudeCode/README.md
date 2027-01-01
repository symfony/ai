Claude Code Platform
====================

Claude Code platform bridge for Symfony AI.

To send a PDF, pass `Document::fromFile($path)` or `new DocumentUrl($url)` to
`Message::ofUser()`. The bridge sends the file as base64 or forwards the URL
to Claude Code over stdin. See the [PDF example](https://github.com/symfony/ai/blob/main/examples/claude-code/pdf-input-binary.php).

The `timeout` argument of the factory defaults to 300 seconds and covers the whole run, including
streamed responses. Pass `null` to disable it.

Claude Code Documentation
-------------------------

 * [CLI reference](https://code.claude.com/docs/en/cli-reference)
 * [Agent SDK streaming output](https://code.claude.com/docs/en/agent-sdk/streaming-output)
 * [PDF support](https://platform.claude.com/docs/en/build-with-claude/pdf-support)

Resources
---------

 * [Contributing](https://symfony.com/doc/current/contributing/index.html)
 * [Report issues](https://github.com/symfony/ai/issues) and
   [send Pull Requests](https://github.com/symfony/ai/pulls)
   in the [main Symfony AI repository](https://github.com/symfony/ai)
