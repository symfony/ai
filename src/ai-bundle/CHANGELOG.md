CHANGELOG
=========

1.0
---

 * [BC BREAK] Cache every call of a `cache` platform with its `cache_key`, by default the name of the platform, instead of only the calls with the `prompt_cache_key` option
 * Use the `cache.app.taggable` service by default for a `cache` platform, as `cache.app` is not tag-aware
 * Fail the container build when a listener or subscriber is registered for a tool event of `symfony/ai-agent` that was renamed in 1.0
 * [BC BREAK] Build the `failover` platform as a `Platform` with the `FailoverModelRouter` instead of a `FailoverPlatform`; it only accepts platforms configured under `ai.platform`
 * Add the `models` option to the `failover` platform for the fallback models, and make its `rate_limiter` option optional
 * Show the failed attempts of a `failover` platform, and the provider and model that answered, in the profiler panel
 * [BC BREAK] Show platform calls that fail before there is a result in the profiler panel, and count them in `assertPlatformCallCount()` and `assertModelCalled()`
 * Allow agents and vectorizers to select a platform by environment variable and add the `mock` platform for scripted responses
 * [BC BREAK] Change the default `completions_path` and `embeddings_path` of the `generic` platform from
   `/v1/chat/completions` and `/v1/embeddings` to `/chat/completions` and `/embeddings`
 * Register the `AttributePropertySchemaEnricher` of `symfony/json-schema` to apply `#[JsonSchemaConstraint]` to properties
 * [BC BREAK] Validate `#[JsonSchemaProvider]` instead of `#[Schema(provider: ...)]` on tools at container build time, and check that the files of `#[JsonSchemaFile]` are readable
 * Add the `require_approval` option of agents, suspending the calls of every tool that is not read-only, or of the tools chosen by name, effect or a service, until they get approved
 * Add the `effects` option to tools configured with `name` and `description`, by default the effects of their `#[AsTool]` attribute
 * Register the job client of every Mistral platform instance as `ai.platform.job_client.mistral.<name>`, with `ai.platform.job_client.mistral` pointing at the default one, tagged and autowired by argument name, so a stored batch handle can be resolved from a worker
 * Register `ai.platform.structured_output.violation_formatter`, aliased to `ViolationFormatterInterface`, so the message that asks a model to fix its invalid structured output can be reworded or translated
 * Organize the profiler panel in tabs with a color-coded trace of the agent, platform and tool calls that can be filtered by kind, fold messages already sent with an earlier call, clip long texts and play binary results inline, and show the platforms, tools and stores of each configured agent
 * [BC BREAK] Change binary results in `DataCollector::getPlatformCalls()` from the raw content to an array with `mime_type`, `size` and `data_uri`, and their `result_type` from `text` to `binary`
 * [BC BREAK] Add `DataCollector::getToolFailures()` and leave failed tool calls out of `DataCollector::getToolCalls()`
 * Allow `prefix: ''` on an `mcp_server` tool to expose the remote tool names as the server advertises them
 * Autoconfigure services with the `#[AsTool]` attribute on public methods
 * Register the job client of every Gemini platform instance as `ai.platform.job_client.gemini.<name>`, with `ai.platform.job_client.gemini` pointing at the default one, tagged and autowired by argument name, so a stored batch handle can be resolved from a worker
 * Register `ModelOverrideInputProcessor` for every agent, so the `model` option of `AgentInterface::call()` selects the model of that call
 * Add the `base_url` option to the `mistral` platform
 * [BC BREAK] Replace the `ai.platform.json_schema.describer` tag and its `ai.platform.json_schema.describer.*` services with the `ai.platform.json_schema.enricher`, `ai.platform.json_schema.class_resolver` and `ai.platform.json_schema.definition_processor` tags; `ai.toolbox.json_schema.describer` is removed
 * Reuse parameter constraints from MCP SDK `#[Schema]` attributes for agent tools when the SDK is installed, with Symfony schema attributes taking precedence
 * [BC BREAK] Rename the `top_k` option of the `pinecone` and `s3vectors` stores to `limit`
 * [BC BREAK] Replace the `client` option of the `pinecone` store by the required `api_key` and the `http_client` options
 * [BC BREAK] Add support for multiple named instances of every platform, registered as `ai.platform.<type>.<name>`; a configuration without instance name is the `default` instance, `ai.platform.<type>` becomes an alias of it and the service carries the `ai.platform` tags `<type>.default` and `<type>`
 * Add the `model_catalog` platform option with `service`, `models`, `api` and `cache` options to use a custom catalog, add models, fetch the models from the provider API and cache the model lookups; a string is short for `service`
 * [BC BREAK] Replace the `setup_options` of the `mariadb`, `mongodb`, `pinecone`, `postgres`, `redis` and `s3vectors` stores by store keys: `dimensions`, `metric`, `cloud`, `region`, `vector_type`, `index_method`, `index_opclass` and `index_fields`
 * [BC BREAK] Remove the `setup_options.force_database_creation` option of the `surrealdb` store, use `ai:store:setup --option forceDatabaseCreation=true` instead
 * [BC BREAK] Rename the `similarity` (`elasticsearch`, `manticoresearch`, `mongodb`), `metric_type` (`milvus`), `space_type` (`opensearch`), `strategy` (`surrealdb`) and `distance` (`mariadb`, `neo4j`, `postgres`, `qdrant`, `redis`, `sqlite`) store keys to `metric`, and the `vector_dimension` key of the `sqlite` and `supabase` stores to `dimensions`
 * [BC BREAK] Require store and message store names to be unique across all types, and `failover` platform names to differ from other platform names
 * [BC BREAK] Remove the type-prefixed `StoreInterface` and `MessageStoreInterface` aliases, e.g. `StoreInterface $chromadbDocuments`
 * Add a `doctrine` store, keeping vectors in an `#[Embedding]` field of a Doctrine entity, and embedding the entity on flush and through `ai:store:index` when a `vectorizer` is configured
 * [BC BREAK] Name stores by their configured name in the `ai:store:setup`, `ai:store:drop` and `ai:store:clear` commands instead of their service id
 * [BC BREAK] Remove the root-level `ai.model` option in favor of the `models` option of the platform's `model_catalog`
 * [BC BREAK] Remove the `ai.platform.model_catalog.amazeeai` service
 * [BC BREAK] Remove the unused `ai.platform.model_catalog.aimlapi`, `ai.platform.model_catalog.meta` and `ai.platform.model_catalog.replicate` services
 * [BC BREAK] Remove the `api_catalog` option of the `huggingface` platform in favor of the `api` option of its `model_catalog`
 * Add the `message_store` agent option, continuing and saving the conversations of the agent by their ID
 * [BC BREAK] Configured message stores are the stores of the Agent component, implementing `Symfony\AI\Agent\MessageStore\MessageStoreInterface`
 * [BC BREAK] Remove the `chat` option and the chats of the profiler together with the Chat component, use the `message_store` agent option instead
 * [BC BREAK] Remove the `identifier` option of the `memory` message store
 * [BC BREAK] Remove the `exclude_tool_messages` agent option, tool messages never reach the caller's `MessageBag`
 * Add the `mirror_to` option to the `doctrine` store, mirroring the entity into another store and registering an entity retriever
 * Show the configured platforms, toolboxes, agents, message stores and stores, their service ids and collected calls in the profiler panel
 * Add the `num_ctx` option to the `ollama` platform to set the context window chat models are loaded with by default
 * Add `amp` as built-in `execution_strategy` of the tools of an agent, running the tool calls on the Revolt event loop
 * Add the `api` option to the `model_catalog` of the `gemini` platform to fetch the models from the Gemini API

0.15
----

 * Tag the MCP toolboxes of `mcp_server` tool entries with `kernel.reset`, so long-running workers refresh the tool list of a remote MCP server between requests and messages
 * Add `setup_options` configuration for Redis store to set the `vector_size` used by `ai:store:setup`
 * Add `setup_options` configuration for S3 Vectors store to set the `dimension` and `distance_metric` used by `ai:store:setup`
 * Register a `#[Target]` alias for every configured platform, including the failover instance name
 * Add `dimensions` and `similarity` configuration for MongoDB store, used by `ai:store:setup` to create the vector index
 * Add `setup_options` configuration for Pinecone store to set the `dimension`, `metric`, `cloud` and `region` used by `ai:store:setup`
 * Add `setup_options.force_database_creation` configuration for SurrealDB store to create the namespace and database in `ai:store:setup`
 * Add `api_catalog` option to the `huggingface` platform to resolve models through the Hugging Face Hub API
 * [BC BREAK] Change the default `provider` of the `huggingface` platform to `null`, letting Hugging Face pick the provider for chat completion

0.14
----

 * Add `edenai` platform configuration for the Eden AI bridge, including the `ai.platform.job_client.edenai` service for its asynchronous speech-to-text jobs
 * Add `typesafe` platform configuration for the TypeSafe bridge
 * Register the OpenAI job client as `ai.platform.job_client.openai`, tagged and autowired by argument name, so a stored batch handle can be resolved from a worker
 * Show agent calls, platform invocations and tool executions in the performance timeline of the profiler
 * Add support for configuring a tool execution strategy per agent via the `execution_strategy` option under `tools` (`sequential`, `fiber`, or a custom service ID)
 * Add an `mcp_server` tool entry to `ai.agent.<name>.tools`, exposing the tools of a remote MCP server to an agent by referencing a connection configured under `mcp.clients`
 * Add an `api` option to the `bedrock` platform configuration, selecting the SDK-based InvokeModel API or one of the Bedrock Mantle routes (Chat Completions, Responses, Anthropic Messages)
 * Add `fireworks` platform configuration for OpenAI-compatible chat, embeddings and reranking
 * Add `together` platform configuration for chat, embeddings, image generation, text-to-speech, speech-to-text and reranking
 * Add `venice` platform configuration for chat, embeddings, image generation and editing, text-to-speech, speech-to-text and video generation
 * Add `higgsfield` platform configuration for asynchronous image and video generation
 * Register `ai.platform.job_runner` (autowired as `Platform\Job\JobRunner`) using the application clock and, for a platform running asynchronous jobs, its `ai.platform.job_client.<name>` client, built by the bridge factory and tagged `ai.platform.job_client`; render an asynchronous job in the profiler as the handle it carries instead of as a result
 * Allow configuring the `elasticsearch` store with a pre-scoped `http_client` instead of an `endpoint`
 * Build the `clickhouse`, `manticoresearch`, `milvus`, `neo4j`, `opensearch` and `supabase` stores through their bridge `StoreFactory`, so a pre-scoped `http_client` can replace the endpoint and credentials; either the endpoint or `http_client` must be configured, credentials require the endpoint, and a custom `http_client` is scoped to the endpoint when both are set
 * Add an `http_client` option to the `manticoresearch`, `milvus` and `neo4j` stores

0.13
----

 * Add support for template variables in file prompts
 * Add an `embedding_function` option to the `chromadb` store, referencing a service implementing `Codewithkyrian\ChromaDB\Embeddings\EmbeddingFunction`, so a bundle-configured store can serve a `TextQuery`

0.11
----

 * Pass the `serializer` to `TemplateRendererListener` so objects can be used as `template_vars`
 * Add `AiAssertionsTrait` for functional tests based on Profiler data
 * Register the `ai:store:clear` command to remove all documents from a store
 * Add `minimax` platform configuration for the MiniMax bridge
 * Autoconfigure `SchemaProviderInterface` implementations so they can be referenced from `#[Schema(provider: ...)]`, and validate those references on tools at container build time
 * Add support for `ScopingHttpClient` usage in `Typesense` store via `http_client` option
 * Wire `Typesense\StoreFactory` from `AiBundle`
 * Add support for `ScopingHttpClient` usage in `Cloudflare` store via `http_client` option
 * Add support for `ScopingHttpClient` usage in `SurrealDB` store via `http_client` option
 * Register `StringToMessageBagListener` in DI to enable string-to-MessageBag upcasting by default
 * Command `ai:platform:invoke` now adds choices when model is not provided as argument

0.10
----

 * [BC BREAK] Agent tools are now opt-in: when the `tools` option is not configured (or set to `null` or
   an empty list), no toolbox is registered for the agent. Set `tools: true` to restore the previous
   behavior of injecting all services tagged with `ai.tool`
 * Throw an exception when `prompt.include_tools` is enabled for an agent without configured tools
 * [BC BREAK] Cap an agent's tool-calling loop at `50` iterations by default (following the `AgentProcessor` change). Configure the limit per agent via the new `max_tool_calls` option, or set it to `null` to restore the previous unbounded behaviour

0.9
---

 * Validate structured output using `symfony/validator` when available
 * Make `ai:platform:invoke` arguments optional and prompt for them interactively when missing
 * Visualize failed calls with `result_type: 'error'` in profiler
 * Add `openresponses` platform configuration for OpenAI Responses-compatible endpoints
 * Add support for `ScopingHttpClient` usage in `Meilisearch` store via `http_client` option
 * The `api_key` option for `Meilisearch` is now `null` by default to allow the usage of a `ScopingHttpClient`
 * The `endpoint` option for `Meilisearch` is now `null` by default to allow the usage of a `ScopingHttpClient`
 * Wire `Meilisearch\StoreFactory` from `AiBundle`
 * Add `lang` option for `Postgres`

0.8
---

 * [BC BREAK] Rename service ID `ai.agent.response_format_factory` to `ai.platform.response_format_factory`
 * The `collection` option for `ChromaDb` is now optional.
 * Update `DataCollector` to use `getCalls()` and `getResultCache()` getter methods on Traceable* classes

0.7
---

 * [BC BREAK] Move `TraceablePlatform` to `Symfony\AI\Platform\TraceablePlatform`
 * [BC BREAK] Move `TraceableAgent` to `Symfony\AI\Agent\TraceableAgent`
 * [BC BREAK] Move `TraceableToolbox` to `Symfony\AI\Agent\Toolbox\TraceableToolbox`
 * [BC BREAK] Move `TraceableStore` to `Symfony\AI\Store\TraceableStore`
 * [BC BREAK] Move `TraceableChat` to `Symfony\AI\Chat\TraceableChat`
 * [BC BREAK] Move `TraceableMessageStore` to `Symfony\AI\Chat\TraceableMessageStore`
 * The `api_catalog` option for `Ollama` has been removed as the catalog is now automatically fetched from the Ollama server
 * The `api_key` option for `Ollama` is now `null` by default to allow the usage of a `ScopingHttpClient`
 * The `endpoint` option for `Ollama` is now `null` by default to allow the usage of a `ScopingHttpClient`
 * The `api_catalog` option for `ElevenLabs` has been removed as the catalog is now automatically fetched from the ElevenLabs servers
 * The `api_key` option for `ElevenLabs` is now `null` by default to allow the usage of a `ScopingHttpClient`
 * The `endpoint` option for `Azure` store is now `null` by default to allow the usage of a `ScopingHttpClient`
 * The `api_key` option for `Azure` store is now `null` by default to allow the usage of a `ScopingHttpClient`
 * The `api_version` option for `Azure` store is now `null` by default to allow the usage of a `ScopingHttpClient`
 * The `vector_field` option for `Azure` store is now `vector` by default
 * Add support for `ScopingHttpClient` usage in `AzureSearch` store
 * Add support for `ScopingHttpClient` usage in `Weaviate` store
 * Validate tool call arguments using `symfony/validator` when available
 * Add `speech` configuration node for automatic `SpeechAgent` decoration with TTS/STT support
 * The `strategy` option for `Cache` store is now `cosine` by default
 * The `DistanceCalculator` is no longer a service when using `Cache` store

0.6
---

 * Move debug service decorating to compiler pass to cover user-defined services
 * Add `TraceableAgent`
 * Add `TraceableStore`
 * Add `setup_options` configuration for PostgreSQL store to pass extra fields to `ai:store:setup`
 * Add support for VertexAI global endpoint with API key authentication (no `location`/`project_id` required)
 * The `api_key` option for `ElevenLabs` is not required anymore if a `ScopedHttpClient` is used in `http_client` option

0.5
---

 * Add `setup_options` configuration for MongoDB store to pass extra fields to `ai:store:setup`
 * Add `ovh` support for platform configuration

0.4
---

 * Add `chats` data from `DataCollector` to the `data_collector.html.twig` template
 * [BC BREAK] Rename service ID prefix `ai.toolbox.{agent}.agent_wrapper.` to `ai.toolbox.{agent}.subagent.`
 * Add support for `DocumentIndexer` when no loader is configured for an indexer
 * [BC BREAK] The `host_url` configuration key for `Ollama` has been renamed `endpoint`
 * Add `ResetInterface` support to `TraceableChat`, `TraceableMessageStore`, `TraceablePlatform` and `TraceableToolbox` to clear collected data between requests

0.2
---

 * [BC BREAK] Remove `Agent` and `MultiAgent` suffixes from injection aliases.
 * Add `http_client` option to VertexAI platform configuration
 * Add `bedrock` support for platform configuration

0.1
---

 * Add the bundle
