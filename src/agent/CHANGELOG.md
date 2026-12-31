CHANGELOG
=========

1.0
---

 * [BC BREAK] Remove `Toolbox\Source\HasSourcesInterface`, `Toolbox\Source\HasSourcesTrait` and `Toolbox\AbstractToolbox::prepareSources()`; inject a per-call `Toolbox\Source\SourceCollection` into typed tool parameters without exposing them to the model
 * Inject the current `ToolCall` into typed tool parameters without exposing them to the model
 * Add `ToolResult::isError()` and preserve fault-tolerant failure status in tool-call messages
 * Let `InvalidToolCallArgumentsException`, `ToolErrorException`, `ToolExecutionException` and `ToolNotFoundException` of the toolbox extend `Exception\RuntimeException`
 * [BC BREAK] Add `ExecutionInterface::getErrorCode()` and the codes on `MaxIterationsExceededException`, `ToolNotFoundException`, `ToolExecutionException` and the new `MissingResultException`, and report any other `ToolExecutionExceptionInterface` as `tool_execution_failed`
 * [BC BREAK] Add `Toolbox\ToolExecution`, a tool call that is ready to run, and pass a list of them to `Toolbox\ToolExecutorInterface::execute()` instead of tool calls; `SequentialToolExecutor` and `FiberToolExecutor` no longer take a toolbox
 * [BC BREAK] Add an optional `$cancellation` argument to `Toolbox\ToolboxInterface::execute()` and `Toolbox\AbstractToolbox::invoke()`, and cancel the running agents of `Toolbox\Tool\Subagent` together with the execution that called them
 * Add `Toolbox\ToolExecution::isCanceled()`, and let `FiberToolExecutor` and `AmpToolExecutor` stop waiting for running tool calls once the execution is canceled
 * [BC BREAK] Throw an `InvalidArgumentException` when an `Agent` gets a tool executor without a toolbox
 * [BC BREAK] Add `ExecutionInterface::getModels()` to report the models requested during an execution, including speech-to-text and text-to-speech requests
 * Add `TraceableAgent::getModel()` to expose the configured model of its inner agent, throwing a `LogicException` if it has none
 * Add `SpeechAgent::STAGE_TRANSCRIPTION`, reported with the transcript as soon as the audio input is transcribed
 * [BC BREAK] Move `Progress::STAGE_HANDOFF` to `MultiAgent::STAGE_HANDOFF`
 * Add `Execution\Event\PreModelRequest`, dispatched before every request of an agent to its model, whose listeners can continue the execution in a branch of its conversation, e.g. to compact it; the `Agent` stores the branch, sets it as continuation of its parent and follows the continuations when loading a conversation
 * Make `MessageStore\ConflictDetector` refuse other messages for a conversation that a branch continues
 * Add `MessageStore\ConversationChain`, whose `latest()` loads the branch a compacted conversation continues in, and make `MessageStoreInterface::delete()` remove the conversations continuing the given one, and the ones it continues, too
 * [BC BREAK] Honor the Serializer's `#[SerializedName]` attribute in the default denormalizer of `ToolCallArgumentResolver`
 * [BC BREAK] `ValidateToolCallArgumentsListener` validates scalar and array tool parameters against their `#[JsonSchemaConstraint]` attribute instead of `#[Schema]`
 * [BC BREAK] Rename the event `Toolbox\Event\ToolCallRequested` to `ToolExecutionStarting`, `ToolCallArgumentsResolved` to `ToolArgumentsResolved`, `ToolCallSucceeded` to `ToolExecutionSucceeded`, `ToolCallFailed` to `ToolExecutionFailed` and `ToolCallsExecuted` to `ToolCallRoundExecuted`
 * [BC BREAK] Dispatch `Toolbox\Event\ToolCallRequested` for each tool call the model requested, before any call of the round is executed, whose listeners can suspend or reject the call; a suspended call ends the execution waiting for input
 * [BC BREAK] Add `getToolCall()` to `Toolbox\Event\ToolArgumentsResolved`, `ToolExecutionSucceeded` and `ToolExecutionFailed`, and `getRound()` and `getAgentName()` to `ToolCallRoundExecuted`, with the matching constructor arguments
 * Add `Toolbox\Event\ToolCallRoundStarting`, dispatched before the tool calls of a round are handled, also when a suspended round is resumed
 * Dispatch `Toolbox\Event\ToolCallRoundExecuted` for the rounds suspending and resuming tool calls too, add its `getPendingToolCalls()`, and refuse `setResult()` while calls are suspended
 * Suspend the call of a `Toolbox\Tool\Subagent` whose agent suspended tool calls, and continue the conversation of the subagent once they are decided
 * Add `Toolbox\EventListener\SuspendToolCallsListener` suspending the calls that need approval according to a `Toolbox\Approval\ApprovalPolicyInterface`, by default of every tool that is not read-only, `Toolbox\Approval\ApprovalPolicy` to choose the tools by effect or name, and `ToolCallRequested::getAgentName()` and `getDefinitions()`
 * Execute the approved and answer the rejected and fulfilled tool calls a conversation ends with before invoking the model, taking a decision over from a given conversation only for a call that is suspended in the stored one
 * Mark approved tool calls as started and save them before executing them, so a call whose result got lost, e.g. by a crash, waits to be rejected or fulfilled instead of being executed again
 * [BC BREAK] Make `MessageStore\ConflictDetector` cover the state of the tool calls: changing a stored tool call other than by approving, rejecting or fulfilling a suspended one conflicts, and `version()` returns a hash instead of the id of the last message once tool calls carry a state
 * [BC BREAK] Answer the tool calls a conversation left unanswered before a later message, instead of sending them to the platform unanswered
 * [BC BREAK] Count the tool calling rounds of a turn towards `maxToolCalls`, including rounds of an earlier, suspended execution, continuing from the number of the round a resumed conversation ends with
 * Add `Progress::STAGE_SUSPENSION` and `Progress::STAGE_TOOL_RESULT`, reported when tool calls were suspended and when a tool call got its answer, executed, rejected or fulfilled, with the `ToolCallMessage` the model reads
 * Throw a `LogicException` naming the suspended tool calls when reading the answer of an execution that waits for a decision
 * Add `Toolbox\Event\ToolResultConverted`, dispatched for each tool result before the message answering the tool call joins the conversation, whose listeners can rewrite the content the model gets
 * Allow the `#[AsTool]` attribute on public methods, making the tool call the method it is placed on
 * [BC BREAK] Accept a `Symfony\AI\Platform\Model` instance as model of `Agent`, `Input`, `Output` and as `model` option of `ModelOverrideInputProcessor`, widening the return type of their `getModel()` methods to `string|Model`
 * [BC BREAK] Add `ExecutionInterface::inject()` and `ExecutionInterface::getPendingMessages()`, handing messages given while an execution runs to the model with its next request, reported as `Progress::STAGE_INJECTION`
 * Add an optional reason to `ExecutionInterface::cancel()` and `Exception\CancellationException` carrying it, thrown by `getResult()` of a canceled execution
 * Add optional `Toolbox\AmpToolExecutor` to run tool calls concurrently with Amp and Revolt
 * [BC BREAK] Run the tool calls of `Toolbox\FiberToolExecutor` as concurrent callbacks of the Revolt event loop when the agent runs inside one, and let `Toolbox\SuspendableTrait::suspend()` yield through the loop there, also with `Toolbox\AmpToolExecutor`; the other tool calls finish before the error of a failed one is thrown
 * [BC BREAK] Replace `Toolbox\MapToolArgumentsDescriber` with `Toolbox\MapToolArgumentsSchemaFactory`, a decorator of `Platform\Contract\JsonSchema\ParametersSchemaFactoryInterface`; `ReflectionToolFactory` and `MemoryToolFactory` accept any `ParametersSchemaFactoryInterface`
 * Add `Toolbox\Exception\ToolErrorException`, whose message is the result that the model gets for the failed tool call
 * Add `Toolbox\Source\SourceCollectionNormalizer`, keeping the sources of an answer when its messages are serialized
 * Add `MessageStore\MessageStoreInterface::delete()` removing a single conversation
 * Add `MessageStore\ManagedMessageStoreInterface`, `MessageStore\TraceableMessageStore` and the `ai:message-store:setup` & `ai:message-store:drop` commands
 * Add `MessageStore\ConflictDetector` for message store bridges detecting messages saved in the meantime
 * Add `MessageStore\MessageStoreInterface` and `MessageStore\InMemoryMessageStore` keeping message bags by their ID, and the `$messageStore` argument of `Agent` continuing and saving the stored conversation
 * Add `ExecutionInterface`, returned by `AgentInterface::call()`
 * Add `ExecutionStatus` and `Execution::getStatus()`, `isSuspended()`, `getPendingToolCalls()`, `getError()` and `getId()` to read where an execution stands
 * Keep the phase of a streamed text when the `Runner` turns the round into a result
 * Add `Execution::getMessages()` returning the given messages followed by the messages of the run, each assistant message carrying the metadata of its own model request
 * Add an optional `$messages` argument to `Update\Result`, for agents providing the messages of their execution
 * [BC BREAK] The agent no longer changes the given `MessageBag`: input processors replace it with `Input::setMessageBag()`, and the tool loop runs on its own copy
 * [BC BREAK] Remove the `excludeToolMessages` argument of `Agent`, tool messages never reach the caller's `MessageBag`
 * Add a `$toolResultConverter` argument to `Agent` to customize how tool results are converted for the model
 * Add an `$effects` argument to `#[AsTool]` and `MemoryToolFactory::addTool()` to declare one or more effects of a tool, e.g. `Effect::ReadOnly`

0.15
----

 * Add an optional class argument to `Execution::asObject()`, asserting the structured output is an instance of that class and letting static analysis infer it as the return type
 * Add `Progress::STAGE_MODEL_REQUEST`, `Progress::STAGE_DELTA`, `Progress::STAGE_TOOL_CALL` and `Progress::STAGE_HANDOFF` constants for the stage names this package itself reports, used internally wherever a stage was matched or constructed with a raw string

0.14
----

 * Add `Execution::cancel()` to stop an active execution and cancel its active HTTP response
 * `MultiAgent` and `SpeechAgent` now forward the `Progress` updates of the executions they delegate to, and `MultiAgent` reports its routing as a `Progress` update of the `handoff` stage carrying the orchestrator's `MultiAgent\Handoff\Decision` as payload
 * [BC BREAK] `Bridge\SimilaritySearch\SimilaritySearch::getUsedDocuments()` returns `Store\Document\VectorDocumentInterface[]` instead of `Store\Document\VectorDocument[]`, following the retriever it reads from
 * Add an optional `Stopwatch` to `Toolbox\TraceableToolbox` and `TraceableAgent`, timing each tool execution and the consumption of each agent execution
 * Add `Execution\Execution::isStreamed()`
 * Add `Toolbox\FiberToolExecutor` to run tool calls concurrently through PHP Fibers, together with a `Toolbox\SuspendableTrait` for cooperative tools
 * Add `Toolbox\AbstractToolbox` holding the shared part of executing a tool call - looking the tool up, the tool call events and the error handling - so a toolbox in front of a remote tool protocol only implements how a call is turned into a value
 * Add `Toolbox\ChainToolbox` offering the tools of several toolboxes to one agent
 * Add `#[MapToolArguments]` to map a flat tool-call payload onto a single DTO parameter while exposing the DTO properties as the tool schema root

0.13
----

 * `ValidateToolCallArgumentsListener` now also validates scalar and array tool parameters carrying a `#[Schema]` attribute (`pattern`, `minLength`/`maxLength`, `minimum`/`maximum`/`exclusiveMinimum`/`exclusiveMaximum`, `multipleOf`, `minItems`/`maxItems`, `uniqueItems`, `enum`, `const`), not only object parameters validated through Symfony Validator constraints
 * [BC BREAK] Remove `Toolbox\AgentProcessor`; tool calling is now driven by the `Agent` itself, configured with the `toolbox`, `toolExecutor`, `maxToolCalls`, `excludeToolMessages`, `includeSources` and `eventDispatcher` constructor arguments
 * Add `Toolbox\ToolExecutorInterface` and its default `SequentialToolExecutor` implementation, making the execution of the requested tool calls replaceable
 * `SystemPromptInputProcessor` now accepts and preserves a `Template`
 * [BC BREAK] Change `AgentInterface::call()` to return a lazy, iterable `Execution` that is also the `ResultInterface` it produces — read it eagerly (`getContent()`, `getResult()`), iterate it to observe every model request, tool call and streamed delta as a `Progress` update, or register `onProgress()`/`onResult()` callbacks
 * [BC BREAK] Remove `Toolbox\StreamListener`; streamed rounds are consumed by the agent itself and their deltas are reported as `Progress` updates of the `delta` stage, surfaced by the streamed execution's `getContent()`
 * Add the typed accessors `asText()`, `asObject()`, `asBinary()`, `asFile()`, `asDataUri()`, `asToolCalls()`, `asStream()`, `asTextStream()`, `asStreamedObject()` and `asPartialJsonStream()` to `Execution`, narrowing the produced result or its streamed deltas like `DeferredResult` does

0.12
----

 * [BC BREAK] Change `AgentInterface::call()` to accept `string|MessageBag|UserMessage` and rename its first parameter from `$messages` to `$input`
 * [BC BREAK] Change the `input` key of `TraceableAgent::getCalls()` entries, which was previously named `messages`, to carry the untouched input
 * Add `Agent::call()` support for plain strings and single `UserMessage` objects, e.g. `$agent->call('Hello world')`

0.11
----

 * Add `metadata` support for tools to allow attaching custom data
 * [BC BREAK] Rename `getMetadata()` to `getDefinition()` on the tool call events (`ToolCallRequested`, `ToolCallArgumentsResolved`, `ToolCallSucceeded`, `ToolCallFailed`), since it returns the tool definition and the "metadata" name is now used for the tool's classification

0.10
----

 * Add `SystemPromptInputProcessor::getSystemPrompt()` to read the configured system prompt without reflection
 * [BC BREAK] Change the default value of the `maxToolCalls` parameter of `AgentProcessor` from `null` (unbounded) to `50`. Pass `null` explicitly to restore the previous unbounded behaviour.

0.8
---

 * [BC BREAK] Reduce visibility of `SimilaritySearch::$usedDocuments` to `private`; use `getUsedDocuments()` instead
 * [BC BREAK] Change `public array $calls` to `private array $calls` in `TraceableAgent` and `TraceableToolbox` - use `getCalls()` instead
 * [BC BREAK] Change `StaticMemoryProvider` constructor from variadic `string ...$memory` to `array $memory`
 * [BC BREAK] Change `ToolCallsExecuted` constructor from variadic `ToolResult ...$toolResults` to `array $toolResults`

0.7
---

 * Add `TraceableAgent` and `TraceableToolbox` profiler decorators moved from AI Bundle
 * [BC BREAK] Change `SimilaritySearch` to use `RetrieverInterface` instead of `VectorizerInterface` and `StoreInterface`
 * Add customizable `$promptTemplate` parameter to `SimilaritySearch` constructor
 * [BC BREAK] Remove `AbstractToolFactory` in favor of standalone `ReflectionToolFactory` and `MemoryToolFactory`
 * [BC BREAK] Change `ToolFactoryInterface::getTool()` signature from `string $reference` to `object|string $reference`
 * Add `ToolCallRequested` event dispatched before tool execution
 * Update `StreamListener` to use `DeltaEvent` and `TextDelta` instead of `ChunkEvent` and raw strings
 * Update `StreamListener` to react to `ToolCallComplete` instead of `ToolCallResult`
 * Add `ValidateToolCallArgumentsListener` to validate tool call arguments with `symfony/validator` component
 * Add `SpeechAgent` decorator for speech-to-text and text-to-speech capabilities

0.4
---

 * [BC BREAK] Rename `Symfony\AI\Agent\Toolbox\Tool\Agent` to `Symfony\AI\Agent\Toolbox\Tool\Subagent`
 * [BC BREAK] Change AgentProcessor `keepToolMessages` to `excludeToolMessages` and default behaviour to preserve tool messages
 * Add `MetaDataAwareTrait` to `MockResponse`, the metadata will also be set on the returned `TextResult` when calling the `toResult` function
 * Add `HasSourcesTrait` to `Symfony\AI\Agent\Toolbox\Tool\Subagent`

0.3
---

 * [BC BREAK] Drop toolboxes `StreamResult` in favor of `StreamListener` on top of Platform's `StreamResult`
 * [BC BREAK] Rename `SourceMap` to `SourceCollection`, its methods from `getSources()` to `all()` and `addSource()` to `add()`
 * [BC BREAK] Third Argument of `ToolResult::__construct()` now expects `SourceCollection` instead of `array<int, Source>`
 * Add `maxToolCalls` parameter to `AgentProcessor` to limit tool calling iterations and prevent infinite loops
 * Add `Countable` and `IteratorAggregate` implementations to `SourceCollection`

0.2
---

 * [BC BREAK] Switch `MemoryInputProcessor` to use `iterable` instead of variadic arguments

0.1
---

 * Add the component
