# Symfony AI - Demo Application

Symfony application demoing Symfony AI components.

## Examples

![demo.png](demo.png)

## Requirements

What you need to run this demo:

* Internet Connection
* Terminal & Browser
* [Git](https://git-scm.com/) & [GitHub Account](https://github.com)
* [Docker](https://www.docker.com/) with [Docker Compose Plugin](https://docs.docker.com/compose/)
* Your Favorite IDE or Editor
* An [OpenAI API Key](https://platform.openai.com/docs/api-reference/create-and-export-an-api-key)
* [Node.js](https://nodejs.org/) - only for the MCP example: one of its three servers speaks the
  legacy HTTP+SSE transport and is reached through `npx mcp-remote`

## Technology

This small demo sits on top of following technologies:

* [PHP >= 8.4](https://www.php.net/releases/8.4/en.php)
* [Symfony 8.2 incl. Twig, Asset Mapper & UX](https://symfony.com/)
* [Bootstrap 5](https://getbootstrap.com/docs/5.0/getting-started/introduction/)
* [OpenAI's GPT & Embeddings](https://platform.openai.com/docs/overview)
* [PostgreSQL with pgvector](https://github.com/pgvector/pgvector)
* [Symfony Messenger](https://symfony.com/doc/current/messenger.html) & [Mercure](https://mercure.rocks/)
* [FrankenPHP](https://frankenphp.dev/)

## Setup

The setup is split into three parts, the Symfony application, the OpenAI configuration, and initializing PostgreSQL.

### 1. Symfony App

Checkout the repository, install the dependencies and start the server:

```shell
git clone git@github.com:symfony/ai-demo.git
cd ai-demo
composer install
symfony serve -d
```

Now you should be able to open https://localhost:8000/ in your browser,
and the chatbot UI should be available for you to start chatting.

`symfony serve` also starts the workers configured in `.symfony.local.yaml`: the Docker environment
with PostgreSQL and a Mercure hub, and the Messenger worker - the knowledge, movie, MCP,
speech, handoff and image editing demos answer in that worker and push their progress to the browser via the hub. Without the Symfony CLI, run
`docker compose up -d` and `bin/console messenger:consume async` yourself.
The updates are public, so every subscriber of the hub receives them - fine for a local demo, but in
production, publish them as [private updates](https://symfony.com/doc/current/mercure.html#authorization).

> [!NOTE]
> You might have to bypass the security warning of your browser with regard to self-signed certificates.

### 2. OpenAI Configuration

For using GPT and embedding models from OpenAI, you need to configure an OpenAI API key as environment variable.
This requires you to have an OpenAI account, create a valid API key and set it as `OPENAI_API_KEY` in `.env.local` file.

```shell
echo "OPENAI_API_KEY='sk-...'" > .env.local
```

Verify the success of this step by running the following command:

```shell
symfony console debug:dotenv
```

You should be able to see the `OPENAI_API_KEY` in the list of environment variables.

### 3. PostgreSQL Vector Store Initialization

[PostgreSQL with pgvector](https://github.com/pgvector/pgvector) is used to store embeddings of the chatbot's context.

To initialize the vector store, you need to run the following command:

```shell
symfony console ai:store:setup blog
symfony console ai:store:index blog -vv
```

Now you should be able to retrieve documents from the store:

```shell
symfony console ai:store:retrieve blog "Week of Symfony"
```

The movie chat keeps its movies in a Doctrine entity, and its embedding in a `vector` column of the
same table. Create the table and load the movies from the Markdown files in `fixtures/movies/`.
The embedding listener of the Doctrine store embeds them when the fixtures are flushed:

```shell
symfony console doctrine:migrations:migrate
symfony console doctrine:fixtures:load
symfony console ai:store:retrieve movies "dreams within dreams"
```

To embed all movies again, for example after changing the embedding model, run
`symfony console ai:store:index movies`.

**Don't forget to set up the project in your favorite IDE or editor.**

## Testing

```shell
vendor/bin/phpunit                  # unit and integration tests
vendor/bin/phpunit --testsuite e2e  # end-to-end tests in a real browser
```

### End-to-End Tests

The `e2e` suite uses [Symfony Panther](https://github.com/symfony/panther) to click through all eleven
use cases and assert the Symfony AI panel of the profiler for the very request that called the agent -
except for the use cases answered by the Messenger worker, which are asserted on the page only.
Every test calls an AI platform for real, which costs money and takes time - the suite is therefore
excluded from the default one, and meant to be run locally.

Next to the setup above, it needs:

* **Chrome or Chromium** with a matching `chromedriver`, which `vendor/bin/bdi detect drivers`
  downloads into `drivers/`. If only a Snap or Flatpak Chromium is installed, point Panther at it
  with `PANTHER_CHROME_BINARY` in `.env.test.local`.
* **API keys** in `.env.local`, or exported in your environment - a test is skipped when the key of
  its use case is missing: `OPENAI_API_KEY` for nine of them, `HUGGINGFACE_API_KEY` for the image
  cropping, `MISTRAL_API_KEY` for the document OCR.
* **ffmpeg** (optional) to convert the audio fixture for the fake microphone of the speech use case.
* **The Mercure hub** of the Docker environment for the use cases answered by the Messenger worker -
  their tests start their own worker, since Panther's web server does not.

The blog store does not need to be indexed beforehand: `StoreTest` drives the indexing pipeline
through the console commands.
`MoviesTest` loads the movie fixtures when the table is empty. All of them skip themselves when the
database is not running.

Panther boots the application in the **dev** environment, because the profiler - and with it the
Symfony AI panel - only collects data with `kernel.debug` enabled. The web server therefore reads
the real API keys from `.env.local` itself. Chrome fakes camera and microphone, so the video and
speech use cases run without a human in front of the screen.

```shell
vendor/bin/phpunit --testsuite e2e --filter KnowledgeTest # a single use case
PANTHER_NO_HEADLESS=1 vendor/bin/phpunit --testsuite e2e  # watch the browser
```

Screenshots of failing tests are written to `var/error-screenshots/`.

## Functionality

* The chatbot application is a simple and small Symfony 8.2 application.
* The UI is coupled to a [Twig LiveComponent](https://symfony.com/bundles/ux-live-component/current/index.html), that integrates different `Chat` implementations on top of the user's session.
* The demos are grouped by what they show, and the bar of every group switches between its modes:
  * **Knowledge & Context** - one agent answering from the sources you switch on: the Symfony blog (RAG),
    Wikipedia, YouTube videos found by a keyless search, and documents read with OCR. Every source brings its
    tools, and each call gets only the tools of the sources switched on.
  * **Structured Output & Decision** - cooking recipes and movie recommendations as typed PHP objects, a party
    game judged by a decision model, and comment moderation with the same model.
  * **Multi-Modal & Vision** - webcam captioning, smart image cropping, and image editing with `gpt-image-2`.
  * **Multi-Agent & MCP** - a chat drawing its tools from remote MCP servers, a voice assistant that delegates to
    the blog, Wikipedia, YouTube, movie and recipe agents as subagents, and a support desk that hands every question
    off to a specialist.
* "How it works" opens a drawer next to every demo, with the components, config and code behind it.
* The answer of an agent reaches the browser in one of two ways:
  * **Server-sent events** - the recipe demo streams the recipe in a second request, as Turbo Streams.
  * **Mercure** - the knowledge demo hands the question to a Messenger worker, which pushes every step of
    its research to the browser via a Mercure hub: the model's commentary on what it is about to look
    up, each tool call, and the answer as it is written. The movie demo streams its structured answer the
    same way, as partial objects: the tool calls of the agent, then the text and the movie cards as they
    are generated. The MCP demo pushes the calls of its remote tools and the answer, the speech demo the progress of transcribing, answering
    and reading the answer out loud, the handoff demo the chosen specialist and its answer, and the image editing demo the edited picture.
* You can reset the chat context with the `Reset` button in the bar of every demo.
* You find the four groups in the upper navbar.

### Coding Agent

A coding agent for the terminal, working on the files of the directory you start it in:

```shell
symfony console app:coding-agent
```

* It reads files on its own, and asks before it writes or deletes one.
* It also has the tools of the other demos: the blog, Wikipedia, YouTube, documents, movies and the remote MCP servers.
* Messages you send while it works reach it with its next request to the model.
* Long conversations continue in a branch, which starts with a summary of the older messages.
* <kbd>PgUp</kbd> and <kbd>PgDn</kbd>, the arrow keys, or the mouse wheel in most terminals, scroll the conversation.
* <kbd>Esc</kbd> cancels the running answer, or quits when the agent is idle.

> [!WARNING]
> The agent reads the files of the current directory and calls external services without asking. A malicious file or web
> page can trick it into sending file contents to such a service, so don't start it in a directory with sensitive data.

### MCP

Demo MCP server exposing a `current-time` tool and a **Movies** MCP App — an interactive HTML UI (`#[AsMcpApp]`)
that renders the movie collection as a searchable grid in hosts supporting [MCP Apps](https://github.com/modelcontextprotocol/ext-apps).

To add the server, add the following configuration to your MCP Client's settings, e.g. your IDE:
```json
{
    "servers": {
        "symfony": {
            "command": "php",
            "args": [
                "/your/full/path/to/bin/console",
                "mcp:server"
            ]
        }
    }
}
```

#### Testing the MCP Server

You can test the MCP server by running the following command to start the MCP client:

```shell
symfony console mcp:server
```

**With plain JSON RPC requests**

Then, you can initialize the MCP session with the following JSON RPC request:

```json
{ "jsonrpc": "2.0", "id": 1, "method": "initialize", "params": { "protocolVersion": "2024-11-05", "capabilities": {}, "clientInfo": { "name": "demo-client", "version": "dev" } } }
```

And, to request the list of available tools:

```json
{ "jsonrpc": "2.0", "id": 2, "method": "tools/list" }
```

**With MCP Inspector**

For testing, you can also use the [MCP Inspector](https://modelcontextprotocol.io/docs/tools/inspector):

```shell
npx @modelcontextprotocol/inspector php bin/console mcp:server
```

Which opens a web UI to interactively test the MCP server.

## AI Mate - Development CLI

[Symfony AI Mate](https://github.com/symfony/ai-mate) is a command-line assistant that gives coding
agents Symfony-specific knowledge about this application. There is no server to start: the agent
runs `vendor/bin/mate` like any other command.

### Installation & Setup

**This demo is already configured!** For new projects you can set up AI Mate as follows:

```shell
# Install AI Mate
composer require --dev symfony/ai-mate

# Initialize configuration
vendor/bin/mate init

# Discover available tools
vendor/bin/mate discover
```

`mate init` writes the instructions your agent reads (a managed block in `AGENTS.md`, and an import of
it in `CLAUDE.md` if you have one). `mate discover` installs the skills into `.agents/skills/`, with
a mirror in `.claude/skills/`. No client-specific configuration file is involved.

### Running Tools

```shell
vendor/bin/mate tools:list                            # what is available
vendor/bin/mate tools:inspect symfony-ai-features     # parameters and JSON input schema
vendor/bin/mate tools:call symfony-ai-features        # run it
vendor/bin/mate tools:call symfony-profiler-list --limit=1
```

### Custom Capability Example

This demo includes a **`symfony-ai-features`** tool (see `mate/src/SymfonyAiFeaturesTool.php`) that analyzes the project's
AI configuration and reports all available platforms, agents, tools, stores, and packages.

**Try it in your coding agent:**

> "Which Symfony AI features are available in this demo?"
>
> "What AI agents are configured in this project?"
>
> "Show me all the Symfony AI tools and their configuration"
>
> "What is the current PHP version used in this project?"
>
> "Is the php extension intl installed?"

The agent will call `symfony-ai-features` and the other Mate tools to answer from the project
itself rather than from reading the code.

### Creating Custom Tools

Add a class with a public method carrying `#[MateTool]` under `mate/src/`, then run
`composer dump-autoload` and verify with `vendor/bin/mate tools:list`. See the
[AI Mate documentation](https://symfony.com/doc/current/ai/components/mate.html) for detailed guides.
