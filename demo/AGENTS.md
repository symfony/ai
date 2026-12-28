# AGENTS.md

AI agent guidance for the Symfony AI demo application.

## Project Overview

Symfony 8.2 demo application showcasing the Symfony AI components: RAG over the Symfony blog, multi-agent orchestration, voice/speech with subagents, image cropping, image editing, webcam video captioning, a knowledge agent answering from the Symfony blog, Wikipedia, YouTube and documents with the tools of the sources switched on, a party game judged by a classification model, a chat drawing its tools from remote MCP servers, a demo MCP server, a coding agent in the terminal, and the AI Mate development CLI.

## Development Commands

### Setup
```bash
docker compose up -d                          # Start PostgreSQL (pgvector) and Mercure, `symfony serve` does it as well
composer install
echo "OPENAI_API_KEY='sk-...'" > .env.local   # HUGGINGFACE_API_KEY only if you wire HF agents

# Vector store must be set up before indexing
symfony console ai:store:setup blog
symfony console ai:store:index blog -vv
symfony console ai:store:retrieve blog "Week of Symfony"

symfony serve -d                              # https://localhost:8000/
```

### Testing and Quality
```bash
vendor/bin/phpunit                            # All tests (config in phpunit.xml)
vendor/bin/phpunit tests/SmokeTest.php        # Single test file
vendor/bin/phpunit --testsuite e2e            # Panther browser tests, local only (see README.md)
vendor/bin/phpstan analyse                    # Static analysis (phpstan.dist.neon)
# There is no enforced formatter in this package — php-cs-fixer is configured at the monorepo root.
```

The `e2e` suite drives all twelve use cases in a real browser and asserts the Symfony AI panel of the
profiler (platform calls, tools, tool calls, token usage). It runs the app in the `dev` environment,
calls the AI platforms for real, and is excluded from the default suite — never add it to CI.

### MCP
`src/Agents/Mcp/` holds both sides of MCP, and `config/packages/mcp.yaml` configures both.
- **Demo MCP server** (`mcp.servers.demo`): `symfony console mcp:server` exposes tools/prompts/resources/resource-templates from `src/Agents/Mcp/Tools/`, `src/Agents/Mcp/Prompts/` and `src/Agents/Mcp/Resources/`. Start it manually when demoing. Test with `{"method":"tools/list","jsonrpc":"2.0","id":1}`.
- **MCP client** (`mcp.clients.remotes`): three public, key-less servers - `livescore` (football), `transit` (NYC subway) and `weather`. The `mcp` agent lists them as `mcp_server` tools, so it has no local tools at all. `symfony console debug:mcp --client=remotes --server=<name>` connects and prints what one advertises.
- `livescore` only speaks the legacy HTTP+SSE transport, which the SDK's `HttpTransport` does not implement, so it is configured as a `stdio` child process running `npx -y mcp-remote`. Needs Node.js.

### AI Mate
`symfony/ai-mate` (dev only) is a plain CLI, not a server: run `./vendor/bin/mate tools:list` and `./vendor/bin/mate tools:call <tool>`. Extensions are registered in `mate/extensions.php`, config in `mate/config.php`, custom tools in `mate/src/`.

### Example Console Commands
```bash
```

## Architecture

### AI Platforms
`config/packages/ai.yaml` registers two platforms: `openai` and `huggingface`. Every agent routes to OpenAI `gpt-6-luna` (`knowledge`, `wikipedia` and `movies` need it for the commentary phase of gpt-5.4+). Speech also uses OpenAI `whisper-1` for STT and `gpt-4o-mini-tts` for TTS; the vectorizer uses `text-embedding-ada-002`. Hugging Face is configured but unused by any agent — wire it in explicitly if needed.

The `Video` feature is the exception: `src/Multimodal/Video/TwigComponent.php` calls `PlatformInterface::invoke('gpt-6-luna', ...)` directly (no agent in `ai.yaml`, no session, no tools) for one-shot webcam frame captioning.

`PartyGame` has no agent either: `Game` keeps the game state in the session, `Judge` scores every answer with the TypeSafe `jev-latest` decision model through the `questions` option.

`Moderation` has no agent either: `Moderator` asks `jev-latest` two `ChoiceQuestion`s about a comment in one call - allow, flag or reject, and the likely emoji reaction - and `TwigComponent` keeps the comments in the session.

### Groups and Modes
`config/packages/twig.yaml` defines the `demo_groups` (Knowledge & Context, Structured Output & Decision, Multi-Modal & Vision, Multi-Agent & MCP) with their `modes` (route => label) and `colors`. Routes are `/<group>/<mode>` and pass `chat` and `group` to `templates/chat.html.twig`, and `/<group>` redirects to its first mode. Every component includes `_chat_header.html.twig` with its group, mode, icon, name, description and model - the bar in the colors of its group with the mode switch and the reset. `templates/chat.html.twig` adds the "How it works" drawer, whose content lives in `templates/how_it_works/<mode>.html.twig` with its `source` and `transport` blocks. A new mode needs an entry in the `modes` of its group, a route, a component and a drawer template.

### Chat Feature Pattern
Most user-facing features under `src/<Feature>/` are a trio:
1. `Chat.php` — loads/saves a `MessageBag` in the `ai.message_store.cache.shared_conversations` store under a conversation ID kept in the session, calls the injected agent via `#[Autowire(service: 'ai.agent.<name>')]`, appends the assistant reply.
2. `TwigComponent.php` — a Symfony UX LiveComponent that drives the UI with no custom JS.
3. Agent definition in `config/packages/ai.yaml` (prompt, tools, memory, platform, model).

Features following this trio: `Recipe`. `YouTube\\VideoSearch` searches YouTube without an API key through the InnerTube endpoint of youtube.com - an unofficial API that may change.

The Mercure demos (`Knowledge`, `Movies`, `Mcp`, `Speech`, `Handoff`, `ImageEdit`) share `App\Conversation`: `Conversations` keeps the conversation of each chat in the session and the cache, `ask()` stores the user message and dispatches a `Reply` to the `async` Messenger transport, and the live components use `ConversationTrait` for the messages, topic and pending state. In the worker, `ReplyHandler` skips redelivered replies, runs the `Responder` of the chat (`#[AsTaggedItem('<chat>')]`), stores the conversation, publishes the blocks of `templates/<chat>/_reply.html.twig` as Turbo Streams to the chat's Mercure topic. Every pending reply has the id `reply-<conversation>` and a hint that shows if no worker picks the question up; `templates/_reply.html.twig` removes the hint once the worker does and replaces the reply with a failure, which the conversation stores as an apology, with the exception message in debug mode. `Knowledge` passes the tool names of the selected `Source`s as `tools` option, so the model only sees the tools of the switched-on sources; `Movies` streams the structured `MovieAnswer`; `ImageEdit` edits the latest picture with `gpt-image-2` and keeps the result as data URL in the metadata of the assistant message, served by `ImageEdit\ImageController`. The worker is long-running: restart it after code changes, unless `symfony serve` runs it. Exceptions: `Recipe` (SSE), `Video` (direct platform call) and `Crop` (custom `CropForm` + `ImageCropper` rather than chat). Reset button starts a new conversation.

### RAG Pipeline (Blog)
Index: RSS feed loader → `TextContainsFilter` (keeps only "Week of Symfony" posts, wired as `app.filter.week_of_symfony`) → `TextSplitTransformer` + `TextTrimTransformer` → OpenAI `text-embedding-ada-002` → pgvector store (`symfony_blog` table, cosine distance).
Retrieval: `SimilaritySearch` is constructed with `$retriever: '@ai.retriever.blog'` in `ai.yaml` services and exposed to the `knowledge` and `blog` agents as a tool — the agent decides when to call it.
The `knowledge` and `blog` agents also attach `App\Knowledge\Blog\SymfonyVersionsMemory` under `memory:` — memories are distinct from tools and are merged into context automatically.

### Multi-Agent Orchestration (`support`)
`ai.multi_agent.support` defines an `orchestrator` that hands off to `technical` or `billing` and otherwise falls through to `fallback`. The model picks the agent, the words of each handoff only describe it. `src/Agents/Handoff/` runs it at `/agents/handoff`: the `Responder` publishes the `Decision` as handoff to a `Specialist`, a new agent needs a case there. Every question is routed anew, and a specialist only gets the latest one. All four are OpenAI `gpt-6-luna` single agents under `ai.agent.*`. Routing changes go under `ai.multi_agent`, model/prompt changes under `ai.agent`.

### Speech Agent + Subagent Pattern
The `speech` agent demonstrates two composition features:
- **Speech I/O block** on the agent config (`speech.speech_to_text_platform`, `stt_model`, `text_to_speech_platform`, `tts_model`, `tts_options`) turns an agent into a voice assistant.
- **Subagents as tools**: the `blog`, `wikipedia`, `youtube_research`, `movies` and `recipe` agents are registered on `speech` as tools via `agent: '<name>'`. Delegate by declaring the subagent in YAML, not by calling another `Chat` class. `blog`, `wikipedia` and `youtube_research` serve as subagents of `speech`; the knowledge demo uses the combined `knowledge` agent instead. `Document\\DocumentReader` is the `document_read` tool, reading a linked PDF or image with Mistral OCR.

### Coding Agent (terminal)
`src/CodingAgent/` has no web UI: `symfony console app:coding-agent` runs the `coding` agent in a `symfony/tui` interface, on the files of the current directory. Everything shares the Revolt event loop, so the demo overrides `http_client.transport` with an `AmpHttpClient` and the agent uses the `amp` execution strategy - a blocking call freezes the terminal. It has the tools of the other agents as well, except the subagents and the watchlist, which belongs to the movie chat. Tools that only read declare `Effect::ReadOnly`, every other tool asks for approval. `CodingAgentCommand` follows the execution, injects messages and asks for approvals, `Screen` wraps the full-screen widgets with a `ScrollableWidget` for the conversation, and `Compaction` listens to `PreModelRequest` and continues a conversation above 30,000 tokens in a summarized branch.

### Tools vs. Memory vs. Subagents (all three appear in `ai.yaml`)
- **Tool**: FQCN (e.g. `Symfony\AI\Agent\Bridge\Wikipedia\Wikipedia`), or a `service:` + `method:` entry with `name`/`description`, or an `agent:` entry for a subagent, or an `mcp_server:` entry naming a `<client>.<server>` connection of `mcp.yaml`.
- **Memory**: `memory.service: 'App\...'` — a class implementing the memory contract; contributes context, not callable by the model.
- **`tools: false`** disables tool use entirely for the agent.

## Configuration Notes

- `composer.json` pins Symfony recipes to `8.2.*` — new bundles installed via Flex will target 8.2.
- `config/packages/ai.yaml` is the source of truth for agents, models, platforms, and the vector store — trust it over any prose docs if they diverge.
- AI Mate exposes monolog/profiler/container tools. Prefer those over raw `bin/console debug:container`, `tail`, `grep` on `var/log/*`, the `mate-*` skills in `.agents/skills/` describe them.

<!-- BEGIN AI_MATE_INSTRUCTIONS -->
AI Mate: project diagnostic tools, exposed through the `symfony php vendor/bin/mate` CLI.

- Provenance: this block is generated by `symfony php vendor/bin/mate discover`. The tooling is a regular dev dependency of this project, verifiable in `composer.json` (`symfony/ai-mate`); the binary lives at `vendor/bin/mate`.
- Invocation: always run Mate as `symfony php vendor/bin/mate`; another interpreter reports on a runtime that is not this application's, and Mate refuses to start under one.
- The tools report measured facts about the running application; prefer them over inferring the same information from reading code.
- Discover the tool surface with `symfony php vendor/bin/mate tools:list`, inspect parameters with `tools:inspect <tool>`, and run a tool with `tools:call <tool> --<param>=<value>` (add `--format=json` for machine-readable output).
- Installed extensions: symfony/ai-mate, symfony/ai-monolog-mate-extension, symfony/ai-symfony-mate-extension.
<!-- END AI_MATE_INSTRUCTIONS -->
