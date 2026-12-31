CHANGELOG
=========

1.0
---

 * Add `ToolCallMessage::isError()` and `withIsError()`, preserving the status through message serialization
 * Include `isError` in `MessageBagCacheKeyGenerator` cache keys even when `false`, causing a one-time cache miss for existing conversations with tool calls
 * Add `ModelCatalog\ApiExceptionConverter` to convert the exceptions of the HTTP client in a model catalog, telling a rate limit or a server error from other errors
 * [BC BREAK] Throw the exceptions of the platform instead of those of the HTTP client in the job clients, `Bridge\Bedrock\BedrockClient` and `Bridge\Replicate\Client::get()`, and instead of a `\JsonException` in `Job\JobHandle::toString()`
 * Add `Result\HttpExceptionConverter` to convert the exceptions of the HTTP client in classes that call an API
 * Add `Exception\ErrorCodeAwareInterface` with machine readable codes to the platform exceptions
 * Add the `missing_properties_only` option to ask only for the properties that an object given as `response_format` is still missing
 * [BC BREAK] Add argument `$context` to `StructuredOutput\ResponseFormatFactoryInterface::create()`
 * Add `prepend()` and `append()` to `Result\Stream\DeltaEvent` and `append()` to `Result\Stream\CompleteEvent`, for a stream listener to emit deltas of its own to the listeners after it and to the consumer
 * Add `MessageBag::branch()`, `getParent()`, `withParent()`, `getContinuation()` and `withContinuation()`, and `Message\BranchPoint`, to continue a conversation in a new one, kept by the `MessageBagNormalizer`
 * Add `ToolCall::delegate()`, `withDelegation()` and `getDelegation()` for a tool call that waits for the suspended tool calls of a subagent, kept by the `MessageNormalizer`
 * Add `MessageBag::withDecidedToolCalls()`, deciding with a callback on the suspended and started tool calls of a conversation and of its subagents
 * Add `AssistantMessage::getToolRound()` and `withToolRound()` for the number of the tool calling round within its turn, kept by the `MessageNormalizer`
 * Open every streamed thinking block with a `ThinkingStart` and close it with a `ThinkingComplete`, also for providers that start a block with a `ThinkingDelta` or end it without a completion
 * [BC BREAK] Honor the Serializer's `#[SerializedName]` attribute in the JSON Schema `Factory` and the structured output `Serializer`
 * [BC BREAK] Remove the `#[Schema]` attribute in favor of `#[JsonSchemaConstraint]` of `symfony/json-schema`, `#[JsonSchemaProvider]` and `#[JsonSchemaFile]`
 * Add the `#[JsonSchemaProvider]` attribute to merge the fragment of a `SchemaProviderInterface` into the schema of a parameter or property
 * Add the `#[JsonSchemaFile]` attribute to merge the schema of a JSON file into the schema of a parameter or property
 * Apply the `#[JsonSchemaConstraint]` attribute of `symfony/json-schema` to properties by default
 * Add the `validate_response` option to validate structured output against validation groups or a `GroupSequence`, or to skip the validation with `false`
 * Add the `validation_retries` option to hand the violations of structured output back to the model and let it answer again, with the message built by a `StructuredOutput\Validator\ViolationFormatterInterface`, `ViolationFormatter` by default
 * Add `Result\DeferredResult::getOptions()`
 * Add `getProviderCode()` and `getErrorType()` to `BadRequestException`, read from the error body by `HttpStatusErrorHandlingTrait`, so a provider error that is worth a retry (e.g. Groq's `tool_use_failed`) can be told apart without parsing the message
 * Add `Capability::OUTPUT_VIDEO`
 * Add `Result\ToolCallState` and the state of a `Result\ToolCall`, with `suspend()`, `approve()`, `reject()` and `fulfill()` returning a copy in the new state, kept by `Serializer\MessageNormalizer`; a tool call without an id cannot be suspended
 * Add `ToolCall::getRequestedArguments()`, keeping the arguments of the model when `approve()` replaces them
 * Add `ToolCall::start()`, `isStarted()` and `getStartToken()`, moving an approved tool call to `ToolCallState::Started` before it gets executed; a started call can only be rejected or fulfilled
 * Add `Message\ToolCallRound`, telling which tool calls of an assistant message are answered, and `MessageBag::getToolCallRound()` and `getOpenToolCalls()` to find the tool calls a stored conversation waits for
 * Add `MessageBag::withToolCall()`, replacing a tool call by its id, and `AssistantMessage::withToolCalls()`, replacing the tool calls by their position
 * Add `MessageBag::withAnsweredToolCalls()` answering tool calls a later message left behind with a text telling their state
 * Add the status code and the request URL, without its query and credentials, to the message of the exceptions `HttpStatusErrorHandlingTrait` throws
 * Throw a `BadRequestException` on HTTP 422 in `HttpStatusErrorHandlingTrait` and read the `detail` of FastAPI error bodies, which Mistral sends for validation errors
 * Accept strings and `Stringable` objects in the constructor of `Message\Content\Collection`, wrapped into `Text`
 * Add the `Decision\Question\*` and `Decision\Answer\*` classes, moved from the Decision bridge
 * Add the `questions` option and `Capability::DECISION` for decision models: the contract normalizes the questions with `Contract::createQuestionsOption()`, and a model without the capability throws `MissingModelSupportException::forDecision()`
 * [BC BREAK] Build `Contract\JsonSchema\Factory` on the `symfony/json-schema` component; the `Contract\JsonSchema\Describer` and `Contract\JsonSchema\Subject` namespaces are removed in favor of the component's property schema enrichers, class schema resolvers and definition processors
 * Add `Contract\JsonSchema\ParametersSchemaFactoryInterface`, describing the arguments of a tool, and `Contract\JsonSchema\PropertiesSchemaFactoryInterface`, describing a structured output class, both implemented by `Contract\JsonSchema\Factory`; `ResponseFormatFactory` accepts any `PropertiesSchemaFactoryInterface`
 * Add `Contract\JsonSchema\Enricher\SchemaAttributeEnricher` and `Contract\JsonSchema\Enricher\ValidatorConstraintsEnricher`, replacing `SchemaAttributeDescriber` and `ValidatorConstraintsDescriber`
 * [BC BREAK] Pass provider-specific invocation options under `PlatformOptions::PROVIDER_OPTIONS`, other options than the ones of `PlatformOptions` on the top level throw an `InvalidArgumentException`; options in a model name are nested automatically
 * Add `PlatformOptions::TEMPERATURE`, translated by the bridges of language models, `PlatformOptions::LANGUAGE`, translated by the speech-to-text and text-to-speech bridges, and `PlatformOptions::STREAM`, `TOOLS`, `RESPONSE_FORMAT`, `QUESTIONS` and `PROVIDER_OPTIONS`
 * Add `PlatformOptions::toProviderOptions()` translating the invocation options into the ones of a provider, `PlatformOptions::nest()` and `PlatformOptions::merge()`
 * Add `Test\ModelClientOptionsTestCase` and `Test\SpeechModelClientOptionsTestCase` checking how a model client sends the canonical options
 * Add the serving provider to `InvocationEvent` and `ResultEvent`, as `ResultConvertedEvent` and `ResultErrorEvent` already have it, so a listener can attribute these events to the provider serving the call
 * Stream the string answers of `Test\MockPlatformFactory` word by word when the invocation has the `stream` option
 * Add `PlatformOptions::HTTP_OPTIONS`, the options of the HTTP request sent to the provider for a single invocation, like `timeout` or `max_duration`, supported by every model client calling its provider over HTTP
 * Add a `$phase` argument and `getPhase()` to `Message\Content\Text`, `Result\TextResult` and `Result\Stream\Delta\TextDelta`, so the phase a provider tagged a text with survives into the next turn
 * Add `Serializer\MessageNormalizer` and `Serializer\MessageBagNormalizer` for persisting messages and message bags losslessly, including ids, metadata and all content types; objects in the metadata keep their type, the platform's token usage and finish reason are handled directly and other objects are handed to the serializer; `addedAt` is derived from the message id instead of the time of normalization
 * Add the `Serializer\MessageNormalizer::TRUSTED_DATA` context option, passed by the message stores, for `MessageNormalizer` and `MessageBagNormalizer` to restore templates and metadata objects other than the platform's token usage and finish reason; without it, they are rejected
 * Add `MessageBag::forId()`, taking strings as user messages, and `MessageBag::withId()`
 * [BC BREAK] Add a conditional return type to `MessageBag::latestAs()`, letting static analysis infer the message class from the given role; custom `MessageInterface` implementations are not returned anymore
 * Add `Result\CommentaryResult`, `Message\Content\Commentary` and the `Result\Stream\Delta\CommentaryStart`, `CommentaryDelta` and `CommentaryComplete` deltas for narration a model emits next to its answer
 * Add `ObjectResult::getText()` holding the JSON the model answered with, which `Message::ofAssistant()` maps to text
 * [BC BREAK] Make `MessageBag` immutable: remove `add()`, `prepend()` and `removeSystemMessage()` in favor of `with()`, `withSystemMessage()` and `withoutSystemMessage()`, `replace()` returns a copy, and copies no longer share their metadata
 * Add `CachedModelCatalog` decorator that caches the lookups of any `ModelCatalogInterface`, so API-based catalogs (e.g. the Ollama bridge) can persist resolutions across requests
 * Add `InMemoryModelCatalog` holding a fixed list of models, e.g. to put configured models in front of another catalog with `CompositeModelCatalog`
 * Add `Tool\Effect` and an `$effects` argument, `getEffects()` and `isReadOnly()` to `Tool\Tool`
 * Add a `$type` argument and `getType()` to `Result\Stream\Delta\ThinkingStart`, `Result\Stream\Delta\ThinkingDelta`, `Result\Stream\Delta\ThinkingComplete` and `Result\ThinkingResult`, holding the type of the reasoning entry (`summary_text` or `reasoning_text`)
 * [BC BREAK] Throw an `Exception\TransportException` instead of the `TransportExceptionInterface` of the HTTP client when a provider can't be reached or the connection is lost, also while streaming
 * [BC BREAK] Throw an exception of the platform instead of the other exceptions of the HTTP client or a `\JsonException` when a provider answers with an error status or a body that can't be decoded

0.15
----

 * Remove `Test\InMemoryPlatform` in favor of `Test\MockPlatformFactory::createPlatform()`
 * Add an optional class argument to `DeferredResult::asObject()`, asserting the structured output is an instance of that class and letting static analysis infer it as the return type
 * Add `Exception\RetryableExceptionInterface`, implemented by `ServerException` and `RateLimitExceededException`, so a consumer wiring platform calls into a queue with a retry policy can tell a transient failure from a permanent one without enumerating every exception class itself
 * Add `PlatformOptions::MAX_OUTPUT_TOKENS`, a canonical output token limit that the Anthropic, Bedrock (Claude and Nova), Gemini, Vertex AI, Mistral and generic completions bridges translate to their own field; an explicit provider-specific limit like `max_tokens` still wins, and `Claude` now sets its default of 1000 tokens through the canonical option

0.14
----

 * Add the Eden AI bridge, covering the gateway's OpenAI-compatible chat and embeddings endpoints and its expert models: OCR, document parsing, text-to-speech, asynchronous speech-to-text, image analysis and image generation
 * Add the TypeSafe bridge, evaluating typed questions (noul, choice and score) against a state with the Jev models
 * Add `Result\BatchResult`, `Result\BatchItem` and `Result\BatchItemCase`, the outcome of a batch of requests as one item per request, reached through `DeferredResult::asBatch()`; a successful item carries the ordinary result its request would have produced synchronously, and one without a result states whether it errored or was never sent because the batch was canceled or expired
 * Add `Capability::REALTIME_SESSION` and `Result\RealtimeSessionResult` for long-lived realtime sessions (ephemeral client credentials for WebRTC/WebSocket voice agents)
 * Add a `server_tools` option to the Anthropic `ModelClient`, mapping `web_search` and `code_execution` to their versioned Anthropic tool spec, mirroring the Gemini and Vertex AI bridges' name-to-params map shape; unmapped tool names throw instead of being silently forwarded, and the raw `tools` option remains the escape hatch for anything not mapped. The Anthropic `ResultConverter` now merges the `server_tool_use`/`web_search_tool_result` pair of a web search into a single `Result\WebSearchResult` carrying query, id and status, instead of dropping the blocks (or throwing when a response carries only web-search blocks)
 * Add `Result\Stream\Delta\WebSearchComplete`, emitted once per provider-hosted web search, so a streamed turn carries its searches into `Result\Stream\AssistantMessageStreamListener` and replays them like a buffered one
 * [BC BREAK] Add `TokenUsage\TokenUsageInterface::getModel()`, reporting the model a provider says consumed the tokens, so a run mixing models (a chat model and an embeddings one, say) can be priced per call; `TokenUsageAggregation::getModel()` answers only when every usage it sums up agrees on a model, and `null` otherwise. `Test\Recording\ResultSerializer` records and replays it alongside the token counts, and a cassette recorded before the field existed still replays
 * Add the serving provider to `ResultConvertedEvent` and `ResultErrorEvent`, so listeners can attribute a resolved result to the provider that produced it (e.g. to release held capacity)
 * Verify a replayed HTTP cassette request signature before serving the recorded response
 * Add an optional `Stopwatch` to `TraceablePlatform`, timing each invocation until its result is converted or its stream is consumed
 * Add `Test\Replay\BodyRedactor` and redact recorded request bodies in `HttpCassette` by default; replay verification retries against the redacted body, so a cassette recorded before redaction keeps replaying
 * Add asynchronous job support: providers that answer a request with a job identifier instead of a result now return a `Result\JobResult`, whose `Job\JobHandle` is serializable and can be resolved in another process through the job client of the bridge that started it, which creates the handle including the provider name. The handle also states how long that kind of job may take (`getMaxDuration()`) and how often it is worth asking about it (`getPollInterval()`), so a `Job\JobRunner` waits at the right cadence without the caller knowing the provider; a runner or a single `wait()` call can overrule both, and cap the whole wait to a number of requests with `maxPolls`

0.13
----

 * [BC BREAK] Add `ListenerInterface::onError()` and `Result\Stream\ErrorEvent`, dispatched when draining a `StreamResult` throws, so a listener can finalize on a failed stream where `onComplete()` never fires; `AbstractStreamListener` provides a no-op default
 * Add `Test\Replay\CassetteHttpClient` and `Test\Replay\HttpCassette` to record real HTTP responses (when the cassette file is missing) and replay them offline through the real bridge pipeline (Contract, `ModelClient`, `ResultConverter`) in tests, including raw Server-Sent Event streams; binary response bodies (images, audio, ...) are elided to a metadata stub (content type, byte size) and replayed as a small placeholder body
 * `TemplateRendererListener` now renders templates without `template_vars`; consequently, an expression referencing an absent variable now throws instead of reaching the normalizer as an empty object
 * Add `Test\Recording\RecordingProvider` (with `Cassette`/`ResultSerializer`) to record a real provider's result once (when the cassette file is missing) and replay it offline in tests, preserving the result metadata a provider reports alongside the answer - scalars, `null`, arrays, `FinishReason\FinishReason` and token usage - so a replayed result can be asserted on for usage; a metadata value the serializer cannot rebuild throws instead of being dropped silently
 * Add `TokenUsage\TokenUsageAggregation::getTokenUsages()` to read back the individual usages an aggregation sums up
 * Encode `Test\Recording\Cassette` with `JSON_THROW_ON_ERROR` and `JSON_PRESERVE_ZERO_FRACTION` and check the write, so a result holding a value JSON cannot represent (`NAN`, `INF`, invalid UTF-8) raises instead of truncating the cassette and destroying the interactions already recorded in it, and a recorded float with no fractional part no longer replays as an integer
 * Add `Test\Replay\AbstractBridgeReplayTestCase` for cassette-driven bridge replay tests, and make the `examples/` corpus a record/replay harness: `examples/runner --record` captures every HTTP interaction of an example into a committed cassette and refreshes the replay goldens, `ExamplesReplayTest` re-runs each recorded example offline through the full bridge pipeline in CI, without credentials, against those goldens
 * Add `Result\Stream\AssistantMessageStreamListener`, which rebuilds the assistant turn - text, thinking blocks with their signatures, tool calls, in provider order - from a streamed response
 * Accept a `StreamResult` in `Message::ofAssistant()` and add `StreamResult::getAssistantMessage()`, so a streamed turn is replayed like a buffered one, draining the stream if the caller has not read it
 * Add `Result\CustomToolCallResult` for `custom_tool_call` output items reported by provider-specific server-side tools (e.g. xAI's `x_search`), converted the same way as the other built-in tool call results instead of being surfaced as a `ToolCall` the application is expected to execute

0.12
----

 * [BC BREAK] Widen `ModelRouterInterface::resolve()` to accept `non-empty-string|Model` and return the new `ModelRouter\RoutingDecision` instead of a `ProviderInterface`, so a router can select the model - by input, rule set, or cost - and rewrite the invocation options for the selected provider, not only pick the provider serving the request. `Platform` now routes `Model` instances through the router and `ModelRoutingEvent` as well, instead of resolving them on a separate path
 * [BC BREAK] Throw `ModelNotFoundException` instead of `RuntimeException` when a provider has no `ModelClient` registered for a model, so a routing decision naming a provider that cannot serve the model fails consistently with an unknown model name

0.11
----

 * Add optional `$context` argument to `Contract\JsonSchema\Factory` build methods to limit schema to subset of properties
 * Add `Tool::getMetadata()` and `Tool::getMetadataValue()` to carry arbitrary custom data attached to a tool
 * Add `MessageBag::isLastMessageFrom()` to check whether the last message has a given role
 * Add `MaxOutputTokensException` for completed responses truncated by output token limits
 * Convert OpenAI Responses built-in tool output items (`web_search_call`, `file_search_call`, `code_interpreter_call`, `image_generation_call`, `mcp_call`, `mcp_list_tools`, `mcp_approval_request`, `computer_call`, `local_shell_call`) into typed results instead of skipping them. Adds `Result\WebSearchResult`, `Result\FileSearchResult`, `Result\McpCallResult`, `Result\McpListToolsResult`, `Result\McpApprovalRequestResult`, `Result\ComputerCallResult`, and `Result\LocalShellCallResult` (code interpreter reuses `ExecutableCodeResult`/`CodeExecutionResult`, image generation reuses `BinaryResult`), plus the matching `Message\Content` classes so the results round-trip through `Message::ofAssistant()`. Benefits the OpenAI, Azure OpenAI, and Scaleway bridges.
 * [BC BREAK] Remove `Capability::INPUT_MULTIPLE` from all embedding models since every embedding bridge already accepts multiple inputs in a single API call
 * Add `ResultConvertedEvent` and `ResultErrorEvent`, dispatched when the deferred result is actually converted (or conversion fails) instead of when the not-yet-resolved `ResultEvent` fires, so listeners can act on the resolved result
 * Add `provider` and `context` arguments to `#[Schema]` plus `SchemaProviderInterface` to contribute JSON Schema fragments computed at runtime (env, database, services) for tool parameters and structured output properties; `provider` accepts any container service ID and `context` is passed to `getSchemaFragment()`
 * Add `PartialJsonParser` for recovering partial JSON from streaming output
 * Add `DeferredResult::asPartialJsonStream()` yielding the largest recoverable JSON value from each streamed delta
 * Add streaming support for structured output via `DeferredResult::asStreamedObject()`; combining `stream: true` with `response_format: SomeClass::class` no longer throws and yields progressively populated typed objects through the new `PartialObjectStreamListener`
 * Add routing-aware mock test provider (`Test\MockPlatformFactory`, `Test\MockModelClient`, `Test\MockResultConverter`, `Test\MockModelCatalog`) for any-result-type mocks in tests, complementing `Test\InMemoryPlatform`
 * [BC BREAK] Rework `ToolCallMessage` to hold `Content\ContentInterface` parts (variadic constructor) instead of a single string content, mirroring `UserMessage`: `getContent()` now returns `Content\ContentInterface[]` and `asText()` returns the flattened text. `Message::ofToolCall()` accepts strings, `\Stringable`, and `Content\ContentInterface` values, upcasting strings to `Content\Text`. This enables multimodal tool results (e.g. text and images): the Anthropic and Amazon Bedrock (Nova/Converse) bridges render them as `tool_result` content blocks, the Gemini and Vertex AI bridges attach them as `inline_data` parts next to the `functionResponse`, and bridges without multimodal tool-result support degrade to text.
 * Add `ServerException`, thrown on transient server errors (HTTP 5xx) by `HttpStatusErrorHandlingTrait` and the bridge converters so consumers can retry without parsing error messages
 * Add `Capability::TEXT_TO_SPEECH_ASYNC`, `Capability::VIDEO_FRAME_TO_FRAME`, `Capability::VIDEO_WITH_SUBJECT`, and `Capability::MUSIC` cases
 * Add OpenAI image generation for the `gpt-image-*` models (`gpt-image-1`, `gpt-image-1-mini`, `gpt-image-1.5`, `gpt-image-2`), routed to the images endpoint by the model catalog
 * Add OpenAI image editing via the `images/edits` endpoint: pass the source image as a `Content\Image` through the `image` option of `Platform::invoke()`
 * [BC BREAK] Rename the OpenAI `DallE` bridge to `Image` (`Bridge\OpenAi\DallE` → `Bridge\OpenAi\Image`, and the `Bridge\OpenAi\DallE\*` namespace → `Bridge\OpenAi\Image\*`) and remove the `dall-e-2`/`dall-e-3` catalog entries retired by OpenAI
 * [BC BREAK] Replace the bridge-specific `ImageResult`, `Base64Image`, and `UrlImage` classes of the OpenAI image bridge with the generic `Result\BinaryResult` (single image) and `Result\MultiPartResult` (multiple images), matching the other multi-modal bridges
 * Throw an exception if the `response_format` option looks like a class, but is not
 * Add the `finish_reason` result metadata, exposing why a model stopped generating as a `FinishReason\FinishReason` object that normalizes the provider value (`length`, `max_tokens`, `MAX_TOKENS`, ...) into a `FinishReason\FinishReasonCase` while keeping the raw value. Set for buffered and streamed results by the OpenAI, Anthropic, Gemini, VertexAI, Amazon Bedrock, Azure, Ollama, Cohere, Mistral, DeepSeek, Cerebras, Scaleway, Docker Model Runner, Perplexity, MiniMax, amazee.ai and Generic bridges

0.10
----

 * Add `RawSseStream` to parse Server-Sent Events from backends that omit the `text/event-stream` content type (used by the OpenResponses bridge for the ChatGPT Codex backend); `SseStream` now decodes only content-type-advertised SSE
 * Add `IncompleteStreamException`, thrown by bridge converters when a stream ends before its terminal event
 * Throw `ModelNotFoundException` on HTTP 404 responses in the shared `HttpStatusErrorHandlingTrait`
 * Add `JsonBodyEncodingTrait` so model clients can encode JSON request bodies without aborting on malformed UTF-8
 * Add support for passing a fully defined `Model` instance to `Platform::invoke()` (and `Provider::invoke()`) instead of a model name string, bypassing the model catalog; widen `ProviderInterface::supports()` to `string|Model` to route a model instance to the first provider whose model clients accept it
 * Add in-place `MessageBag::prepend()` and `MessageBag::removeSystemMessage()`
 * Add `MessageBag::withoutToolMessages()` to strip tool-call messages and tool-call-only assistant messages

0.9
---

 * Add `ValidatorSubscriber` to validate structured output using Symfony Validator
 * Add support for multiple system messages in `MessageBag`
 * [BC BREAK] Rework `AssistantMessage` to hold `ContentInterface` parts (variadic constructor) instead of a single string content plus separate tool-call/thinking fields. Adds `Message\Content\Thinking`, `Message\Content\ExecutableCode`, and `Message\Content\CodeExecution` content classes, and makes `Result\ToolCall` implement `ContentInterface`. `Message::ofAssistant()` accepts strings, `ContentInterface`, and `ResultInterface` values, mapping `TextResult`/`ThinkingResult`/`ToolCallResult`/`ExecutableCodeResult`/`CodeExecutionResult`/`MultiPartResult` to their content equivalents; result types without a known mapping throw `InvalidArgumentException` so unhandled cases surface instead of being silently dropped.
 * Add optional `signature` field to `Message\Content\Text`, `Result\ToolCall`, and `Result\TextResult` for provider-scoped signatures (currently used by Gemini/Vertex AI for `thoughtSignature` round-trip).
 * Memoize conversion failures in `DeferredResult::getResult()` so subsequent calls re-throw the cached exception instead of re-running the converter
 * Surface tool calls executed by the `ClaudeCode` and `Codex` CLI bridges as `ToolCallResult` parts of a `MultiPartResult`, mirroring the inference-API behavior of the Anthropic and Gemini bridges

0.8
---

 * [BC BREAK] Reduce visibility of `ImageResult::$revisedPrompt` to `private readonly`; use `getRevisedPrompt()` instead
 * Add `MultiPartResult` for exposing the parts inside a message
 * Add `ExecutableCodeResult`, `CodeExecutionResult` for exposing the executed code blocks and results
 * [BC BREAK] Replace variadic constructor parameters with array parameters in `VectorResult`, `ToolCallResult`, `RerankingResult`, `ToolCallComplete`, and `ImageResult` (OpenAI DallE bridge)
 * [BC BREAK] Rename `#[With]` attribute to `#[Schema]` and `WithAttributeDescriber` to `SchemaAttributeDescriber`
 * Add `ref` property to `#[Schema]` attribute to allow providing schema as file
 * Add support for `DiscriminatorMap` and `DateTimeImmutable` for structured output and tool calls
 * [BC BREAK] `Contract::create()` no longer accepts variadic `NormalizerInterface` arguments; pass an array instead
 * [BC BREAK] Change `public array $calls` and `public \WeakMap $resultCache` to private in `TraceablePlatform` - use `getCalls()` and `getResultCache()` instead
 * Add `ProviderInterface` and `Provider` abstraction for inference backends, with `Platform` becoming a router over one or more providers
 * Add `ModelRouterInterface` with `CatalogBasedModelRouter` as default strategy, and `CompositeModelCatalog` merging provider catalogs
 * Add `ModelRoutingEvent` dispatched by `Platform` before resolution, allowing listeners to observe/modify routing or short-circuit it by setting a provider
 * [BC BREAK] `Platform` constructor signature changed from `(modelClients, resultConverters, modelCatalog, contract, eventDispatcher)` to `(providers, modelRouter, eventDispatcher)`
 * Add `HttpStatusErrorHandlingTrait` and expose API errors (`AuthenticationException`, `BadRequestException`, `RateLimitExceededException`) across the Mistral, DeepSeek, Cerebras, Perplexity, Cohere, Gemini and OpenAI (Embeddings, DallE, TextToSpeech) bridges

0.7
---

 * Add `TraceablePlatform` profiler decorator moved from AI Bundle
 * Add `asFile()` method to `BinaryResult` and `DeferredResult` for saving binary content to a file
 * Add typed streaming deltas (`TextDelta`, `ThinkingDelta`, `ThinkingStart`, `ThinkingSignature`, `ToolCallStart`, `ToolInputDelta`, `BinaryDelta`, `ChoiceDelta`, `ToolCallComplete`, `ThinkingComplete`) implementing `DeltaInterface`
 * [BC BREAK] Remove `Symfony\AI\Platform\Bridge\Ollama\OllamaMessageChunk`; Ollama streams now yield semantic deltas (`TextDelta`, `ThinkingDelta`, `ToolCallComplete`, `TokenUsage`) like the other bridges
 * Add generic `MetadataDelta` streaming support and use it for Perplexity citations/search results instead of provider-specific stream delta classes and listeners
 * Remove `DeltaInterface` from `BinaryResult`, `ChoiceResult`, and `ToolCallResult`
 * Remove `Usage` and `ThinkingContent` classes in favor of `TokenUsage` and `ThinkingComplete`
 * Add `DeltaEvent` replacing `ChunkEvent` in `ListenerInterface`
 * Add reranking support via `RerankingResult`, `RerankingEntry`, and `Capability::RERANKING`
 * Add `description` and `example` properties to `#[With]` attribute
 * Generate JSON schema from Symfony Validator constraints when available
 * Add `asTextStream()` method to `DeferredResult` to get a stream of `TextDelta` objects only
 * Add `reasoning_content` serialization in shared `AssistantMessageNormalizer` for OpenAI-compatible endpoints

0.6
---

 * [BC BREAK] Change `Symfony\AI\Platform\Contract\JsonSchema\Factory` constructor signature in order to make schema generation extensible

0.4
---

 * Add thinking support to `AssistantMessage`
 * Add support for object serialization in template variables via `template_vars` option
 * Add support for populating existing object instances in structured output via `response_format` option

0.3
---

 * Add `StreamListenerInterface` to hook into response streams
 * [BC BREAK] Change `TokenUsageAggregation::__construct()` from variadic to array
 * Add `TokenUsageAggregation::add()` method to add more token usages
 * [BC BREAK] `CachedPlatform` has been renamed `CachePlatform` and moved as a bridge, please require `symfony/ai-cache-platform` and use `Symfony\AI\Platform\Bridge\Cache\CachePlatform`
 * [BC BREAK] `Metadata::merge()` method signature has changed to accept `Metadata` instead of array
 * [BC BREAK] Behavior of `Metadata::add()` has changed to merge existing keys instead of overwriting them
 * [BC BREAK] Move `Symfony\AI\Platform\Serializer\StructuredOutputSerializer` to `Symfony\AI\Platform\StructuredOutput\Serializer`

0.2
---

 * [BC BREAK] Change `ChoiceResult::__construct()` from variadic to accept array of `ResultInterface`

0.1
---

 * Add the component
