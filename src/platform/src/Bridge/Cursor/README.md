Cursor Platform
===============

Cursor platform bridge for Symfony AI.

API or CLI
----------

With only an API key, prompts run as [Cloud Agents](https://cursor.com/docs/cloud-agent/api/endpoints)
without repository (public beta): nothing to install, tools run on Cursor's machines. Do not
send input you do not trust if your agents have access to secrets or MCP servers.

Without a key, the local `cursor-agent` CLI is used. To run the CLI with a key, pass it as
`CURSOR_API_KEY` in the `environment` argument.

Workspace
---------

By default the CLI runs in an empty sandbox where reading, writing, shell commands, web
fetching and MCP tools are denied.

Setting a `workspace` removes this protection: the CLI then has the permissions configured in
that directory. Its `ask` mode alone still runs shell commands and reads files outside of the
workspace, so never combine a `workspace` with input you do not trust.

The sandbox relies on the permission rules of the CLI, not on an operating system sandbox.

Cursor Documentation
--------------------

 * [Cloud Agents API](https://cursor.com/docs/cloud-agent/api/endpoints)
 * [Headless CLI](https://cursor.com/docs/cli/headless)
 * [CLI Permissions](https://cursor.com/docs/cli/reference/permissions)

Resources
---------

 * [Symfony AI](https://github.com/symfony/ai)
