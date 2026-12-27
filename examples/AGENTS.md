# AGENTS.md

AI agent guidance for Symfony AI examples directory.

## Project Overview

Standalone examples demonstrating Symfony AI component usage across different platforms. Serves as reference implementations and integration tests.

## Essential Commands

### Setup
```bash
composer install
../link  # Link local AI components
docker compose up -d  # For store examples
```

### Running Examples
```bash
# Single example
php openai/chat.php
php openai/toolcall-stream.php -vvv

# Batch execution
./runner  # All examples
./runner openai mistral  # Specific platforms
./runner --filter=toolcall  # Pattern filter
```

### Environment
Configure API keys in `.env.local` (copy from `.env` template).

## Architecture

### Directory Structure
- Platform directories: `openai/`, `anthropic/`, `gemini/`, etc.
- `misc/`: Cross-platform examples
- `rag/`: Retrieval Augmented Generation examples
- `toolbox/`: Utility tools and integrations
- `bootstrap.php`: Common setup for all examples

### Patterns
- Shared `bootstrap.php` setup
- Consistent structure across platforms
- Verbose output flags (`-vv`, `-vvv`)
- Synchronous and streaming demos

### Dependencies
Uses `@dev` versions:
- `symfony/ai-platform`
- `symfony/ai-agent`
- `symfony/ai-store`

## Development Notes

- Examples serve as integration tests
- Runner executes in parallel for platform verification
- Demonstrates both sync and async patterns
- Platform-specific client configurations

## Writing Examples

An example demonstrates one feature. The reader should see that feature and the component it
builds on, for example the agent or the store, without reading past helper code.

- Keep code inline if removing it would hide the feature, like a `SchemaProviderInterface`
  implementation in the schema provider example. Everything else is a prop.
- Don't write a class for a prop. Reuse the `Clock` tool, or the tools and data in `../fixtures/`
  like `TemperatureTool`, `EuropeanCapitalsTool`, `ServiceCheckTool` and `Movies::documents()`.
  Add a new fixture only if none of them fits, and prefer one that several examples can share.
- Use the public API instead of rebuilding it: `asText()`, `asTextStream()`, `asMultiPart()`,
  `asObject()`, `MessageBag::forId()`, or the document loaders. Don't add a `print_*` helper to
  `bootstrap.php` for something the result object offers, the example should show how to use it.
- Print the result and nothing else: no banners, no introduction, no summary of what was shown.
- Comment only what the code can't say, like a provider quirk, not what the output will be.
- Before adding an example, check whether an existing one already shows the feature. Extend or
  replace it instead of adding a variation.
- Run the example and read its output: it has to show the feature, not only exit without an error.

## Record & replay (offline integration tests)

`bootstrap.php`'s `http_client()` is record/replay aware via the `CASSETTE` environment
variable (`record` or `replay`, unset = real APIs), turning the example corpus into
deterministic, credential-free integration tests for the bridge pipeline. The variable
is set implicitly — `./runner --record` injects it into every example process, and the
PHPUnit replay tests set `CASSETTE=replay` themselves:

- `./runner --record openai`: runs the examples live (API keys required), captures every
  HTTP interaction (credentials redacted, binary bodies elided to metadata stubs) into
  `tests/fixtures/<path>.json`, then replays each fresh cassette and freezes its output
  as the golden `tests/fixtures/<path>.out`.
- `vendor/bin/phpunit`: replays every example that has a cassette and compares its
  output to the committed golden; this is what CI runs, without keys.

Recording is a local maintainer task — CI has no credentials for the providers, so it
only ever replays.

Credentials and account specific values (endpoints, project or account IDs) stay environment
variables with a placeholder in `.env.test`: replay runs load it instead of `.env.local`, and
recordings store the placeholders in place of the real values. Every environment variable an
example reads needs an entry there; only universal values (API versions, public hosts, local
Docker defaults) are inlined in the examples. To refresh a single cassette (golden refresh included), narrow the
record run with a filter:

```bash
./runner --record --filter=chat openai
```

Cassettes and goldens change only through a record run. Never edit them by hand, not even
to rename a model or to match a changed request body: replay cannot tell a forged recording
from a real one. If you cannot run the examples against the provider's API, leave the
cassettes untouched and say so in the PR, so that a maintainer records them.

See `README.md` for the full workflow.