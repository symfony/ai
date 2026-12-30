Security Policy
===============

DO NOT PUBLISH SECURITY REPORTS PUBLICLY.

If you found any issues that might have security implications,
please send a report to security[at]symfony.com

The full [Security Policy][1] is described in the official documentation.

Prompt Injection
----------------

Some controls only limit what the model can do, like the `tools` option of a
call, or the path, extension and operation restrictions of the Filesystem tool.
They are defense in depth against a model steered by a prompt injection. When a
steered model is the only way to bypass one of them, the bypass is a hardening:
report it in a public issue or pull request.

Report privately everything else, like:

* input that reaches the flaw without going through the model, including the
  text that a user writes;
* a bypass of a control that also guards a path without the model, like
  `#[IsGranted]` on the tools of an MCP server;
* a bypass of `#[IsGrantedTool]`: it checks the roles of the user who chats
  with the agent, and this user only has to ask for the tool.

  [1]: https://symfony.com/security
