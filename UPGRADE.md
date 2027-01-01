UPGRADE FROM 0.15 to 1.0
========================

Agent
-----

 * `Toolbox\Source\HasSourcesInterface`, `Toolbox\Source\HasSourcesTrait`, and `Toolbox\AbstractToolbox::prepareSources()`
   have been removed. Tools no longer store a `SourceCollection` on the tool instance. Instead, type-hint a
   `Toolbox\Source\SourceCollection` parameter on the tool method (placed before any optional parameters). The toolbox
   injects a fresh collection per call and hides the parameter from the model schema:

   ```diff
   -use Symfony\AI\Agent\Toolbox\Source\HasSourcesInterface;
   -use Symfony\AI\Agent\Toolbox\Source\HasSourcesTrait;
    use Symfony\AI\Agent\Toolbox\Source\Source;
   +use Symfony\AI\Agent\Toolbox\Source\SourceCollection;

   -final class MyTool implements HasSourcesInterface
   +final class MyTool
    {
   -    use HasSourcesTrait;
   -
   -    public function __invoke(string $query): string
   +    public function __invoke(string $query, SourceCollection $sources): string
        {
   -        $this->addSource(new Source('Title', 'https://example.com', 'Content'));
   +        $sources->add(new Source('Title', 'https://example.com', 'Content'));

            return 'result';
        }
    }
   ```

   Built-in tools (`Subagent`, `Brave`, `Clock`, `Ollama`, `Scraper`, `SerpApi`, `Tavily`, `Wikipedia`) no longer
   implement `HasSourcesInterface` and require a `SourceCollection $sources` parameter (placed before any optional
   parameters) on their source-recording methods instead. When calling these tools directly, pass a `SourceCollection`
   instance instead of calling `getSourceCollection()`.

   Custom `AbstractToolbox` subclasses overriding `prepareSources()` have that override silently ignored now; return the
   `SourceCollection` from `resolveArguments()` instead.

 * The events of the toolbox and the tool calling rounds are renamed. All of them are in the `Toolbox\Event` namespace:

   | Before                      | After                    |
   | --------------------------- | ------------------------ |
   | `ToolCallRequested`         | `ToolExecutionStarting`  |
   | `ToolCallArgumentsResolved` | `ToolArgumentsResolved`  |
   | `ToolCallSucceeded`         | `ToolExecutionSucceeded` |
   | `ToolCallFailed`            | `ToolExecutionFailed`    |
   | `ToolCallsExecuted`         | `ToolCallRoundExecuted`  |

   Change every listener, the event dispatcher never calls a listener of an event that doesn't exist. With the
   AI Bundle, the container build fails for the removed names.

   **The name `ToolCallRequested` is used for another event now, so check its listeners by hand.** The agent
   dispatches it once for each tool call the model requested, before any of them runs. It is not dispatched for a
   toolbox used without an agent or by an agent without `eventDispatcher`, nor when an approved tool call runs. It has
   no `deny()`, `setResult()` or other methods of the previous event besides `getToolCall()` and `getDefinition()`,
   which is nullable. A listener that guards or observes the execution of tools must listen to `ToolExecutionStarting`:

   ```diff
   -use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
   +use Symfony\AI\Agent\Toolbox\Event\ToolExecutionStarting;

   -$eventDispatcher->addListener(ToolCallRequested::class, function (ToolCallRequested $event): void {
   +$eventDispatcher->addListener(ToolExecutionStarting::class, function (ToolExecutionStarting $event): void {
        if ('delete_account' === $event->getToolCall()->getName()) {
            $event->deny('Account deletion requires manual approval.');
        }
    });
   ```

   Code that creates the events, e.g. a test or a custom toolbox, must pass the additional arguments:

   ```diff
   -new ToolCallArgumentsResolved($tool, $definition, $arguments);
   +new ToolArgumentsResolved($toolCall, $tool, $definition, $arguments);

   -new ToolCallSucceeded($tool, $definition, $arguments, $result);
   +new ToolExecutionSucceeded($toolCall, $tool, $definition, $arguments, $result);

   -new ToolCallFailed($tool, $definition, $arguments, $exception);
   +new ToolExecutionFailed($toolCall, $tool, $definition, $arguments, $exception);

   -new ToolCallsExecuted($toolResults);
   +new ToolCallRoundExecuted($toolResults, $round);
   ```

 * `Toolbox\ToolExecutorInterface::execute()` gets a list of `Toolbox\ToolExecution` instead of tool calls, and the tool
   executors no longer take a toolbox in their constructor. The agent runs the tool calls on its own toolbox. Pass the
   toolbox only to the agent, including decorators like `FaultTolerantToolbox`:

   ```diff
   -new Agent($platform, 'gpt-5', toolbox: $toolbox, toolExecutor: new FiberToolExecutor(new FaultTolerantToolbox($toolbox)));
   +new Agent($platform, 'gpt-5', toolbox: new FaultTolerantToolbox($toolbox), toolExecutor: new FiberToolExecutor());
   ```

   Custom executors run the given executions instead of calling a toolbox:

   ```diff
    final class MyExecutor implements ToolExecutorInterface
    {
   -    public function __construct(private readonly ToolboxInterface $toolbox)
   -    {
   -    }
   -
   -    public function execute(array $toolCalls): \Generator
   +    public function execute(array $executions): \Generator
        {
            // ...
   -        foreach ($toolCalls as $toolCall) {
   -            $results[] = $this->toolbox->execute($toolCall);
   +        foreach ($executions as $execution) {
   +            $results[] = $execution->execute();
            }
   ```

   An `Agent` with a tool executor but without a toolbox throws an `InvalidArgumentException`.

 * `ToolCallArgumentResolver` honors the Serializer's `#[SerializedName]` attribute by default, so a DTO argument is
   mapped from the serialized name, which the generated tool schema uses as well. A property with `#[SerializedPath]`
   is nested under that path, and a constructor argument with `#[Ignore]` needs a default value.

 * `Agent` answers tool calls that a conversation left unanswered before a later message, e.g. with "The tool call was
   not answered.", instead of sending the conversation to the platform as is, which providers reject.

 * `maxToolCalls` of `Agent` limits the tool calling rounds since the last user message of the conversation, instead
   of the rounds of a single call. A conversation that ends with tool calling rounds leaves fewer rounds to the call.

 * `MessageStore\ConflictDetector::version()` returns a hash of 36 characters instead of the id of the last message
   once a tool call of the conversation is suspended, approved, rejected or fulfilled, or a branch continues the
   conversation, since both change the stored conversation in place. Don't rely on the version being a message id;
   compare it as an opaque string.

 * The default serializer of `Toolbox\ToolResultConverter` includes `BackedEnumNormalizer`, so a backed enum in a tool
   result is serialized as its value (`"open"`) instead of an object with name and value (`{"name":"Open","value":"open"}`).
   To keep the previous output, pass a serializer without `BackedEnumNormalizer` to the constructor.

 * `Toolbox\MapToolArgumentsDescriber` is replaced by `Toolbox\MapToolArgumentsSchemaFactory`, which decorates the schema factory instead of its describer:

   ```diff
   -$factory = new Factory(new MapToolArgumentsDescriber(new Describer()));
   +$factory = new MapToolArgumentsSchemaFactory(new Factory());
   ```

 * `Bridge\SimilaritySearch\SimilaritySearch::getUsedDocuments()` is removed. The retrieved documents are added as
   `Bridge\SimilaritySearch\DocumentSource` sources of the tool instead, enable `includeSources` on the agent to read
   them from the result metadata:

   ```diff
   -$documents = $similaritySearch->getUsedDocuments();
   +$documents = [];
   +foreach ($result->getMetadata()->get('sources', []) as $source) {
   +    if ($source instanceof DocumentSource) {
   +        $documents[] = $source->getDocument();
   +    }
   +}
   ```

 * `Bridge\SimilaritySearch\SimilaritySearch` returns a `Bridge\SimilaritySearch\SimilaritySearchResult` instead of a
   string, and its `$promptTemplate` argument is removed. The model gets a JSON list of the documents with their id, or
   `[]` without results. To change what the model gets, register a normalizer for `SimilaritySearchResult`:

   ```diff
   -$similaritySearch = new SimilaritySearch($retriever, 'Here are the relevant results:');
   +$similaritySearch = new SimilaritySearch($retriever);
   ```

 * The return type of `AgentInterface::call()` changed from `Execution` to the new `Execution\ExecutionInterface`.
   `Execution` stays the implementation. Implementers of `AgentInterface` and code type-hinting `Execution` for the
   result of `call()` must change it:

   ```diff
   -use Symfony\AI\Agent\Execution\Execution;
   +use Symfony\AI\Agent\Execution\ExecutionInterface;

   -public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
   +public function call(string|MessageBag|UserMessage $input, array $options = []): ExecutionInterface
   ```

 * `ExecutionInterface` has a new `getModels()` method. Custom implementations return the models requested so
   far, as names or `Model` instances. The list is in request order and keeps repeated requests. Calling the method
   must not start or resume the execution:

   ```diff
   +public function getModels(): array
   +{
   +    return $this->models;
   +}
   ```

 * `Execution\Update\Progress::STAGE_HANDOFF` moved to `MultiAgent\MultiAgent::STAGE_HANDOFF`, its value is unchanged:

   ```diff
   -if (Progress::STAGE_HANDOFF === $progress->getStage()) {
   +if (MultiAgent::STAGE_HANDOFF === $progress->getStage()) {
   ```

 * `ExecutionInterface` has a new method `getErrorCode()`. Custom implementations must add it. Return `null` when the
   execution has no error code:

   ```diff
   +public function getErrorCode(): ?string
   +{
   +    return null;
   +}
   ```

 * The agent no longer changes the `MessageBag` it is called with. The system prompt, memory and the messages of
   the tool loop stay out of it, so add the answer to your own bag:

   ```diff
    $execution = $agent->call($messages);
   -$messages->add(Message::ofAssistant($execution->getResult()));
   +$messages = $messages->with(Message::ofAssistant($execution->getResult()));
   ```

 * Input processors must replace the `MessageBag` instead of changing it:

   ```diff
   -$input->getMessageBag()->add($message);
   +$input->setMessageBag($input->getMessageBag()->with($message));
   ```

 * The `excludeToolMessages` argument of `Agent` has been removed, tool messages never reach the caller's
   `MessageBag` anymore. The arguments after `maxToolCalls` move up by one, so pass them by name:

   ```diff
   -new Agent($platform, 'gpt-5', [], [], 'agent', $toolbox, null, 50, false, true);
   +new Agent($platform, 'gpt-5', toolbox: $toolbox, includeSources: true);
   ```

 * `Agent::getModel()`, `Input::getModel()` and `Output::getModel()` return `string|Model` instead of `string`, since
   an agent and the `model` option accept a `Symfony\AI\Platform\Model` instance. The payload of the
   `Progress::STAGE_MODEL_REQUEST` update changes the same way. Code that needs the name must handle both:

   ```diff
   -$name = $input->getModel();
   +$model = $input->getModel();
   +$name = $model instanceof Model ? $model->getName() : $model;
   ```

 * The `$prefix` argument of `Bridge\Mcp\McpToolbox` is nullable and defaults to `null`. `null` prefixes the remote
   tool names with `<server>_` as before, an empty string now leaves them unchanged instead of selecting the default:

   ```diff
   -$toolbox = new McpToolbox($toolset, '');
   +$toolbox = new McpToolbox($toolset);
   ```

 * `Bridge\Firecrawl\Firecrawl::scrape()` and `crawl()` return only the `markdown` of a page by default. To also get its
   `html`, pass both formats to the constructor:

   ```diff
   -$firecrawl = new Firecrawl($httpClient, $apiKey, 'https://api.firecrawl.dev');
   +$firecrawl = new Firecrawl($httpClient, $apiKey, 'https://api.firecrawl.dev', ['markdown', 'html']);
   ```

 * `Toolbox\FiberToolExecutor` runs the tool calls through the Revolt event loop when the agent runs inside one, e.g. in
   `Amp\async()`. Tools calling `\Fiber::suspend()` never resume there, use the `SuspendableTrait` instead:

   ```diff
   +use Symfony\AI\Agent\Toolbox\SuspendableTrait;
   +
    final class WeatherTool
    {
   +    use SuspendableTrait;
   +
        public function __invoke(string $city): string
        {
            $response = $this->httpClient->request('GET', '...');
   -        \Fiber::suspend();
   +        $this->suspend();

            return $response->getContent();
        }
    }
   ```

 * `Toolbox\FiberToolExecutor` lets the other tool calls finish before it throws the error of a failed one, also outside
   of an event loop. Before, the error stopped them.

 * `Execution\ExecutionInterface` has the new methods `inject()` and `getPendingMessages()`. Custom implementations
   must add them; return `false` from `inject()` and `[]` from `getPendingMessages()` if they don't take any messages.

AI Bundle
---------

 * A `cache` platform caches every call, not only the ones with the `prompt_cache_key` option. The `cache_key` option,
   by default the name of the platform, had no effect before. Pass an empty key to send a call to the provider:

   ```diff
   -$platform->invoke('gpt-5-mini', $messages);
   +$platform->invoke('gpt-5-mini', $messages, ['prompt_cache_key' => '']);
   ```

   The results stay in the cache as long as the cache pool keeps them, set the `ttl` option to limit that. The `service`
   option defaults to `cache.app.taggable` instead of `cache.app`, which only worked with a tag-aware adapter.

 * The `failover` platform is a `Platform` with the `FailoverModelRouter` instead of a `FailoverPlatform`. Its
   `platforms` have to be configured under `ai.platform`; custom services and `cache` platforms are rejected. Put the
   cache around the failover instead:

   ```diff
    ai:
        platform:
            cache:
                cached:
   -                platform: 'ai.platform.openai'
   +                platform: 'ai.platform.failover.main'
                    service: 'cache.app'
            failover:
                main:
   -                platforms: ['ai.platform.cache.cached', 'ai.platform.anthropic']
   +                platforms: ['ai.platform.openai', 'ai.platform.anthropic']
   ```

   The `rate_limiter` limits the failures of a platform: one that reached the limit is skipped until the limiter
   allows new failures. A high limit, like 100 failures per hour, should be lowered.

   Only the configuration of the listed platforms is used. Decorators of a listed platform, like `ai.platform.openai`,
   and changes of a compiler pass to its definition no longer apply inside the failover. Decorate the failover platform
   instead, or listen to the platform events, like `InvocationEvent`, which are dispatched for every provider asked.

 * The default `completions_path` and `embeddings_path` of a `generic` platform no longer start with `/v1`. Add the
   API version to the `base_url`:

   ```diff
    ai:
        platform:
            generic:
                litellm:
   -                base_url: 'http://localhost:4000'
   +                base_url: 'http://localhost:4000/v1'
   ```

 * The `result` of a binary platform call in `Profiler\DataCollector::getPlatformCalls()` is an array with `mime_type`,
   `size` and `data_uri` instead of the raw content, and its `result_type` is `binary` instead of `text`. The
   `data_uri` is only set for audio, image and video results:

   ```diff
    $call = self::getAiDataCollector()->getPlatformCalls()[0];
   -$this->assertSame('text', $call['result_type']);
   -$this->assertSame($audio, $call['result']);
   +$this->assertSame('binary', $call['result_type']);
   +$this->assertSame('data:audio/mpeg;base64,'.base64_encode($audio), $call['result']['data_uri']);
   ```

 * `Profiler\DataCollector::getToolCalls()` no longer contains the failed tool calls that the fault tolerant toolbox
   turned into a result for the model. Use `getToolFailures()` to read them. `assertToolCalled()` and
   `assertToolCallCount()` of `AiAssertionsTrait` count both:

   ```diff
    $collector = self::getAiDataCollector();
   -$this->assertSame('An error occurred while executing tool "weather".', $collector->getToolCalls()[0]->getResult());
   +$this->assertSame('weather', $collector->getToolFailures()[0]['tool_call']->getName());
   ```

 * The `ai.platform.json_schema.describer` tag is removed. Tag a `Symfony\Component\JsonSchema\PropertySchemaEnricher\PropertySchemaEnricherInterface`
   with `ai.platform.json_schema.enricher`, a `ClassSchemaResolverInterface` with `ai.platform.json_schema.class_resolver` or a
   `DefinitionProcessorInterface` with `ai.platform.json_schema.definition_processor` instead.
 * The `ai.platform.json_schema.describer.*` and `ai.toolbox.json_schema.describer` services are removed.

 * The `client` option of the `pinecone` store is removed, the store uses the `http_client` option and the new required
   `api_key` option instead:

   ```diff
    ai:
        store:
            pinecone:
                my_store:
   -                client: 'Probots\Pinecone\Client'
   +                api_key: '%env(PINECONE_API_KEY)%'
                    index_name: 'my-index'
   ```

 * The `top_k` option of the `pinecone` and `s3vectors` stores is renamed to `limit`:

   ```diff
    ai:
        store:
            pinecone:
                my_store:
   -                top_k: 3
   +                limit: 3
   ```

 * The `setup_options` key of the `mariadb`, `mongodb`, `pinecone`, `postgres`, `redis`, `s3vectors` and
   `surrealdb` stores is removed. Its values are store keys, some of them renamed:

   ```diff
    ai:
        store:
            postgres:
                default:
                    dsn: '%env(DATABASE_URL)%'
   -                setup_options:
   -                    vector_size: 1024
   -                    vector_type: halfvec
   +                dimensions: 1024
   +                vector_type: halfvec
   ```

   | Store       | Before                                     | After                         |
   |-------------|--------------------------------------------|-------------------------------|
   | `mariadb`   | `setup_options.dimensions`                 | `dimensions`                  |
   | `mongodb`   | `setup_options.fields`                     | `index_fields`                |
   | `pinecone`  | `setup_options.dimension`, `.metric`       | `dimensions`, `metric`        |
   | `pinecone`  | `setup_options.cloud`, `.region`           | `cloud`, `region`             |
   | `postgres`  | `setup_options.vector_size`                | `dimensions`                  |
   | `postgres`  | `setup_options.vector_type`, `.index_method`, `.index_opclass` | `vector_type`, `index_method`, `index_opclass` |
   | `redis`     | `setup_options.vector_size`                | `dimensions`                  |
   | `s3vectors` | `setup_options.dimension`, `.distance_metric` | `dimensions`, `metric`     |

 * The `redis` store creates an index with 1536 dimensions by default instead of 3072. Set `dimensions: 3072`
   to keep the previous size, documents with a different number of dimensions are not indexed. The `pinecone`
   and `s3vectors` stores no longer require the dimensions, they default to 1536 as well.

 * The `setup_options.force_database_creation` key of the `surrealdb` store is removed, pass the option to
   the command instead:

   ```diff
   -$ php bin/console ai:store:setup ai.store.surrealdb.default
   +$ php bin/console ai:store:setup default --option forceDatabaseCreation=true
   ```

 * The store keys for the vector metric and the number of dimensions are renamed to `metric` and
   `dimensions`:

   | Store             | Before             | After        |
   |-------------------|--------------------|--------------|
   | `elasticsearch`   | `similarity`       | `metric`     |
   | `manticoresearch` | `similarity`       | `metric`     |
   | `mariadb`         | `distance`         | `metric`     |
   | `milvus`          | `metric_type`      | `metric`     |
   | `mongodb`         | `similarity`       | `metric`     |
   | `neo4j`           | `distance`         | `metric`     |
   | `opensearch`      | `space_type`       | `metric`     |
   | `postgres`        | `distance`         | `metric`     |
   | `qdrant`          | `distance`         | `metric`     |
   | `redis`           | `distance`         | `metric`     |
   | `sqlite`          | `distance`         | `metric`     |
   | `sqlite`          | `vector_dimension` | `dimensions` |
   | `supabase`        | `vector_dimension` | `dimensions` |
   | `surrealdb`       | `strategy`         | `metric`     |

 * Store and message store names must be unique across all types, and names like `blog_store` and `blogStore`
   count as the same. Before, the `StoreInterface $blogStore` and `MessageStoreInterface $blogStore` aliases
   pointed to the store defined last. Rename one of the stores:

   ```diff
    ai:
        store:
            memory:
                main: ~
            chromadb:
   -            main:
   +            documents:
                    collection: 'documents'
   ```

 * The type-prefixed `StoreInterface` and `MessageStoreInterface` aliases are removed, use the alias named after
   the store instead:

   ```diff
    public function __construct(
   -    private StoreInterface $chromadbDocuments,
   +    private StoreInterface $documents,
    ) {
    }
   ```

 * The name of a `failover` platform must not match the name of another platform, like `anthropic`. Before, the
   `PlatformInterface $anthropic` alias and the `ai:platform:invoke` command used the platform defined last.
   Names like `azure.main` and `azure_main` count as the same. Rename the failover platform:

   ```diff
    ai:
        platform:
            anthropic:
                api_key: '%env(ANTHROPIC_API_KEY)%'
            failover:
   -            anthropic:
   +            main:
                    platforms: ['ai.platform.anthropic', 'ai.platform.openai']
                    rate_limiter: 'limiter.failover_platform'
   ```

 * The `ai:store:setup`, `ai:store:drop` and `ai:store:clear` commands take the configured name of the store
   instead of its service id, like the `ai:store:index` and `ai:store:retrieve` commands:

   ```diff
   -$ php bin/console ai:store:drop ai.store.chromadb.default --force
   +$ php bin/console ai:store:drop default --force
   ```

 * The root-level `ai.model` option has been removed. Add the models to the `models` option of the
   platform's `model_catalog` instead:

   ```diff
    ai:
        platform:
            lmstudio:
                host_url: '%env(LMSTUDIO_HOST_URL)%'
   -    model:
   -        lmstudio:
   -            qwen3-coder-next:
   -                class: 'Symfony\AI\Platform\Bridge\Generic\CompletionsModel'
   -                capabilities: ['input-messages', 'output-text']
   +            model_catalog:
   +                models:
   +                    qwen3-coder-next:
   +                        class: 'Symfony\AI\Platform\Bridge\Generic\CompletionsModel'
   +                        capabilities: ['input-messages', 'output-text']
   ```

 * The `ai.platform.model_catalog.amazeeai` service has been removed. The amazee.ai platform always
   uses the catalog that fetches its models from the API. To use your own catalog, set the
   `model_catalog` option of the platform.

 * The `ai.platform.model_catalog.aimlapi`, `ai.platform.model_catalog.meta` and
   `ai.platform.model_catalog.replicate` services have been removed, no platform of the bundle uses
   them. If you reference one of them, e.g. as `model_catalog` of a `generic` platform, register the
   catalog class as your own service.

 * The `api_catalog` option of the `huggingface` platform has been removed. Use the `api` option of the
   platform's `model_catalog` instead:

   ```diff
    ai:
        platform:
            huggingface:
                api_key: '%env(HUGGINGFACE_API_KEY)%'
   -            api_catalog: true
   +            model_catalog:
   +                api: true
   ```

 * The `exclude_tool_messages` agent option has been removed, tool messages never reach the caller's `MessageBag`
   anymore.

 * The `ai.chat.message_bag.normalizer` service has been renamed to `ai.platform.message_normalizer`.

 * The configured message stores are the stores of the Agent component and implement
   `Symfony\AI\Agent\MessageStore\MessageStoreInterface`:

   ```diff
   -public function __construct(private \Symfony\AI\Chat\MessageStoreInterface $messageStore)
   +public function __construct(private \Symfony\AI\Agent\MessageStore\MessageStoreInterface $messageStore)
   ```

 * The `chat` option has been removed together with the Chat component, as well as the `ai.chat.*` services, the
   `ChatInterface` aliases and the chats of the profiler. Use the `message_store` option of the agent instead:

   ```diff
    ai:
        agent:
            youtube:
                model: 'gpt-5-mini'
   +            message_store: 'ai.message_store.cache.youtube'
   -    chat:
   -        youtube:
   -            agent: 'ai.agent.youtube'
   -            message_store: 'ai.message_store.cache.youtube'
   ```

 * The `identifier` option of the `memory` message store is removed, the store keeps each conversation by its ID:

   ```diff
    ai:
        message_store:
            memory:
   -            default:
   -                identifier: chat
   +            default: ~
   ```

 * Every platform accepts several named instances. The flat configuration stays valid and is read as the instance
   `default`, but the container changes for code that reads it:

   * `ai.platform.<type>` is an alias of `ai.platform.<type>.default`. `$container->getDefinition('ai.platform.openai')`
     throws, use `findDefinition()` or the id `ai.platform.openai.default`. Compiler passes that read the definition by
     the old id have to do the same. `platform: 'ai.platform.openai'` in an agent keeps working.
   * The service of the `default` instance carries two `ai.platform` tags, `openai.default` first and `openai` second.
     Code that reads `$tags[0]['name']` sees `openai.default`.

Chat
----

 * The Chat component has been removed. Pass a message store to the agent instead, it continues and saves the
   conversation of a `MessageBag` by its ID:

   ```diff
   -$chat = new Chat($agent, new MessageStore($redis, 'chat'));
   -$chat->initiate(new MessageBag(Message::forSystem('You are a helpful assistant.')));
   -$answer = $chat->submit(Message::ofUser('Hello'));
   +$agent = new Agent($platform, 'gpt-5-mini', [
   +    new SystemPromptInputProcessor('You are a helpful assistant.'),
   +], messageStore: new MessageStore($redis, 'chat'));
   +$answer = $agent->call(MessageBag::forId($conversationId, Message::ofUser('Hello')));
   ```

 * `Symfony\AI\Chat\MessageNormalizer` has been removed. Use `Symfony\AI\Platform\Serializer\MessageNormalizer` instead, which no longer
   needs the `ToolCallNormalizer` next to it. It still reads messages persisted with the old format, but writes all
   content as `parts`, and no longer adds `addedAt` to the metadata of denormalized messages:

   ```diff
   -use Symfony\AI\Chat\MessageNormalizer;
   +use Symfony\AI\Platform\Serializer\MessageNormalizer;

    $serializer = new Serializer([
        new ArrayDenormalizer(),
   -    new ToolCallNormalizer(),
        new MessageNormalizer(),
    ], [new JsonEncoder()]);
   ```

 * The message store bridges have moved to the Agent component. Their packages keep their names, the classes move to
   the `Symfony\AI\Agent\Bridge` namespace and implement `Symfony\AI\Agent\MessageStore\MessageStoreInterface`,
   which keeps each conversation by the ID of its `MessageBag`:

   ```diff
   -use Symfony\AI\Chat\Bridge\Redis\MessageStore;
   +use Symfony\AI\Agent\Bridge\Redis\MessageStore;
   ```

   A custom store must keep `getParent()` and `getContinuation()` of the `MessageBag` in `save()` and `load()`, as the
   `MessageBagNormalizer` does, otherwise the agent loses the branch of a compacted conversation. Its `delete()` method
   must delete all conversations whose IDs `Symfony\AI\Agent\MessageStore\ConversationChain::ids()` returns.

 * `Command\SetupStoreCommand`, `Command\DropStoreCommand` and `TraceableMessageStore` have moved to the Agent
   component, use `Symfony\AI\Agent\Command\SetupMessageStoreCommand`, `Symfony\AI\Agent\Command\DropMessageStoreCommand`
   and `Symfony\AI\Agent\MessageStore\TraceableMessageStore` instead.

 * The message store bridges store the conversation as one serialized `MessageBag`, and don't read the messages
   stored by the previous version. A custom serializer passed to a store must (de)normalize a `MessageBag`, e.g. with
   `Symfony\AI\Platform\Serializer\MessageBagNormalizer`. The table of `DoctrineDbalMessageStore` has the columns
   `id`, `version`, `messages` and `updated_at`. `setup()` keeps an existing table, so remove the old table first
   (its name defaults to the name of the message store) and set up the store again:

   ```bash
   $ php bin/console dbal:run-sql 'DROP TABLE main'
   $ php bin/console ai:message-store:setup ai.message_store.doctrine.dbal.main
   ```

 * The `Cache`, `Pogocache` and `Session` message stores no longer implement `ManagedMessageStoreInterface`, they have
   nothing to set up. Their `drop()` method has been removed, use `delete()` to remove a single conversation with its branches.

 * The message stores keep the type of objects in the message metadata. Their default serializer throws a
   `NotNormalizableValueException` for an object it has no normalizer for, e.g. a `DateTimeImmutable`. Pass a
   serializer with a normalizer for it:

   ```php
   use Symfony\AI\Agent\Bridge\Redis\MessageStore;
   use Symfony\AI\Agent\Toolbox\Source\SourceCollectionNormalizer;
   use Symfony\AI\Platform\Serializer\MessageBagNormalizer;
   use Symfony\Component\Serializer\Encoder\JsonEncoder;
   use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
   use Symfony\Component\Serializer\Serializer;

   $store = new MessageStore($redis, 'chat', new Serializer([
       new MessageBagNormalizer(),
       new SourceCollectionNormalizer(),
       new DateTimeNormalizer(),
   ], [new JsonEncoder()]));
   ```

MCP Bundle
----------

 * The bundle and `symfony/ai-mcp-tool` require `mcp/sdk` 0.10. It contains BC breaks that reach code written against
   the SDK directly, see its [changelog](https://github.com/modelcontextprotocol/php-sdk/blob/v0.10.0/CHANGELOG.md).

 * A handshake-era session only serves the user that opened it, identified by `getUserIdentifier()` of the authenticated
   user or by the `mcp.principal` request attribute. The server answers other users, and sessions opened before the
   upgrade, with HTTP `404`, and clients have to open a new session. The authenticated user takes precedence over the
   principal of an SDK access token.

 * `cache.mcp.sessions` and `cache.mcp.notifications` are PSR-6 cache pools instead of PSR-16 services. Code that
   injects them as `Psr\SimpleCache\CacheInterface` has to use `Psr\Cache\CacheItemPoolInterface`. Sessions and
   notifications stored before the upgrade are lost once, because the pools use their own namespace. The bundle no
   longer requires `psr/simple-cache`.

 * Server and client names keep their hyphens. Before, `my-server` was turned into `my_server`. Names that already
   contain an underscore, like `my-own_server`, were never converted and do not change.

   For a server named `my-server`, the default path is now `/mcp/my-server` and the route is
   `_mcp_endpoint_my-server`. Update the `access_control` rules and firewall patterns that match the old path:
   a rule for `^/mcp/my_server` no longer protects the endpoint. The service ids are `mcp.server.my-server.*`, and the
   STDIO command is `mcp:server my-server`. The default session directory and session prefix change too, so existing
   sessions are lost and MCP clients have to start a new session.

   For a client named `my-client` that connects to a server named `my-server`, the service ids are now
   `mcp.client.my-client` and `mcp.client.my-client.server.my-server`, and the connection is returned by
   `$client->get('my-server')`. The `mcp_server` option of the AI Bundle must be `my-client.my-server`. The default
   prefix of the remote tools changes from `my_server_` to `my-server_`, so the model sees other tool names. Set the
   `prefix` option to `my_server_` to keep them.

   The `initialize` handshake also sends the names with their hyphens. To keep the previous names, replace the hyphens
   with underscores in your configuration:

   ```diff
    mcp:
        servers:
   -        my-server:
   +        my_server:
   ```

Mate
----

 * `symfony/ai-mate` no longer requires `symfony/ai-mate-composer-plugin`, which is being removed. The `symfony/ai-mate` Symfony Flex
   recipe adds `vendor/bin/mate discover --composer --ignore-missing-file` to `auto-scripts`, which Symfony
   applications run after `composer install` and `composer update`. Projects without Flex, or without an
   `auto-scripts` hook, add the commands to their `composer.json`. The guard keeps `composer install --no-dev` working when `symfony/ai-mate` is a dev dependency:

   ```diff
    {
        "scripts": {
   +        "post-install-cmd": ["@php -r \"is_file('vendor/bin/mate') && passthru(escapeshellarg(PHP_BINARY).' vendor/bin/mate discover --composer --ignore-missing-file');\""],
   +        "post-update-cmd": ["@php -r \"is_file('vendor/bin/mate') && passthru(escapeshellarg(PHP_BINARY).' vendor/bin/mate discover --composer --ignore-missing-file');\""]
        }
    }
   ```

 * `mate init` and `mate discover` no longer write `mate/AGENT_INSTRUCTIONS.md`, and the managed
   block in `AGENTS.md` no longer points at it. The tool guidance lives in the skills that
   `discover` installs into `.agents/skills/` and `.claude/skills/`. An existing file is left in
   place and is no longer updated. Delete it, and drop any reference to it from your own agent
   instructions.

 * The `extra.ai-mate.instructions` key in `composer.json` was removed, along with the
   `agent_instructions` key in the JSON output of `debug:extensions`. A package that declares only
   `instructions` is no longer discovered as an extension. Move the content of your
   `INSTRUCTIONS.md` into the skill of the tools it describes and ship that skill through
   `extra.ai-mate.skills`:

   ```diff
    "extra": {
        "ai-mate": {
            "scan-dirs": ["src"],
   -        "instructions": "INSTRUCTIONS.md"
   +        "skills": ["skills"]
        }
    }
   ```

 * `Agent\AgentInstructionsAggregator` was removed. `Agent\AgentInstructionsMaterializer` no longer
   takes an aggregator in its constructor, `synchronizeFromCurrentInstructionsFile()` was replaced by
   `materializeForExtensions()` without arguments, and its result no longer has an
   `instructions_file_updated` key.

Platform
--------

 * `Bridge\Cache\CachePlatform` caches every call when its `$cacheKey` argument is set, which had no effect before. Leave
   it out to cache only the calls with the `prompt_cache_key` option:

   ```diff
   -$platform = new CachePlatform($platform, cache: $cache, cacheKey: 'chat');
   +$platform = new CachePlatform($platform, cache: $cache);
   ```

   Inputs that no `CacheKeyGenerator` supports are sent to the platform without caching them, instead of throwing an
   `InvalidArgumentException`.

   A call that isn't cached yet no longer waits for the provider in `invoke()`. Its errors are thrown when the result is
   read, and only then the result is stored and has the `cached`, `cache_key` and `cached_at` metadata:

   ```diff
   +$deferredResult = $platform->invoke('gpt-5-mini', $messages);
    try {
   -    $deferredResult = $platform->invoke('gpt-5-mini', $messages);
   +    $text = $deferredResult->asText();
    } catch (RateLimitExceededException $e) {
   ```

 * `Bridge\Failover\FailoverPlatform` and `Bridge\Failover\FailoverPlatformFactory` have been removed.
   Use a `Platform` with several providers and the `Bridge\Failover\FailoverModelRouter`:

   ```diff
   -$platform = new FailoverPlatform([
   -    OpenAiFactory::createPlatform($openAiKey),
   -    AnthropicFactory::createPlatform($anthropicKey),
   -], $rateLimiterFactory, logger: $logger);
   +$platform = new Platform([
   +    OpenAiFactory::createProvider($openAiKey),
   +    AnthropicFactory::createProvider($anthropicKey),
   +], new FailoverModelRouter(['gpt-6-astra' => ['claude-fable-5-1']], $rateLimiterFactory, $logger));
   ```

   When all providers fail, the last failure is thrown instead of a `RuntimeException` with "All platforms failed.".

 * The return type of `Bridge\Mistral\SpeechToText\ResultConverter::convert()` changed from `TextResult` to
   `ObjectResult|TextResult`. It only returns an `ObjectResult` when the new `verbose` option is set.

 * The default `completionsPath` and `embeddingsPath` of the Generic bridge are `/chat/completions` and
   `/embeddings` instead of `/v1/chat/completions` and `/v1/embeddings`. Add the API version to the base URL:

   ```diff
   -$platform = Factory::createPlatform('https://api.example.com', $apiKey);
   +$platform = Factory::createPlatform('https://api.example.com/v1', $apiKey);
   ```

 * The Anthropic result converter throws `Exception\ContentFilterException` when a response stops with the `refusal`
   stop reason before any text, buffered or streamed. Before, a buffered response threw a generic
   `Exception\RuntimeException` ("Response does not contain any content.") or returned its thinking alone, and a
   streamed one ended without content. A refusal that only carries a `tool_use` block throws as well, where the
   tool call was returned before. A refusal after the text started still returns the partial text with the
   `CONTENT_FILTER` finish reason.

 * The `Question\*` and `Answer\*` classes of the Decision bridge moved to the Platform component:

   ```diff
   -use Symfony\AI\Platform\Bridge\Decision\Question\NoulQuestion;
   +use Symfony\AI\Platform\Decision\Question\NoulQuestion;
   ```

 * The `Evaluation` of the Decision bridge has been removed. Pass the state as the input and the questions as the
   `questions` option:

   ```diff
   -$result = $platform->invoke('jev-latest', new Evaluation($ticket, $questions, [$image]));
   +$result = $platform->invoke('jev-latest', new Collection($ticket, $image), ['questions' => $questions]);
   ```

 * The questions of the Decision bridge are no longer serialized with `jsonSerialize()`, the contract of each platform
   normalizes them. A custom `Contract` of the TypeSafe, Ollama or OpenRouter platform needs the `InputNormalizer` and
   the `QuestionNormalizer` of the Decision bridge. A custom model client receives the normalized input as payload and
   the normalized questions as the `questions` option, without `RequestBodyBuilder`:

   ```diff
   -$contract = Contract::create();
   +$contract = Contract::create([new InputNormalizer(), new QuestionNormalizer()]);

   -'json' => RequestBodyBuilder::build($model, $payload),
   +'json' => ['model' => $model->getName()] + $payload + ['questions' => (object) $options['questions']],
   ```

 * The `fromArray()` methods of `NoulAnswer`, `ChoiceAnswer` and `ScoreAnswer` have been removed, use their
   constructors instead.

 * The normalizers passed to `OpenResponsesContract::create()`, and so to `OpenAiContract::create()` and
   `PerplexityContract::create()`, come before the default normalizers. A custom normalizer for a type that a default
   one handles, like `MessageBag` or `Text`, now replaces the default one.

 * The instructions of `NoulQuestion`, `ChoiceQuestion` and `ScoreQuestion` must be strings, and a `ChoiceQuestion`
   requires at least two options.

 * `Contract\JsonSchema\Factory` is built on the `symfony/json-schema` component. The `Contract\JsonSchema\Describer`
   and `Contract\JsonSchema\Subject` namespaces are removed: implement the component's `PropertySchemaEnricherInterface`,
   `ClassSchemaResolverInterface` or `DefinitionProcessorInterface` instead of a describer, and pass them to the factory:

   ```diff
   -$factory = new Factory(new Describer([
   -    new SerializerDescriber(),
   -    new TypeInfoDescriber(),
   -    new MethodDescriber(),
   -    new PropertyInfoDescriber(),
   -    new SchemaAttributeDescriber($providers),
   -]));
   +$factory = new Factory([
   +    new ValidatorConstraintsEnricher(),
   +    new AttributePropertySchemaEnricher(),
   +    new SchemaAttributeEnricher($providers),
   +]);
   ```
 * An untyped `array` property no longer gets an `items` keyword.

 * The Serializer's `#[SerializedName]` attribute applies to structured output: the generated schema uses the serialized
   name as the key, and `StructuredOutput\Serializer` reads the model's answer with that key. The other Serializer
   metadata is honored when the answer is deserialized as well: a constructor argument with `#[Ignore]` needs a default
   value, a `#[Context]` date format applies to the model's answer, and a property with `#[SerializedPath]` is nested
   under that path in the schema and in the answer.

 * The `#[Schema]` attribute has been removed. Use `#[JsonSchemaConstraint]` of the `symfony/json-schema` component for
   the JSON Schema keywords, `#[JsonSchemaProvider]` instead of the `provider` and `context` arguments, and
   `#[JsonSchemaFile]` instead of the `ref` argument:

   ```diff
   -use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
   +use Symfony\AI\Platform\Contract\JsonSchema\Attribute\JsonSchemaFile;
   +use Symfony\AI\Platform\Contract\JsonSchema\Attribute\JsonSchemaProvider;
   +use Symfony\Component\JsonSchema\Attribute\JsonSchemaConstraint;

    public function __invoke(
   -    #[Schema(pattern: '^ORD-\d{4}$', description: 'The order reference')]
   +    #[JsonSchemaConstraint(pattern: '^ORD-\d{4}$', description: 'The order reference')]
        string $reference,
   -    #[Schema(enum: ['low', 'high'], provider: StatusProvider::class, context: ['scope' => 'orders'])]
   +    #[JsonSchemaConstraint(enum: ['low', 'high'])]
   +    #[JsonSchemaProvider(StatusProvider::class, context: ['scope' => 'orders'])]
        string $status,
   -    #[Schema(ref: __DIR__.'/address.json')]
   +    #[JsonSchemaFile(__DIR__.'/address.json')]
        array $address,
    ): string
   ```

   The `example` and `const` arguments keep their names, but the generated schema uses `examples` and a single-value
   `enum` for them. The `minContains`, `maxContains` and `dependentRequired` arguments have no replacement.

   The attributes are silently ignored on the parameter of a setter or of a constructor that doesn't promote it: nothing
   throws, the constraints are just missing from the schema. Search for `#[Schema]` on such parameters and move the
   attributes to the property.

 * `MessageBag` is immutable. `add()`, `prepend()` and `removeSystemMessage()` have been removed, use the methods
   returning a copy instead, and `replace()` returns a copy as well:

   ```diff
   -$messages->add(Message::ofUser('Hello'));
   -$messages->prepend(Message::forSystem('You are a pirate.'));
   +$messages = $messages->with(Message::ofUser('Hello'));
   +$messages = $messages->withSystemMessage(Message::forSystem('You are a pirate.'));
   ```

 * `CachePlatform` keys message bags by their content and includes the options in the key, so results cached
   before the upgrade are not used anymore.

 * `MessageBag::latestAs()` only returns the built-in message class of the role, like `UserMessage` for `Role::User`.
   Custom `MessageInterface` implementations are skipped, so iterate the bag to find them instead:

   ```diff
   -$message = $messages->latestAs(Role::User);
   +$message = null;
   +foreach ($messages as $candidate) {
   +    if (Role::User === $candidate->getRole()) {
   +        $message = $candidate;
   +    }
   +}
   ```

 * The ClaudeCode and Codex bridges no longer return the tools the CLI ran itself as `ToolCallResult` parts, so an
   agent no longer tries to run them. MCP tool calls come back as `McpCallResult` parts, other tools as
   `CustomToolCallResult` parts. The ClaudeCode stream no longer emits `ToolCallComplete` for them, it still
   reports them with `ToolCallStart` and `ToolInputDelta`. Read the calls from the parts of a `MultiPartResult`:

   ```diff
   -$toolCalls = $result->asToolCallResult()?->getContent() ?? [];
   +$toolCalls = array_filter(
   +    $result->getContent(),
   +    static fn (ResultInterface $part): bool => $part instanceof McpCallResult || $part instanceof CustomToolCallResult,
   +);
   ```

 * The Claude Code and Codex bridges throw a `MissingModelSupportException` when the `tools` option holds tool
   definitions, for example from an agent with a toolbox. The CLIs only run their own tools and cannot call the tools
   of the application. Before, Claude Code got `--tools Array` and ran without any built-in tool, and `codex exec`
   rejected the call. Use these platforms with an agent without a toolbox.

 * The Codex bridge throws an `InvalidArgumentException` for the `tools` and `allowed_tools` options. They were passed
   as `--allowedTools`, which `codex exec` rejects. Remove them:

   ```diff
   -$platform->invoke('gpt-5.4', $messages, ['allowed_tools' => ['Bash']]);
   +$platform->invoke('gpt-5.4', $messages);
   ```

 * The Claude Code and Codex bridges now send images to the CLI and throw a `MissingModelSupportException` for audio
   input. The Codex bridge throws an `InvalidArgumentException` for an `ImageUrl`. Before, both were dropped without an
   error. Pass a local or binary `Image` to Codex instead. Models added to the catalog need `Capability::INPUT_IMAGE`
   to receive images.

 * The Anthropic result converter throws `Exception\MaxOutputTokensException` when the output token limit cuts a
   buffered response that does not end in text, as the streamed converter already did. This also applies to the
   Messages API of Bedrock Mantle. Before, such a response came back with the `LENGTH` finish reason: a
   `ThinkingResult` when the model was still thinking, or the result of a server tool like web search or code
   execution, alone or in a `MultiPartResult`. Text that came before the cut thinking or tool block is not returned
   anymore. A response without content or with only redacted thinking threw a generic `Exception\RuntimeException`.
   A response cut inside its text still returns the partial text with the `LENGTH` finish reason, so keep reading it
   and catch the exception in addition:

   ```diff
   -$result = $platform->invoke($model, $messages)->getResult();
   +try {
   +    $result = $platform->invoke($model, $messages)->getResult();
   +} catch (MaxOutputTokensException $e) {
   +    // no usable answer, text before the cut is not returned: raise the output token budget or reduce the request scope
   +}
   +
    if ($result->getMetadata()->get('finish_reason')?->is(FinishReasonCase::LENGTH)) {
        // partial text
    }
   ```

 * Calling a model throws `Exception\TransportException` instead of the `TransportExceptionInterface` of the HTTP
   client when the provider can't be reached or the connection is lost, also while reading a stream. It implements
   `Exception\RetryableExceptionInterface`, and `getPrevious()` returns the exception of the HTTP client:

   ```diff
   -use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
   +use Symfony\AI\Platform\Exception\TransportException;

    try {
        $text = $platform->invoke($model, $messages)->asText();
   -} catch (TransportExceptionInterface $e) {
   +} catch (TransportException $e) {
        // try again later
    }
   ```

 * The job clients, `Bridge\Bedrock\BedrockClient` and `Bridge\Replicate\Client::get()` throw the same exceptions as
   calling a model, instead of those of the HTTP client or of AsyncAws. This also applies to the items of a batch,
   which are read while you iterate over them. Catch `Exception\ExceptionInterface` for all of them, or
   `Exception\RetryableExceptionInterface` when the same call may work later:

   ```diff
   -use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
   +use Symfony\AI\Platform\Exception\RetryableExceptionInterface;

    try {
        $status = $jobClient->getStatus($handle);
   -} catch (TransportExceptionInterface $e) {
   +} catch (RetryableExceptionInterface $e) {
        // ask again later
    }
   ```

   `Job\JobHandle::toString()` throws an `Exception\InvalidArgumentException` instead of a `\JsonException`.

 * Calling a model or a model catalog doesn't throw the other exceptions of the HTTP client or a `\JsonException`
   anymore. When you call a model, an error status throws the matching exception of the platform (e.g.
   `Exception\AuthenticationException` for a 401). A response that can't be decoded throws an
   `Exception\RuntimeException`, and a request that can't be encoded an `Exception\InvalidArgumentException`. A model
   catalog that can't be loaded because of an error status throws an `Exception\RuntimeException`. If you read details
   from the original exception, like the error code of AWS, get it with `getPrevious()`. Catch
   `Exception\ExceptionInterface` for all of them:

   ```diff
   -use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
   +use Symfony\AI\Platform\Exception\ExceptionInterface;

    try {
        $text = $platform->invoke($model, $messages)->asText();
    } catch (ExceptionInterface $e) {
        // the call failed
    }
   ```

 * `StructuredOutput\ResponseFormatFactoryInterface::create()` has a new `$context` argument. Add it to your
   implementations and pass it to the JSON Schema factory, the `missing_properties_only` option needs it:

   ```diff
   -public function create(string $responseClass): array
   +public function create(string $responseClass, array $context = []): array
    {
   -    $schema = $this->schemaFactory->buildProperties($responseClass);
   +    $schema = $this->schemaFactory->buildProperties($responseClass, $context);
   ```

 * The model catalogs pass the label of a model as fourth constructor argument to its class, if it has one. All models
   of the ModelsDev bridge have a label, and so do the definitions returned by `getModels()`. If your own model class
   has a constructor, add the `$label` argument to it and pass it to the parent, otherwise the label is lost and
   `getLabel()` returns the model name. If it has another fourth argument, move that one behind `$label`:

   ```diff
    public function __construct(
        string $name,
        array $capabilities = [],
        array $options = [],
   +    ?string $label = null,
        private readonly string $region = 'eu',
    ) {
   -    parent::__construct($name, $capabilities, $options);
   +    parent::__construct($name, $capabilities, $options, $label);
    }
   ```

Store
-----

 * `Document\Loader\RssFeedLoader` derives the id of each item from the feed URL and the item's guid, or its link
   without a guid, so that items of different feeds never share an id. A guid that is a UUID is no longer used as the
   id. All ids change, the `id` metadata too, and changing the URL of a feed changes the ids of its items. Documents
   indexed before keep their old id, so indexing a feed again adds its items a second time: remove them first, or
   clear the store with `ai:store:clear` and index all its sources again.

 * Postgres text and hybrid queries now require a generated `search_tsv` column. Run `Store::setup()` once for
   each existing table during the upgrade, before serving queries with the new version:

   ```diff
   +$store->setup();
    $store->query($query);
   ```

   Adding the stored column backfills existing rows and takes a table lock; schedule this outside normal query
   traffic for large stores. The `search_tsv` name is reserved and cannot be used for `vectorFieldName`.
   Changing the configured language requires rebuilding the generated column; `setup()` leaves existing columns unchanged.
   An expression index on `to_tsvector(...)` created by hand is not used anymore, because the queries read the column.

 * The Pinecone store no longer uses `probots-io/pinecone-php`, which pulls in the vulnerable `saloonphp/saloon` 3.x.
   `Bridge\Pinecone\Store` takes an `HttpClientInterface` and the API key instead of a `Probots\Pinecone\Client`.
   The index host is looked up through the Pinecone control plane. Use the `indexHost` and `controlPlaneUrl` arguments
   to skip the lookup or to use Pinecone Local. The `filter` is no longer sent when removing documents, since Pinecone
   rejects a filter combined with ids. `Bridge\Pinecone\DescribeIndexStats` is removed:

   ```diff
   -use Probots\Pinecone\Pinecone;
   +use Symfony\Component\HttpClient\HttpClient;

   -$store = new Store(Pinecone::client($apiKey, $indexHost), 'my-index');
   +$store = new Store(HttpClient::create(), $apiKey, 'my-index', indexHost: $indexHost);
   ```

 * `Document\EmbeddableDocumentInterface` is renamed to `Document\DocumentInterface`:

   ```diff
   -use Symfony\AI\Store\Document\EmbeddableDocumentInterface;
   +use Symfony\AI\Store\Document\DocumentInterface;

   -final class ArticleDocument implements EmbeddableDocumentInterface
   +final class ArticleDocument implements DocumentInterface
   ```

 * All stores read the `limit` option for the number of documents returned by `query()`. The options the stores
   read before are removed: `maxItems` (`InMemory\Store`, Cache, Sqlite), `max_items` (Supabase), `k`
   (Elasticsearch, ManticoreSearch, Typesense, Vektor), `size` (OpenSearch) and `topK` (Pinecone, S3Vectors).
   On OpenSearch, `k` stays as the number of neighbors searched per shard and defaults to `limit`. The `topK` argument
   of the Pinecone and S3Vectors stores and the `maxItems` argument of `Distance\DistanceCalculator::calculate()` are
   renamed to `limit` as well.
   `EventListener\RerankerListener` reads `limit` instead of `topK` as well, and the `topK` arguments of its constructor
   and of `Reranker\RerankerInterface::rerank()` are renamed to `limit`. To rerank more documents than the `limit`, pass
   its `overFetchFactor` argument and register it on `PreQueryEvent` too:

   ```diff
   -$store->query($query, ['maxItems' => 10]);
   +$store->query($query, ['limit' => 10]);

   -$dispatcher->addListener(PostQueryEvent::class, new RerankerListener($reranker));
   -$retriever->retrieve($query, ['maxItems' => 20, 'topK' => 5]);
   +$rerankerListener = new RerankerListener($reranker, overFetchFactor: 4);
   +$dispatcher->addListener(PreQueryEvent::class, $rerankerListener);
   +$dispatcher->addListener(PostQueryEvent::class, $rerankerListener);
   +$retriever->retrieve($query, ['limit' => 5]);
   ```

 * `Command\SetupStoreCommand` no longer accepts the setup options of the stores as second constructor
   argument. Pass runtime options with `--option name=value` instead.

 * The Elasticsearch, MariaDB, MongoDB, OpenSearch, Pinecone, Postgres, Redis and S3 Vectors stores take
   the definition of their index as constructor arguments, and their `setup()` throws an
   `InvalidArgumentException` when it receives options:

   ```diff
   -$store = new Store($pdo, 'documents');
   -$store->setup(['vector_size' => 1024, 'vector_type' => 'halfvec']);
   +$store = new Store($pdo, 'documents', dimensions: 1024, vectorType: 'halfvec');
   +$store->setup();
   ```

   | Store         | `setup()` option                                     | Constructor argument                       |
   |---------------|------------------------------------------------------|--------------------------------------------|
   | Elasticsearch | `dimensions`, `similarity`                           | `dimensions`, `metric`                     |
   | MariaDB       | `dimensions`                                         | `dimensions`                               |
   | MongoDB       | `fields`                                             | `indexFields`                              |
   | OpenSearch    | `dimensions`, `space_type`                           | `dimensions`, `metric`                     |
   | Pinecone      | `dimension`, `metric`, `cloud`, `region`             | `dimensions`, `metric`, `cloud`, `region` |
   | Postgres      | `vector_size`, `vector_type`, `index_method`, `index_opclass` | `dimensions`, `vectorType`, `indexMethod`, `indexOpclass` |
   | Redis         | `vector_size`, `index_method`, `extra_schema`        | `dimensions`, `indexMethod`, `extraSchema` |
   | S3 Vectors    | `dimension`, `distanceMetric`, `dataType`, `metadata`, `encryption.kmsKeyId`, `tags` | `dimensions`, `metric`, `dataType`, `metadataConfiguration`, `kmsKeyId`, `tags` |

   The Pinecone and S3 Vectors stores no longer require a dimension, it defaults to 1536.

 * The `remove()` and `clear()` methods of the stores throw an `InvalidArgumentException` when they receive an option
   they do not support. Most stores ignored such options before, so `clear()` with a `filter` removed all documents:

   ```diff
   -$store->remove($ids, ['filter' => ['category' => 'documentation']]);
   +$store->remove($ids);

   -$store->clear(['filter' => ['category' => 'documentation']]);
   +$store->clear();
   ```

   Only these options are supported: `deleteAll` for `remove()` of the Pinecone store, and `batch_size` for `clear()`
   of the AzureSearch, ChromaDb, Cloudflare, Neo4j and S3 Vectors stores. All stores also accept
   `http_options` in `remove()` and `clear()`. `CombinedStore` passes the options to both
   stores, so when only the second one rejects them, the documents are already removed from the first one.

 * The Redis `Store::setup()` creates an index with 1536 dimensions instead of 3072. Pass `dimensions: 3072`
   to keep the previous size, for example for Gemini embeddings. Existing indexes are kept.

 * The constructor and factory arguments for the vector metric and the number of dimensions are renamed to
   `metric` and `dimensions`. Update calls that use named arguments:

   ```diff
    $store = new Store(
        // ...
   -    embeddingsDimension: 768,
   -    embeddingsDistance: 'Cosine',
   +    dimensions: 768,
   +    metric: 'Cosine',
    );
   ```

   | Store           | Before                                       | After                     |
   |-----------------|----------------------------------------------|---------------------------|
   | Elasticsearch   | `similarity`                                 | `metric`                  |
   | ManticoreSearch | `similarity`                                 | `metric`                  |
   | MariaDB         | `distance`                                   | `metric`                  |
   | Meilisearch     | `embeddingsDimension`                        | `dimensions`              |
   | Milvus          | `metricType`                                 | `metric`                  |
   | MongoDB         | `embeddingsDimension`, `similarity`          | `dimensions`, `metric`    |
   | Neo4j           | `embeddingsDimension`, `embeddingsDistance`  | `dimensions`, `metric`    |
   | OpenSearch      | `spaceType`                                  | `metric`                  |
   | Postgres        | `distance`                                   | `metric`                  |
   | Qdrant          | `embeddingsDimension`, `embeddingsDistance`  | `dimensions`, `metric`    |
   | Redis           | `distance`                                   | `metric`                  |
   | SQLite          | `vectorDimension`, `distance` (`VecStore`)   | `dimensions`, `metric`    |
   | Supabase        | `vectorDimension`                            | `dimensions`              |
   | SurrealDB       | `embeddingsDimension`, `strategy`            | `dimensions`, `metric`    |
   | Typesense       | `embeddingsDimension`                        | `dimensions`              |

 * The `Distance` enums of the MariaDB, Postgres, Redis and SQLite stores and the `Similarity` enum of the MongoDB
   store are renamed to `Metric`, with the same cases:

   ```diff
   -use Symfony\AI\Store\Bridge\Postgres\Distance;
   +use Symfony\AI\Store\Bridge\Postgres\Metric;

   -$store = new Store($pdo, 'documents', distance: Distance::Cosine);
   +$store = new Store($pdo, 'documents', metric: Metric::Cosine);
   ```

 * `StoreInterface` has a new `find()` method, returning a document by id, or `null` when the store has none. Custom
   stores have to implement it:

   ```diff
    final class MyStore implements StoreInterface
    {
        // ...
   +
   +    public function find(string $id, array $options = []): ?VectorDocumentInterface
   +    {
   +        return $this->connection->findDocument($id);
   +    }
    }
   ```

 * `StoreInterface::add()` takes an `array $options = []` second argument, like `remove()`, `clear()` and
   `query()`. Custom store implementations and decorators must add it to their signature:

   ```diff
   -public function add(VectorDocumentInterface|array $documents): void
   +public function add(VectorDocumentInterface|array $documents, array $options = []): void
   ```

   Every bundled store accepts `StoreOptions::HTTP_OPTIONS` (`http_options`) here as well as in `remove()` and
   `clear()`, and throws on options it doesn't know. Custom stores should accept it too, as
   `DocumentProcessor` and `CombinedStore` pass it on.

 * The AzureSearch, ClickHouse, Elasticsearch, ManticoreSearch, Meilisearch, Milvus, Neo4j, OpenSearch, Pinecone, Qdrant,
   SurrealDb, Typesense and Weaviate stores no longer throw the exceptions of the HTTP client. An invalid URL or
   request option leads to an `Exception\InvalidArgumentException`, every other failure to an
   `Exception\RuntimeException`. The code of the exception is the HTTP status when the HTTP client reported an error
   status, and the exception of the HTTP client is the previous one:

   ```diff
   -use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
   +use Symfony\AI\Store\Exception\ExceptionInterface;

    try {
        $store->add($documents);
    } catch (ExceptionInterface $exception) {
        // ...
    }
   ```

UPGRADE FROM 0.14 to 0.15
=========================

MCP Bundle
----------

 * The bundle and `symfony/ai-mcp-tool` require `mcp/sdk` `^0.9`. The SDK's 0.9.0 release contains BC breaks that
   reach code written against it directly, see its [changelog](https://github.com/modelcontextprotocol/php-sdk/blob/main/CHANGELOG.md).
   For example, `#[CompletionProvider]` no longer accepts `providerClass`, use `provider` instead:

   ```diff
   -#[CompletionProvider(providerClass: TalkSlugProvider::class)]
   +#[CompletionProvider(provider: TalkSlugProvider::class)]
   ```

 * A client under `mcp.clients` without `protocol_version` now speaks the SDK's new default, `2026-07-28`, and falls
   back to the `initialize` handshake on `2025-11-25` only when the server does not speak the modern era. Against a
   server that speaks both, the server can no longer reach the client's `roots` and `sampling` handlers. Pin the
   revision to keep them:

   ```diff
    mcp:
        clients:
            research:
   +            protocol_version: '2025-11-25'
   ```

 * `ServerConnectionInterface` has a new `getServerCapabilities()` method. Classes implementing the interface
   must add it, returning the `Mcp\Schema\ServerCapabilities` the remote server declared, or `null` before
   connecting.

 * The HTTP transport rejects a request with an `Origin` header that is neither the MCP endpoint's own origin nor
   listed in the new `http.allowed_origins` option. Before, an origin passed when its host was in `allowed_hosts`.
   List the origins of your cross-origin clients, with scheme and port:

   ```diff
    mcp:
        servers:
            default:
                http:
   +                allowed_origins: ['http://localhost:6274']
   ```

Platform
--------

 * `Test\InMemoryPlatform` has been removed. Use `Test\MockPlatformFactory::createPlatform()` instead.
   It returns a real `Platform`, so the closure receives the payload and options after the contract
   converted them (for example tools as arrays instead of `Tool` objects). Platform events are dispatched
   when an event dispatcher is passed.

   ```diff
   -use Symfony\AI\Platform\Test\InMemoryPlatform;
   +use Symfony\AI\Platform\Test\MockPlatformFactory;

   -$platform = new InMemoryPlatform('Fake result');
   +$platform = MockPlatformFactory::createPlatform('Fake result');
   ```

 * [BC BREAK] The `Evaluation`, `Question\*`, `Answer\*` and `TokenUsageExtractor` classes of the TypeSafe bridge moved
   to the new Decision bridge (`symfony/ai-decision-platform`, required by the TypeSafe bridge), so that other bridges can share them.
   The old names are gone, without aliases; update the imports:

   | Before (`Symfony\AI\Platform\Bridge\TypeSafe\`) | After (`Symfony\AI\Platform\Bridge\Decision\`) |
   | --- | --- |
   | `Evaluation` | `Evaluation` |
   | `TokenUsageExtractor` | `TokenUsageExtractor` |
   | `Question\QuestionInterface` | `Question\QuestionInterface` |
   | `Question\NoulQuestion` | `Question\NoulQuestion` |
   | `Question\ChoiceQuestion` | `Question\ChoiceQuestion` |
   | `Question\ScoreQuestion` | `Question\ScoreQuestion` |
   | `Answer\AnswerInterface` | `Answer\AnswerInterface` |
   | `Answer\Answers` | `Answer\Answers` |
   | `Answer\NoulAnswer` | `Answer\NoulAnswer` |
   | `Answer\ChoiceAnswer` | `Answer\ChoiceAnswer` |
   | `Answer\ScoreAnswer` | `Answer\ScoreAnswer` |

   ```diff
   -use Symfony\AI\Platform\Bridge\TypeSafe\Evaluation;
   -use Symfony\AI\Platform\Bridge\TypeSafe\Question\NoulQuestion;
   +use Symfony\AI\Platform\Bridge\Decision\Evaluation;
   +use Symfony\AI\Platform\Bridge\Decision\Question\NoulQuestion;
   ```

 * The Albert bridge no longer exposes environmental impacts under the `carbon` result metadata.
 * They are now available under `impacts`, with the energy consumption reported directly by Albert:

   ```diff
   -$result->getMetadata()->get('carbon')['kWh']['min'];
   +$result->getMetadata()->get('impacts')['kWh'];
   ```

 * The Anthropic, Generic Completions and OpenResponses result converters throw `Exception\MaxOutputTokensException`
   when the output token limit cuts a tool call, both for buffered and streamed results. Before:

   - a cut leaving broken JSON arguments threw `Exception\MalformedToolCallException`, in both modes;
   - a cut leaving parsable arguments returned a `Result\ToolCallResult` with the partial arguments
     and the `LENGTH` finish reason from the buffered converters, and a completed tool call from the
     streamed Generic Completions converter. The streamed Anthropic and OpenResponses converters
     already threw `MaxOutputTokensException` in that case.

   A cut inside a tool call no longer returns a `ToolCallResult` with the `LENGTH` finish reason. Code catching
   `MalformedToolCallException` to handle a truncated tool call has to catch `MaxOutputTokensException` instead:

   ```diff
    try {
        $result = $platform->invoke($model, $messages)->getResult();
   -} catch (MalformedToolCallException $e) {
   +} catch (MaxOutputTokensException $e) {
        // raise the output token budget or reduce the request scope
    }
   ```

   `MalformedToolCallException` is still thrown when a tool call the model finished carries broken
   JSON arguments. Both extend `Exception\RuntimeException`, so a handler catching the base class is
   unaffected.

 * The OpenResponses result converter yields one `ToolCall` per call id. A buffered response whose
   output lists the same `call_id` twice produced two tool calls before and produces one now, as the
   streamed path already did. Tool results are addressed by the call id, so the second call could
   never be answered separately.

 * The Perplexity bridge talks to the Agent API (`POST /v1/agent`) instead of Sonar Chat Completions
   (`POST /chat/completions`), whose support ended on September 27, 2026. Invoke a preset (`fast`, `low`,
   `medium`, `high`, `xhigh`) or the `perplexity/sonar` model. The Sonar model names are deprecated and
   sent as the preset Perplexity recommends in their place:

   | Sonar model                              | Preset |
   |------------------------------------------|--------|
   | `sonar`, `sonar-pro`                     | `fast` |
   | `sonar-reasoning`, `sonar-reasoning-pro` | `low`  |
   | `sonar-deep-research`                    | `high` |

   The Agent API rejects the Sonar-only options with a `BadRequestException`. The search filters
   (`search_domain_filter`, `search_recency_filter`, `search_*_date_filter`, `last_updated_*_filter`) move
   into the `filters` of the `web_search` tool, which a model needs to search the web:

   ```diff
   -$result = $platform->invoke('sonar', $messages, [
   -    'search_domain_filter' => ['wikipedia.org'],
   -    'search_recency_filter' => 'month',
   -]);
   +$result = $platform->invoke('perplexity/sonar', $messages, [
   +    'tools' => [[
   +        'type' => 'web_search',
   +        'filters' => [
   +            'search_domain_filter' => ['wikipedia.org'],
   +            'search_recency_filter' => 'month',
   +        ],
   +    ]],
   +]);
   ```

   `web_search_options.search_context_size`, `web_search_options.user_location` and `num_search_results`
   become the `search_context_size`, `user_location` and `max_results` settings of the tool. Replace
   `disable_search` with a model invoked without the `web_search` tool. `search_mode`,
   `enable_search_classifier`, `search_language_filter`, `return_images` and `return_related_questions`
   have no equivalent.

   The `citations` metadata is derived from the web search results, the first URL being the source of the
   `[1]` marker (`[web:1]` with the `low`, `medium` and `high` presets), and each `search_results` entry
   carries an `id` matching its marker. A system message
   replaces the system prompt of a preset. Document inputs are no longer supported:
   `Contract\FileUrlNormalizer` is removed and no model has the `input-pdf` capability anymore.
   `FinishReasonMapper` is removed as well, the finish reason being mapped by the OpenResponses bridge
   that the Perplexity classes now extend.

 * The HuggingFace bridge no longer accepts the `task` option, and the `Task` interface has been removed.
   The model catalog resolves the task of a model and returns a model class per task, e.g. `Completions`,
   `Embeddings` or `Classification`. Remove the option and the `?task=` suffix of model names:

   ```diff
   -$result = $platform->invoke('facebook/bart-large-cnn', $text, [
   -    'task' => Task::SUMMARIZATION,
   -]);
   +$result = $platform->invoke('facebook/bart-large-cnn', $text);
   ```

   The default `ModelCatalog` of the bridge lists the chat models of the inference providers and the most
   downloaded models of each task. It throws `ModelNotFoundException` for any other model. Pass the models
   you use as `$additionalModels`, or resolve models through the Hugging Face Hub API with `ModelApiCatalog`:

   ```diff
   +use Symfony\AI\Platform\Bridge\HuggingFace\ApiClient;
   +use Symfony\AI\Platform\Bridge\HuggingFace\ModelApiCatalog;

   -$platform = Factory::createPlatform($apiKey, Provider::NSCALE, $httpClient);
   +$modelCatalog = new ModelApiCatalog(new ApiClient($httpClient, $apiKey), Provider::NSCALE);
   +$platform = Factory::createPlatform($apiKey, Provider::NSCALE, $httpClient, $modelCatalog);
   ```

 * The `$provider` argument of the HuggingFace `Factory` defaults to `null` and only applies to chat completion,
   which Hugging Face routes to a provider of its choice when `null`. All other tasks run on `hf-inference`.
 * The HuggingFace bridge runs sentence similarity models as `Embeddings` and returns vectors. The
   `Output\SentenceSimilarityResult` class has been removed.
 * The HuggingFace bridge only reranks with models of the `text-ranking` task, e.g. `cross-encoder/ms-marco-MiniLM-L6-v2`.
   Cross-encoders of the `text-classification` task, e.g. `BAAI/bge-reranker-base`, return a classification.
 * The HuggingFace bridge no longer supports the `text-generation`, `image-to-text` and `audio-classification` tasks,
   which are not served by Hugging Face Inference Providers. Use chat completion instead of text generation.
 * The `ModelClient`, `ResultConverter` and `Contract\MessageBagNormalizer` classes of the HuggingFace bridge have
   been removed. Chat completion uses `Completions\ModelClient` with the result converter of the Generic bridge,
   and every other task uses `Pipeline\ModelClient` with a result converter per model class.
 * The `fromArray()` methods of the HuggingFace `Output` result classes, e.g. `Output\ClassificationResult::fromArray()`,
   have been removed. Use the constructors, or get the result object from `$result->asObject()`.

AI Bundle
---------

 * The failover platform is now tagged with its instance name (the key under
   `ai.platform.failover`) instead of the hardcoded `failover`, aligning it with how
   other platforms register their `#[Target]` alias from the tag name. Injecting a
   failover instance through `#[Target]` is unchanged and keeps following the instance
   name (`#[Target('main')]` for a `main` instance); only code that reads the `name`
   attribute of the `ai.platform` tag on a failover service now sees the instance name:

   ```diff
   -$name = $definition->getTag('ai.platform')[0]['name']; // 'failover'
   +$name = $definition->getTag('ai.platform')[0]['name']; // 'main'
   ```

 * The `provider` option of the `huggingface` platform defaults to `null` instead of `hf-inference` and only applies
   to chat completion. Hugging Face then picks the provider of each chat request; set the option to always use the same one.

Store
-----

 * The Postgres `Store::setup()` creates an `hnsw` index instead of an `ivfflat` one, with the operator
   class of the store distance instead of `vector_cosine_ops` (e.g. `vector_l2_ops` for the default
   `Distance::L2`). The AI bundle no longer sets the `index_method` and `index_opclass` setup options,
   so it gets the same defaults. HNSW requires pgvector 0.5.0 or later.

   Existing indexes are kept, as `setup()` skips an index that already exists. To recreate one with
   the operator class of the distance:

   ```sql
   DROP INDEX "documents_embedding_idx";
   CREATE INDEX "documents_embedding_idx" ON "documents" USING hnsw ("embedding" vector_l2_ops);
   ```

 * The Postgres `Store::setup()` throws `Exception\InvalidArgumentException` instead of failing on a
   PostgreSQL error for a `vector_type` other than `vector` and `halfvec`, and for the `ivfflat` index
   method with `Distance::L1` when no `index_opclass` is given.

 * `Bridge\AzureSearch\SearchStore::query()` runs an approximate vector query by default; pass the
   `exhaustive` option to get the previous exact search back.

 * The SurrealDB `Store::setup()` creates an `HNSW` index instead of an `MTREE` one, which SurrealDB 3
   removed, and `Store::query()` searches with the `<|k,EF|>` operator of HNSW indexes. On SurrealDB 2,
   a query against an existing `MTREE` index returns no results and no error. To recreate the index,
   keeping the stored documents (shown with the default `table`, `vectorFieldName`, `embeddingsDimension`
   and `strategy`, replace them with your own values):

   ```sql
   REMOVE INDEX vectors_vectors ON vectors;
   DEFINE INDEX vectors_vectors ON vectors FIELDS _vectors HNSW DIMENSION 1536 DIST cosine TYPE F32;
   ```

UPGRADE FROM 0.13 to 0.14
=========================

Agent
-----

 * `Bridge\SimilaritySearch\SimilaritySearch::getUsedDocuments()` returns
   `Store\Document\VectorDocumentInterface[]` instead of `Store\Document\VectorDocument[]`, following the
   retriever it reads from. Code narrowing the returned documents to the concrete class has to widen.
 * `Toolbox\ToolCallArgumentResolver` throws `Toolbox\Exception\InvalidToolCallArgumentsException` instead of `Toolbox\Exception\ToolException`.

Platform
--------

 * `TokenUsage\TokenUsageInterface` gained a `getModel()` method reporting the model that consumed
   the tokens, so a run that mixes models can be priced per call. `TokenUsage` and
   `TokenUsageAggregation` implement it; a custom implementation has to add it:

   ```diff
    final class MyTokenUsage implements TokenUsageInterface
    {
        // ...
   +
   +    public function getModel(): ?string
   +    {
   +        return $this->model;
   +    }
    }
   ```

   `TokenUsageAggregation::getModel()` returns the model only when every usage it sums up agrees on
   one, and `null` otherwise -- iterate `getTokenUsages()` to price a run that mixed models.

 * `Bridge\Generic\Completions\CompletionsConversionTrait::convertStreamUsage()` takes the model
   reported by the stream chunk as a second argument, so an overriding result converter has to
   accept it as well:

   ```diff
   -protected function convertStreamUsage(array $usage): TokenUsage
   +protected function convertStreamUsage(array $usage, ?string $model = null): TokenUsage
   ```

 * The MiniMax bridge no longer waits on a result for asynchronous task runs, like video generation and asynchronous
   speech synthesis (`async: true`). New return value is a `Result\JobResult` carrying a serializable `Job\JobHandle`,
   which needs to be solved explicitly in user-land with the newly introduced `JobRunner`. Reading the result directly
   through `asBinary()`/`asFile()` therefore throws an `UnexpectedResultTypeException`:

   ```diff
   +use Symfony\AI\Platform\Job\JobRunner;
   +
   -$result = $platform->invoke('MiniMax-Hailuo-02', $prompt, ['duration' => 6]);
   -$result->asFile('video.mp4');
   +$handle = $platform->invoke('MiniMax-Hailuo-02', $prompt, ['duration' => 6])->asJob();
   +
   +$result = (new JobRunner())->wait(MiniMaxFactory::createJobClient($apiKey), $handle);
   +$result->asFile('video.mp4');
   ```

   Accordingly, `Bridge\MiniMax\MiniMaxResultConverter` no longer takes an HTTP client, API key,
   endpoint or clock - polling moved to the new `Bridge\MiniMax\MiniMaxJobClient`. Code building the
   bridge through `Bridge\MiniMax\Factory` is unaffected.

   ```diff
   -$converter = new MiniMaxResultConverter($httpClient, $apiKey, $endpoint, $clock);
   +$converter = new MiniMaxResultConverter();
   ```

   Its only argument left is the name of the provider it belongs to, which it stamps onto the
   handles of the jobs it starts so they can be resolved later. It defaults to `minimax` and only
   needs to be passed when the provider was registered under a different name - which
   `Factory::createProvider()` does on its own.

 * The Replicate bridge no longer waits on a prediction. Replicate runs every model asynchronously -
   it accepts the input and answers with a prediction identifier - so an invocation now returns a
   `Result\JobResult` carrying a serializable `Job\JobHandle`, which is resolved explicitly through
   the new `Bridge\Replicate\ReplicateJobClient`. Reading the result directly through `asText()`
   therefore throws an `UnexpectedResultTypeException`:

   ```diff
   +use Symfony\AI\Platform\Bridge\Replicate\Factory as ReplicateFactory;
   +use Symfony\AI\Platform\Job\JobRunner;
   +
   -$result = $platform->invoke('llama-3-8b-instruct', $messages);
   -echo $result->asText();
   +$handle = $platform->invoke('llama-3-8b-instruct', $messages)->asJob();
   +
   +$result = (new JobRunner())->wait(ReplicateFactory::createJobClient($apiKey), $handle);
   +echo $result->asText();
   ```

   Accordingly, `Bridge\Replicate\Client` no longer takes a clock and no longer throws on a failed
   prediction - it performs exactly one request per call and gained `get()` for the prediction lookup
   the job client drives. Code building the bridge through `Bridge\Replicate\Factory` is unaffected.

   ```diff
   -$client = new Client($httpClient, $clock, $apiKey);
   +$client = new Client($httpClient, $apiKey);
   ```

Store
-----

 * `Indexer\SourceIndexer` passes its options on to the loader, not only to the document processor,
   so that a source can be narrowed at runtime. A `Document\LoaderInterface` implementation that
   previously only ever saw options passed to `load()` directly now also receives the indexing
   options (`chunk_size`, `platform_options`, and whatever else the caller passed). Loaders ignoring
   unknown options - which the interface asks for - are unaffected.

 * `Query\VectorQuery` and `Query\HybridQuery` accept and return `Platform\Vector\VectorInterface`
   instead of the final `Platform\Vector\Vector` class. Passing a `Vector` is unchanged. This is what
   makes a "more like this" query possible without a cast: the vector of a document returned by a store
   can now be fed straight back into a query.

 * Stores are now typed against `Document\VectorDocumentInterface` rather than the final
   `Document\VectorDocument` class, so that a store can hand back a document carrying more than an
   id, a vector and metadata - the entity it was built from, for instance. `VectorDocument` implements
   the new interface, so passing one is unchanged, but a custom store has to widen its signature:

   ```diff
   -public function add(VectorDocument|array $documents): void
   +public function add(VectorDocumentInterface|array $documents): void
    {
   -    if ($documents instanceof VectorDocument) {
   +    if ($documents instanceof VectorDocumentInterface) {
            $documents = [$documents];
        }
        // ...
    }
   ```

   The same applies to anything typed on the documents a store returns: `RetrieverInterface`,
   `Reranker\RerankerInterface` and `VectorizerInterface` now speak in terms of the interface too.

 * `StoreInterface` extends `\Countable`, so every store reports how many documents it holds and can be
   passed to `count()` directly - `$store->count()` and `count($store)` are the same call, and
   `assertCount()` works on a store in tests. Custom stores have to implement the new method:

   ```diff
    final class MyStore implements StoreInterface
    {
        // ...
   +
   +    public function count(): int
   +    {
   +        return $this->connection->countDocuments();
   +    }
    }
   ```

   ```diff
   -$documents = iterator_to_array($store->query(new VectorQuery($vector)));
   -$total = \count($documents);
   +$total = $store->count();
   ```

 * The `endpoint` parameter of the Elasticsearch `Store` has been removed; the `Store` now expects an HTTP
   client scoped to the Elasticsearch instance. Use the new `StoreFactory` to keep passing an endpoint:

   ```diff
   -use Symfony\AI\Store\Bridge\Elasticsearch\Store;
   +use Symfony\AI\Store\Bridge\Elasticsearch\StoreFactory;

   -$store = new Store($httpClient, 'http://127.0.0.1:9200', 'movies');
   +$store = StoreFactory::create('movies', 'http://127.0.0.1:9200', $httpClient);
   ```

 * The same applies to the ManticoreSearch, Milvus, Neo4j, OpenSearch and Supabase stores: their `Store` no longer
   accepts an endpoint or credentials and expects an HTTP client scoped to the instance instead. The removed
   arguments moved to each bridge's new `StoreFactory`, which applies the credentials to the scoped client:

   | Bridge          | Removed `Store` arguments                   | Factory arguments                          |
   |-----------------|---------------------------------------------|--------------------------------------------|
   | ManticoreSearch | `endpoint`                                  | `endpoint`                                 |
   | Milvus          | `endpoint`, `apiKey`                        | `endpoint`, `apiKey` (bearer token)        |
   | Neo4j           | `endpointUrl`, `username`, `password`       | `endpoint`, `username`, `password` (basic) |
   | OpenSearch      | `endpoint`                                  | `endpoint`                                 |
   | Supabase        | `endpoint`, `apiKey`                        | `endpoint`, `apiKey` (`apikey` + bearer)   |

   ```diff
   -use Symfony\AI\Store\Bridge\Milvus\Store;
   +use Symfony\AI\Store\Bridge\Milvus\StoreFactory;

   -$store = new Store($httpClient, 'http://localhost:19530', 'api-key', 'my_database', 'my_documents');
   +$store = StoreFactory::create('my_database', 'my_documents', 'http://localhost:19530', 'api-key', $httpClient);
   ```

   Passing positional arguments to the old constructor does not fail on every bridge but shifts the values into the
   wrong parameters, so switch to the factory or to named arguments.

UPGRADE FROM 0.12 to 0.13
=========================

Agent
-----

 * `Toolbox\AgentProcessor` has been removed. Tool calling is no longer wired as an input/output processor pair;
   the `Agent` drives the tool-calling loop itself. Pass the toolbox and its settings to the `Agent` instead:

   ```diff
   -$processor = new AgentProcessor($toolbox, includeSources: true, maxToolCalls: 75);
   -$agent = new Agent($platform, $model, [$processor], [$processor]);
   +$agent = new Agent($platform, $model, toolbox: $toolbox, maxToolCalls: 75, includeSources: true);
   ```

   The `excludeToolMessages`, `includeSources`, `maxToolCalls` and `eventDispatcher` settings moved from the
   processor to the `Agent` constructor unchanged. Which tool calls get executed is now delegated to the new
   `Toolbox\ToolExecutorInterface` (default: `SequentialToolExecutor`), so a custom execution strategy can be
   plugged in via the `toolExecutor` argument.

 * `AgentInterface::call()` now returns a lazy `Execution` instead of a `ResultInterface`. The execution *is* the
   result it produces, so reading it eagerly is unchanged — `$agent->call($input)->getContent()` still works — but
   the returned object is now also iterable and observable:

   ```php
   // eager, unchanged
   $text = $agent->call('Hello')->getContent();

   // observe the run, or resolve the result explicitly
   foreach ($agent->call('Hello') as $update) { /* Progress / Result updates */ }
   $result = $agent->call('Hello')->onProgress($cb)->getResult();
   ```

   Custom `AgentInterface` implementations and decorators must change their `call()` return type to `Execution`
   and wrap their result:

   ```php
   public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
   {
       return new Execution(function (): \Generator {
           yield new Result($someResult);
       });
   }
   ```

   Two consequences of the laziness: the agent no longer runs until the execution is consumed — side effects and
   exceptions now surface on `getContent()`/`getResult()`/iteration rather than on the `call()` line — and code that
   type-checks the result (`$agent->call(...) instanceof TextResult`) must `getResult()` first. Because the loop is
   also no longer recursing through `call()`, output processors see the final, fully assembled result and input
   processors run once per agent call instead of once per tool-calling round.

 * `Toolbox\StreamListener` has been removed, and `call()` with the `stream` option no longer returns a
   `StreamResult`. Iterating the returned execution's `getContent()` still yields the platform's deltas, so the
   common streaming loop is unchanged:

   ```php
   $result = $agent->call($messages, ['stream' => true]);
   foreach ($result->getContent() as $delta) { /* ... */ } // unchanged

   // or observe the whole execution
   foreach ($agent->call($messages, ['stream' => true]) as $update) { /* ... */ }
   ```

   Code relying on the `StreamResult` type specifically — `instanceof StreamResult`, `addListener()` — must be
   reworked to consume the execution instead (as the `Chat` component's `stream()` now does).

 * A tool-calling round adds one assistant message per turn — text, thinking blocks and tool calls
   together — instead of splitting it. Code asserting on the message bag's shape needs updating.

AI Bundle
---------

 * The `keep_tool_messages` agent option has been renamed to `exclude_tool_messages` to match the
   `excludeToolMessages` argument of the `Agent` it configures. The option name was inverted
   against its behavior since that argument was flipped in 0.4, so `keep_tool_messages: true`
   was in fact *excluding* tool messages from the conversation history. Rename the option to keep the
   current behavior:

   ```diff
    # config/packages/ai.yaml
    ai:
        agent:
            my_agent:
   -            keep_tool_messages: true
   +            exclude_tool_messages: true
   ```

   The default (`false`, tool messages are preserved) is unchanged.

Chat
----

 * `ChatStreamListener` has been removed. `Chat::stream()` now consumes the agent's execution itself: it yields the
   streamed deltas and persists the assistant message, including the result metadata, once the stream is complete.
   Since `AgentInterface::call()` no longer returns a `StreamResult` (see the Agent section), there is no stream to
   attach the listener to anymore.

 * `Chat::stream()` persists the assistant turn whole — a `Thinking` part now survives where plain text
   was stored. Code reading persisted history must expect structured content.

MCP Bundle
----------

 * The bundle now supports several MCP servers per application, so every server-related option moved
   under a named entry in `mcp.servers`. **Capabilities are no longer exposed automatically**: each
   server declares what it exposes, and `['*']` is the explicit "everything of that kind" — that is the
   1:1 migration of the previous behavior:

   ```diff
    # config/packages/mcp.yaml
    mcp:
   -    app: 'my-app'
   -    version: '1.0.0'
   -    description: 'My MCP server'
   -    instructions: 'Use this server for time calculations.'
   -    pagination_limit: 50
   -    client_transports:
   -        stdio: true
   -        http: true
   -    http:
   -        path: /_mcp
   -        allowed_hosts: ['example.com']
   -        session:
   -            store: cache
   -    apps:
   -        enabled: true
   +    servers:
   +        default:
   +            name: 'my-app'
   +            version: '1.0.0'
   +            description: 'My MCP server'
   +            instructions: 'Use this server for time calculations.'
   +            pagination_limit: 50
   +            transports:
   +                stdio: true
   +                http: true
   +            http:
   +                path: /_mcp
   +                allowed_hosts: ['example.com']
   +            session:
   +                store: cache
   +            registry: '*'
   ```

   Option by option: `app` became `servers.<name>.name` (defaulting to the configuration key),
   `client_transports` became `servers.<name>.transports` (its `http` option now defaults to `true`),
   `http.session` moved up to `servers.<name>.session` (it was never HTTP-specific — a STDIO server
   uses it too), and `apps.enabled` was replaced by the `servers.<name>.registry.apps` list
   (`enabled: false` → omit it, the auto/`true` modes → `apps: ['*']`).

   `http.path` now defaults to `/mcp/<name>` instead of `/_mcp`. The default is always derived from the
   server name, so that adding a second server can never move an existing endpoint; set `http.path`
   explicitly to keep the old URL.

   The required `registry:` option decides what a server exposes. Give it one list to cover every kind
   of capability, or a map to narrow each kind separately. Entries match a service id, a class name, or
   a namespace prefix (written with a trailing backslash):

   ```yaml
   mcp:
       servers:
           public:
               http: { path: /mcp }
               registry:
                   tools: ['App\Mcp\Public\']
                   resources: ['*']
           editors:
               http: { path: /mcp/editors }
               registry: '*'
           reporting:
               http: { path: /mcp/reporting }
               registry: ['App\Mcp\Reporting\']   # every kind, from one namespace
   ```

   A pattern that matches no service *at all* on its server is a compile-time error — practically
   always a typo. Matching only some kinds is fine, which is what makes the single-list form usable:
   few applications carry all five kinds under one namespace. The reverse is allowed on purpose too —
   a service carrying an MCP attribute that no server lists is simply not exposed, and `debug:mcp`
   reports those under "Not exposed by any server".

 * The per-server services replace their singleton counterparts: `mcp.registry`, `mcp.server.builder`,
   `mcp.server`, `mcp.session.store`, `mcp.middleware_factory` and `mcp.server.controller` became
   `mcp.server.<name>.registry`, `mcp.server.<name>.builder`, `mcp.server.<name>`,
   `mcp.server.<name>.session.store`, `mcp.server.<name>.middleware_factory` and
   `mcp.server.<name>.controller`. Autowire a specific server with `Mcp\Server $<name>Server`.

   Session storage is now isolated per server by default (`%kernel.cache_dir%/mcp-sessions/<name>` and
   the `mcp-<name>-` cache prefix), and two servers resolving to the same storage is rejected at compile
   time: session ids are not namespaced by server, so a shared store would let a session created on a
   public server be accepted by a firewalled one.

 * The route name `_mcp_endpoint` became `_mcp_endpoint_<name>`. The `config/routes.yaml` entry
   (`resource: .`, `type: mcp`) is unchanged.

 * `mcp:server` gained an optional server argument (`bin/console mcp:server editors`), required as soon
   as more than one server enables the STDIO transport — one process can serve only one of them.
   `debug:mcp` gained a `--server` option to restrict its output to a single server.

 * A configured MCP client is autowired under its own name, not under `<name>Client`. Rename the
   argument to match:

   ```diff
    public function __construct(
   -    private McpClientInterface $researchClient,
   +    private McpClientInterface $research,
    ) {
    }
   ```

   The same alias backs `#[Target('research')]`, which is the form the bundle's documentation shows and
   the one to use when the argument is named for its role rather than for the client:

   ```php
   public function __construct(
       #[Target('research')] private McpClientInterface $client,
   ) {
   }
   ```

   A single configured client also answers a plain `McpClientInterface` type hint, unchanged.

 * **Every HTTP server now also serves the 2026-07-28 revision**, on the endpoint it already had. The
   SDK builds a dispatcher per era and the transport routes each request, so no configuration turns
   this on — and an existing server gets it by upgrading. That revision removed server-initiated
   requests, so a tool, prompt or resource handler calling `$gateway->sample()` or
   `$gateway->listRoots()` now fails for clients speaking it ("This protocol revision has no
   server-initiated requests"), while continuing to work for handshake-era clients on the same
   endpoint. Take what those handlers need through tool arguments, resource URIs or server
   configuration instead, or guard the calls with `$gateway->supportsSampling()` /
   `$gateway->supportsRoots()`.

   Until the handlers are ready, list only handshake-era revisions to refuse the modern era outright:

   ```yaml
   # config/packages/mcp.yaml
   mcp:
       servers:
           api:
               protocol_versions: ['2025-11-25'] # handshake era only
               registry: '*'
   ```

   Elicitation survived, as a multi round-trip request: `$gateway->elicit()` keeps working unchanged.
   A handler that elicits *more than once* now needs `servers.<name>.request_state.key` (at least 32
   bytes), because without a session the answers to the earlier asks travel through the client and are
   signed. Roots, sampling and MCP logging are deprecated by the same revision (SEP-2577), and
   `mcp/sdk` 0.8 triggers a deprecation for each configured handler — including the one behind
   `clients.<name>.forward_server_logs`, which defaults to `true`.

Mate
----

 * Skills are now copied into `.agents/skills/mate-<name>/` instead of being symlinked into
   `vendor/`, and `.claude/skills/` mirrors them with relative symlinks. Both folders are generated
   output that `mate skills:install` rebuilds from source on every run, so stop editing them by hand
   — to own a skill's content, set `'mode' => 'override'` for it in `mate/extensions.php` and edit
   your copy under `mate/skills/<name>/` instead. Because they are now plain copies rather than
   symlinks into `vendor/`, committing them is safe and recommended: an upstream skill change then
   shows up as a reviewable diff. Mate does not add them to your `.gitignore`.

 * All per-skill state now lives in `mate/extensions.php`. `enabled` and `mode`
   (`managed` or `override`) are yours to edit; `state`, `source`, `source_hash`, `hash` and
   `targets` are written by `mate skills:install` and rewritten on every run. If you ran a `0.13`
   development build, delete the now-unused `mate/skills.lock.php` — it is neither read nor written
   anymore.

 * Mate no longer runs an MCP server; it is now a plain CLI that coding agents invoke directly.
   The `mcp/sdk` dependency, the `serve`/`stop` commands and the whole MCP server runtime have
   been removed. Remove any `mate serve`/`mate stop` usage and delete the generated `mcp.json`
   and `.mcp.json` from your project — agents should run the `mate` commands instead.

 * `mate init` no longer generates `mcp.json`, `.mcp.json` or the Codex wrappers (`bin/codex`,
   `bin/codex.bat`). It now writes CLI-oriented agent instructions (`mate/AGENT_INSTRUCTIONS.md`
   and the managed block in `AGENTS.md`). Point your coding agent at those instructions instead
   of an MCP server configuration.

 * The tool/resource commands were renamed:

   ```diff
   -vendor/bin/mate mcp:tools:list
   -vendor/bin/mate mcp:tools:inspect <tool>
   -vendor/bin/mate mcp:tools:call <tool> '{"limit": 1}'
   -vendor/bin/mate mcp:resources:read <uri>
   +vendor/bin/mate tools:list
   +vendor/bin/mate tools:inspect <tool>
   +vendor/bin/mate tools:call <tool> --limit=1
   +vendor/bin/mate resources:read <uri>
   ```

   `tools:call` now takes tool parameters as long options instead of a positional JSON object.
   Use `--<param>=<value>` (booleans may be passed as a bare `--<flag>`), or pass a full JSON
   object via `--json='{...}'` for complex/array-valued parameters.

 * Custom tools, resources and resource templates now use native Mate attributes instead of the
   `mcp/sdk` ones. Replace the attribute imports on your `mate/src/` classes:

   ```diff
   -use Mcp\Capability\Attribute\McpTool;
   -use Mcp\Capability\Attribute\McpResource;
   -use Mcp\Capability\Attribute\McpResourceTemplate;
   +use Symfony\AI\Mate\Attribute\MateTool;
   +use Symfony\AI\Mate\Attribute\MateResource;
   +use Symfony\AI\Mate\Attribute\MateResourceTemplate;

   -#[McpTool(name: 'my-tool', description: '...')]
   +#[MateTool(name: 'my-tool', description: '...')]
    public function myTool(int $limit = 10): string { /* ... */ }
   ```

   The parameters are otherwise the same (`name`, `title`, `description` for tools;
   `uri`/`uriTemplate`, `name`, `title`, `description`, `mimeType` for resources), and input
   schemas are still derived from the method signature plus `@param` PHPDoc. Two differences to
   watch for:

   * `name` is **required** on `#[MateTool]`; it no longer defaults to the method name.
   * The attributes may only be placed on a **method**, no longer on a class.

   Getting either wrong makes the attribute fail to construct, and discovery then skips the whole
   file with only a log line, so the tools simply stop appearing in `tools:list`. Run
   `vendor/bin/mate tools:list` after migrating to confirm everything is still there.

 * Prompts are gone. There is no Mate equivalent of `#[McpPrompt]`, `debug:capabilities` no
   longer accepts `--type=prompt` and no longer reports a prompt count. Move the content of a
   prompt method into a skill (`mate skills:install`) or into your project's `AGENTS.md`.

 * `symfony-services` no longer returns the bare `id => class` map. It now answers with the map
   under `services`, plus `count` and `truncated`, and lists at most `limit` entries (default 100)
   so an unfiltered call cannot fill the context window. Together with the `untrusted_data`
   envelope that all tool responses gained, a script reading the old shape needs two extra hops:

   ```diff
   -$services = json_decode($output, true);
   +$services = json_decode($output, true)['untrusted_data']['services'];
   ```

   In a multi-kernel application the result stays nested per context, so each context carries its
   own `services`, `count` and `truncated`:
   `json_decode($output, true)['untrusted_data']['admin']['services']`.

   The tool also fails now, instead of answering with an empty result, when no container has been
   dumped yet. That case used to be indistinguishable from "no service matched"; warm the cache
   (`bin/console cache:warmup`) in the environment you are inspecting.

 * An unknown `--format` value is rejected instead of falling back to the human-readable default.
   A script passing anything other than the formats a command lists now gets an error and a
   non-zero exit code rather than a table it cannot parse.

 * `mate/config.php` gained two parameters, and `mate init` fills them in for new projects.
   `mate.invocation` is the command your coding agent must use (for example
   `ddev exec vendor/bin/mate`); it is written into `mate/AGENT_INSTRUCTIONS.md` and the managed
   `AGENTS.md` block, so the wrapper reaches the agent that has to type it. `mate.php_version`
   records the runtime, and Mate refuses to start under a different major.minor, because it would
   otherwise report on a runtime that is not your application's. `init`, `list`, `help` and
   `completion` print a warning instead of refusing.

   **An existing project gets neither parameter, and therefore neither behavior.** `discover` does
   not add them, `mate.invocation` stays the bare `vendor/bin/mate` and the interpreter check stays
   off. Add both by hand; do not re-run `vendor/bin/mate init` for this, because accepting its
   overwrite prompt replaces `mate/config.php` with the template and drops any services you
   registered in it:

   ```diff
    // mate/config.php
    $container->parameters()
   +    // The command your coding agent must use, wrapper included.
   +    ->set('mate.invocation', 'ddev exec vendor/bin/mate')
   +
   +    // The major.minor your application runs on. Leave it out to keep Mate runnable under any
   +    // interpreter, which is what an upgraded project does until you set it.
   +    ->set('mate.php_version', '8.3')
    ;
   ```

   This matters most where the application does not run on the host: under DDEV, Docker or the
   Symfony CLI, an unpinned Mate started on the host reads the host's runtime and reports on
   something that is not the application under test.

 * The Monolog bridge's `monolog-tail` tool takes a `limit` parameter instead of `lines`, matching
   `monolog-search` and `monolog-context-search`:

   ```diff
   -vendor/bin/mate tools:call monolog-tail --lines=50
   +vendor/bin/mate tools:call monolog-tail --limit=50
   ```

Platform
--------

 * The Gemini and VertexAI bridges now yield a single `ToolCallComplete` delta at the end of a stream,
   carrying all function calls of the response, instead of one `ToolCallComplete` per streamed
   `functionCall` part. Consumers collecting tool calls across several deltas can rely on the single
   batch instead:

   ```diff
   -$toolCalls = [];
    foreach ($result->asStream() as $delta) {
        if ($delta instanceof ToolCallComplete) {
   -        $toolCalls = array_merge($toolCalls, $delta->getToolCalls());
   +        $toolCalls = $delta->getToolCalls();
        }
    }
   ```

   Multi-candidate responses (`candidateCount` > 1) are the exception and keep their previous shape: their
   deltas are wrapped in a `ChoiceDelta`, carrying one `ToolCallComplete` per function call, without
   `ToolCallStart` and without a terminal batch. A consumer walking `ChoiceDelta::getDeltas()` still has to
   merge those.

 * `Result\Stream\ListenerInterface` gained an `onError()` method, dispatched with the new
   `Result\Stream\ErrorEvent`. Listeners not extending
   `AbstractStreamListener` must add the method:

   ```diff
   +use Symfony\AI\Platform\Result\Stream\ErrorEvent;

    final class MyStreamListener implements ListenerInterface
    {
        public function onComplete(CompleteEvent $event): void
        {
            // ...
        }
   +
   +    public function onError(ErrorEvent $event): void
   +    {
   +        // ...
   +    }
    }
   ```

UPGRADE FROM 0.11 to 0.12
=========================

Agent
-----

 * `AgentInterface::call()` now accepts a `string` or a single `UserMessage` next to a `MessageBag`, and its
   first parameter has been renamed from `$messages` to `$input`. Calls with a `MessageBag` keep working
   unchanged, but custom implementations of `AgentInterface` have to widen their signature:

   ```diff
   -public function call(MessageBag $messages, array $options = []): ResultInterface
   +public function call(string|MessageBag|UserMessage $input, array $options = []): ResultInterface
    {
   +    $messages = InputNormalizer::toMessageBag($input);
        // ...
    }
   ```

   `TraceableAgent::getCalls()` reports the untouched input under the `input` key instead of `messages`:

   ```diff
   -$call['messages'];
   +$call['input'];
   ```

MCP Bundle
----------

 * MCP elements (tools, prompts, resources, resource templates) are now registered from the service
   container at compile time instead of the SDK's runtime file-based discovery, and the `mcp.discovery`
   configuration has been removed:

   ```diff
    # config/packages/mcp.yaml
    mcp:
        app: 'app'
   -    discovery:
   -        scan_dirs: ['src/Mcp']
   -        exclude_dirs: []
   ```

   In a default Symfony application no further change is needed: any service carrying an MCP attribute
   (`#[McpTool]`, `#[McpPrompt]`, `#[McpResource]`, `#[McpResourceTemplate]`) is picked up through
   autoconfiguration. Classes that were previously discovered by scanning the filesystem but are not
   registered as services (e.g. excluded in `services.yaml` or shipped in `vendor/`) must now be
   registered as services — or registered through a custom `Mcp\Capability\Registry\Loader\LoaderInterface`
   implementation (autoconfigured with the `mcp.loader` tag).

 * The `Symfony\AI\McpBundle\Profiler\TraceableRegistry` class has been removed. The profiler data
   collector now builds the MCP server itself to read the registry, so the panel shows the full
   capability set on every request. The collector (and the `mcp` profiler panel) is only registered
   when at least one `client_transports` option is enabled.

Platform
--------

 * `ModelRouterInterface::resolve()` now returns a `ModelRouter\RoutingDecision` instead of a
   `ProviderInterface`, and accepts a `Model` instance next to a model name. This lets a router
   select the model itself (based on the input, a rule set, or cost) instead of only dispatching a
   pre-decided model to a provider. Custom routers must wrap their provider in a `RoutingDecision`:

   ```diff
   -use Symfony\AI\Platform\ProviderInterface;
   +use Symfony\AI\Platform\Model;
   +use Symfony\AI\Platform\ModelRouter\RoutingDecision;

    final class MyModelRouter implements ModelRouterInterface
    {
   -    public function resolve(string $model, iterable $providers, array|string|object $input, array $options = []): ProviderInterface
   +    public function resolve(string|Model $model, iterable $providers, array|string|object $input, array $options = []): RoutingDecision
        {
   -        return $this->pickProvider($model, $providers);
   +        return new RoutingDecision($this->pickProvider($model, $providers));
        }
    }
   ```

   Passing a model or options to the `RoutingDecision` constructor replaces the requested model or
   options for that invocation; leaving them out keeps the requested values. Calling
   `Platform::invoke()` is unchanged.

   As a consequence, `Model` instances passed to `Platform::invoke()` are no longer resolved on a
   separate path: they now go through the `ModelRoutingEvent` and the model router like model names
   do. Listeners of `ModelRoutingEvent` therefore have to expect `getModel()` to return either a
   `non-empty-string` or a `Model`.

 * A provider without a `ModelClient` registered for the invoked model now throws
   `Exception\ModelNotFoundException` instead of `Exception\RuntimeException`, so that a routing
   decision naming a provider that cannot serve the model fails the same way as an unknown model
   name. Both implement `Exception\ExceptionInterface`, but note that `ModelNotFoundException`
   extends `\InvalidArgumentException`, not `\RuntimeException`.

 * The Albert bridge now follows the same `base_url` convention as the Generic bridge:
   the API version must **not** be included in `baseUrl`, it is part of the path instead.
   Remove the version segment from your configured URL:

   ```diff
   -Symfony\AI\Platform\Bridge\Albert\Factory::createPlatform($apiKey, 'https://albert.api.etalab.gouv.fr/v1');
   +Symfony\AI\Platform\Bridge\Albert\Factory::createPlatform($apiKey, 'https://albert.api.etalab.gouv.fr');
   ```

   This also applies to `Albert\ApiClient`, which now appends `/v1/models` (instead of `/models`)
   to the configured URL when listing models.

UPGRADE FROM 0.10 to 0.11
=========================

Agent
-----

 * Rename of `getMetadata()` of tool call events to `getDefinition()` affecting
   `ToolCallRequested`, `ToolCallArgumentsResolved`, `ToolCallSucceeded` and `ToolCallFailed`.
   Update custom listeners:

   ```diff
   -$event->getMetadata()->getName();
   +$event->getDefinition()->getName();
   ```

Platform
--------

 * The OpenAI `DallE` bridge has been renamed to `Image`, since OpenAI retired the DALL-E models in
   favor of the `gpt-image-*` family (which the renamed bridge serves). Update namespace imports:

   ```diff
   -use Symfony\AI\Platform\Bridge\OpenAi\DallE;
   +use Symfony\AI\Platform\Bridge\OpenAi\Image;
   ```

   The `dall-e-2` and `dall-e-3` catalog entries have been removed because the models no longer exist
   on OpenAI's API. Use a `gpt-image-*` model instead; these return base64-encoded images only (the
   `response_format` option is no longer supported).

   The bridge-specific `ImageResult`, `Base64Image`, and `UrlImage` classes have been removed in favor
   of the generic result types used by the other multi-modal bridges: a single image is now a
   `Result\BinaryResult`, and multiple images (`n` > 1) a `Result\MultiPartResult` of `BinaryResult`s.

   ```diff
   -$result = $platform->invoke('dall-e-3', $prompt, ['response_format' => 'url'])->getResult();
   -$url = $result->getContent()[0]->url;
   +$result = $platform->invoke('gpt-image-1', $prompt)->getResult();
   +$result->asFile('image.png'); // Result\BinaryResult
   ```

 * `ToolCallMessage` now holds `Content\ContentInterface` parts instead of a single string, mirroring
   `UserMessage`. Its constructor takes a variadic `ContentInterface ...$content`, `getContent()` returns
   `Content\ContentInterface[]`, and a new `asText()` returns the flattened text. Wrap plain strings in
   `Content\Text` when instantiating the class directly:

   ```diff
   -new ToolCallMessage($toolCall, 'result');
   +new ToolCallMessage($toolCall, new Text('result'));
   ```

   `Message::ofToolCall()` keeps accepting strings and upcasts them to `Content\Text`, so call sites using
   the factory are unaffected. To read the textual result, use `asText()` instead of `getContent()`:

   ```diff
   -$message->getContent();
   +$message->asText();
   ```

 * `Capability::INPUT_MULTIPLE` has been removed from all embedding models in the model catalogs (it is
   kept on reranking models). Every embedding bridge already accepts multiple inputs in a single API
   call, so the capability no longer carried meaning for embeddings. Code that branched on
   `$model->supports(Capability::INPUT_MULTIPLE)` for an embedding model will now receive `false`; pass
   the full array of texts to `Platform::invoke()` directly instead — the bridge handles batching.

 * Base URLs are now normalized across all bridges: a trailing slash on a configured base URL is
   tolerated and no longer produces a double slash in request URLs.

 * The Azure bridge now accepts a full base URL *with* scheme and no longer rejects it. A bare host
   keeps working (the `https` scheme is assumed when none is given), so existing configurations are
   unaffected, but you can now point it at an `http://` gateway:

   ```diff
   -// previously a scheme was rejected
   -Factory::createPlatform('my-resource.openai.azure.com', ...);
   +Factory::createPlatform('https://my-resource.openai.azure.com', ...); // also still: 'my-resource.openai.azure.com'
   ```

 * The `$hostUrl` argument of the Decart and Docker Model Runner factories and clients has been
   renamed to `$baseUrl` for consistency with the other bridges. Positional usage is unaffected;
   update named arguments:

   ```diff
   -Symfony\AI\Platform\Bridge\Decart\Factory::createPlatform($apiKey, hostUrl: 'https://api.decart.ai/v1');
   +Symfony\AI\Platform\Bridge\Decart\Factory::createPlatform($apiKey, baseUrl: 'https://api.decart.ai/v1');
   ```

 * The Albert factory no longer throws when the base URL ends with a trailing slash; the slash is
   stripped instead.

 * The VertexAI bridge now derives the API host from the configured `location` instead of always
   using `aiplatform.googleapis.com`. `null` and `global` keep the existing global host, but a
   regional location (e.g. `europe-west1`) now targets `europe-west1-aiplatform.googleapis.com`,
   and the data-residency values `eu`/`us` target `aiplatform.eu.rep.googleapis.com` /
   `aiplatform.us.rep.googleapis.com`. Requests that previously reached the global endpoint while
   configured with a regional location will now hit the regional endpoint. If you relied on the
   global host for a regional location, pass `global` (or `null`) explicitly:

   ```diff
   -Factory::createPlatform('europe-west1', 'my-project'); // used aiplatform.googleapis.com
   +Factory::createPlatform('global', 'my-project'); // keep the global host
   ```

   The same applies to the AI Bundle, which passes its configured `location` to the factory:

   ```diff
   ai:
       platform:
           vertexai:
   -            location: 'europe-west1' # used aiplatform.googleapis.com
   +            location: 'global' # keep the global host
               project_id: 'my-project'
   ```

   A `location` that is neither `global`, `eu`/`us`, nor a region (e.g. `europe-west1`) is now
   rejected with an `InvalidArgumentException` instead of being sent to a non-existing host.

Store
-----

 * The `StoreInterface::clear()` method was added to the interface. It removes all documents from the store,
   while keeping the underlying table, index or collection intact - in contrast to `ManagedStoreInterface::drop()`,
   which removes the infrastructure itself. Custom stores need to implement the new method:

   ```php
   public function clear(array $options = []): void;

   // Usage
   $store->clear();
   ```

 * The Manticore Search `Store` now creates its `uuid` column as a `STRING` attribute instead of a `TEXT` field,
   because removing documents by id is not supported on stored text fields and failed with a server error.
   Existing tables need to be recreated (`drop()` + `setup()`) for `remove()` to work.

 * The `endpointUrl` and `apiKey` parameter for Typesense `Store` has been removed, use `StoreFactory` instead
 * The `accountId`, `apiKey`, and `endpointUrl` parameter for Cloudflare `Store` has been removed, use `StoreFactory` instead
 * The `endpoint` parameter for SurrealDB `Store` has been removed, use `StoreFactory` instead

 * Endpoint URLs are now normalized across all HTTP store bridges: a trailing slash is tolerated, and
   path-prefixed endpoints behind a reverse proxy keep their prefix.

 * The endpoint constructor argument has been renamed to `$endpoint` for consistency across bridges.
   Positional usage is unaffected; update named arguments:

   ```diff
   -new Symfony\AI\Store\Bridge\Supabase\Store($httpClient, url: $url, ...);
   +new Symfony\AI\Store\Bridge\Supabase\Store($httpClient, endpoint: $url, ...);
   ```

   | Bridge          | Old argument   | New argument |
   | --------------- | -------------- | ------------ |
   | ManticoreSearch | `$host`        | `$endpoint`  |
   | Milvus          | `$endpointUrl` | `$endpoint`  |
   | Supabase        | `$url`         | `$endpoint`  |
   | SurrealDb       | `$endpointUrl` | `$endpoint`  |

 * Postgres Store now uses quoted identifiers for table and column names, so they are case-sensitive. If you relied on
   implicit lowercasing of unquoted identifiers, adopt them so they match the case of your table and column names.

UPGRADE FROM 0.9 to 0.10
========================

Agent
-----

 * `SystemPromptInputProcessor` and `MemoryInputProcessor` now modify the message bag in place
   instead of replacing it with a clone, so injected system messages and messages appended during
   the agent run (e.g. tool calls) end up in the caller's bag. To keep your bag untouched:

   ```diff
   -$agent->call($messages);
   +$agent->call(clone $messages);
   ```

   Alternatively, if you do want to keep the appended messages in your bag (e.g. for conversation
   history) but need to render or re-send only the conversational messages, strip the tool-call
   messages and tool-call-only assistant messages with the new `MessageBag::withoutToolMessages()`:

   ```diff
   -$messages->withoutSystemMessage()->getMessages();
   +$messages->withoutSystemMessage()->withoutToolMessages()->getMessages();
   ```

 * The `maxToolCalls` parameter of `AgentProcessor` now defaults to `50` instead of `null`. The tool-calling
   loop is therefore bounded out of the box and throws a `MaxIterationsExceededException` once the limit is
   reached. If you relied on the previous unbounded behaviour, pass `null` explicitly:

   ```diff
   -$processor = new AgentProcessor($toolbox);
   +$processor = new AgentProcessor($toolbox, maxToolCalls: null);
   ```

   To raise or lower the cap instead, pass the desired value:

   ```diff
   -$processor = new AgentProcessor($toolbox);
   +$processor = new AgentProcessor($toolbox, maxToolCalls: 75);
   ```

AI Bundle
---------

 * Agent tools are now opt-in. Previously, when an agent did not configure the `tools` option, all
   services tagged with `ai.tool` (e.g. classes using the `#[AsTool]` attribute) were injected into
   the agent's toolbox. Now an agent without the `tools` option (or with `tools` set to `null` or an
   empty list) gets no toolbox at all. To keep the previous behavior, enable tools explicitly:

   ```diff
    ai:
        agent:
            my_agent:
                model: 'gpt-4o-mini'
   +            tools: true
   ```

   Configuring an explicit list of tools, or `tools: false`, keeps working unchanged. Additionally,
   enabling `prompt.include_tools` for an agent without configured tools now throws an exception.

 * Tool-calling agents are now bounded by default. Following the `AgentProcessor` change above, an
   agent's tool-calling loop is capped at `50` iterations and throws a `MaxIterationsExceededException`
   once exceeded. Configure the cap per agent via the new `max_tool_calls` option, or set it to `null`
   to restore the previous unbounded behaviour:

   ```diff
    ai:
        agent:
            my_agent:
                model: 'gpt-4o-mini'
   +            max_tool_calls: null # or any integer to adjust the cap
   ```

Platform
--------

 * The models.dev bridge `Factory` and `BridgeResolver` classes were removed. Build providers with
   the regular bridge factories, passing a models.dev `ModelCatalog` (which now carries the model
   class the target bridge expects), and resolve base URLs with `ProviderRegistry`.

   For a provider with a specialized bridge:

   ```diff
   -use Symfony\AI\Platform\Bridge\ModelsDev\Factory;
   -
   -$platform = Factory::createPlatform('anthropic', $_ENV['ANTHROPIC_API_KEY']);
   +use Symfony\AI\Platform\Bridge\Anthropic\Factory as AnthropicFactory;
   +use Symfony\AI\Platform\Bridge\ModelsDev\ModelCatalog;
   +
   +$platform = AnthropicFactory::createPlatform(
   +    apiKey: $_ENV['ANTHROPIC_API_KEY'],
   +    modelCatalog: new ModelCatalog('anthropic'),
   +);
   ```

   For an OpenAI-compatible provider:

   ```diff
   -use Symfony\AI\Platform\Bridge\ModelsDev\Factory;
   -
   -$platform = Factory::createPlatform('deepseek', $_ENV['DEEPSEEK_API_KEY']);
   +use Symfony\AI\Platform\Bridge\Generic\Factory as GenericFactory;
   +use Symfony\AI\Platform\Bridge\ModelsDev\ModelCatalog;
   +use Symfony\AI\Platform\Bridge\ModelsDev\ProviderRegistry;
   +
   +$registry = new ProviderRegistry();
   +$platform = GenericFactory::createPlatform(
   +    baseUrl: $registry->getApiBaseUrl('deepseek'),
   +    apiKey: $_ENV['DEEPSEEK_API_KEY'],
   +    modelCatalog: new ModelCatalog('deepseek'),
   +);
   ```

 * The models.dev bridge `ModelResolver` class was removed. To route across multiple providers,
   compose them into a `Platform` and rely on its default router (`CatalogBasedModelRouter`), which
   picks the first provider in array order whose catalog owns the model; order the providers to
   disambiguate model ids exposed by more than one of them.

 * `PlatformInterface::invoke()` now accepts `string|Model` for its first argument, and
   `ProviderInterface::invoke()` and `ProviderInterface::supports()` were widened the same way. Custom
   implementations and decorators must widen their signatures accordingly:

   ```diff
   -public function invoke(string $model, array|string|object $input, array $options = []): DeferredResult
   +public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult

   -public function supports(string $model): bool
   +public function supports(string|Model $model): bool
   ```

 * The Anthropic, Generic, OpenAI, OpenResponses, Cerebras, DeepSeek, Mistral, Cohere, Gemini,
   Perplexity, Scaleway, and VertexAI bridges now throw `ExceedContextSizeException` when a 400
   response reports a context overflow (previously `BadRequestException`, or a generic
   `RuntimeException` for the Scaleway and VertexAI bridges). As `ExceedContextSizeException` does
   not extend `BadRequestException`, catch it explicitly:

   ```diff
   +use Symfony\AI\Platform\Exception\ExceedContextSizeException;

    try {
        $result = $platform->invoke($model, $messages)->getResult();
   +} catch (ExceedContextSizeException $e) {
   +    // shrink the conversation and retry
    } catch (BadRequestException $e) {
        // ...
    }
   ```

Store
-----

 * The `ClickHouse`, `Redis`, `SurrealDb`, and `InMemory` store implementations are now `final`.
   Extending them is no longer possible; compose or decorate `StoreInterface` instead.

UPGRADE FROM 0.8 to 0.9
=======================

Chat
----

 * `MessageNormalizer` now emits an ordered `parts` field for `AssistantMessage` to preserve the sequence
   of `Text`, `Thinking`, and `ToolCall` blocks. Payloads stored under the previous format (only `content`
   and `toolsCalls`) still denormalize, but the ordering between text and tool calls is not reconstructed.
   Re-normalize stored chat history to upgrade it to the new format.

Mate
----

 * The default user namespace scaffolded by `mate init` changed from `App\Mate\` to `Mate\`.
   Existing projects must update their `composer.json` autoload entry and move user-defined
   tool classes into the new namespace:

   ```diff
    {
        "autoload-dev": {
            "psr-4": {
   -            "App\\Mate\\": "mate/src/"
   +            "Mate\\": "mate/src/"
            }
        }
    }
   ```

   ```diff
   -namespace App\Mate;
   +namespace Mate;
   ```

   After updating, run `composer dump-autoload`.

Platform
--------

 * The OpenAI Responses bridges return `MultiPartResult` instead of `ChoiceResult` for multi-item output. Iterate parts instead of treating them as alternative completions:

   ```diff
   -if ($result instanceof ChoiceResult) {
   -    foreach ($result->getContent() as $alternative) { /* ... */ }
   -}
   +if ($result instanceof MultiPartResult) {
   +    foreach ($result as $part) { /* ... */ }
   +}
   ```

 * Reasoning summaries from OpenAI Responses bridges are exposed as one `ThinkingResult` per `summary_text` chunk instead of being folded into a `TextResult`:

   ```diff
   -$part instanceof TextResult ? $part->getContent() : null
   +$part instanceof ThinkingResult ? $part->getContent() : null
   ```

 * `AssistantMessage` takes a variadic list of `ContentInterface` parts instead of separate
   `content`/`toolCalls`/`thinkingContent`/`thinkingSignature` arguments. New content classes:
   `Message\Content\Thinking`, `Message\Content\ExecutableCode`, `Message\Content\CodeExecution`.
   `Result\ToolCall` now implements `ContentInterface` and can be passed directly:

   ```diff
   -new AssistantMessage(
   -    content: 'Hello',
   -    toolCalls: [new ToolCall('id1', 'fn', ['a' => 1])],
   -    thinkingContent: 'reasoning',
   -    thinkingSignature: 'sig',
   -);
   +new AssistantMessage(
   +    new Thinking('reasoning', 'sig'),
   +    new Text('Hello'),
   +    new ToolCall('id1', 'fn', ['a' => 1]),
   +);
   ```

   `getContent()` returns `ContentInterface[]`; use `asText()` for the concatenated text.
   `getToolCalls()` returns `ToolCall[]` (no longer `?array`). `getThinking()` returns `Thinking[]` and
   replaces `hasThinkingContent()`/`getThinkingContent()`/`getThinkingSignature()`.

 * `Message::ofAssistant()` is variadic and accepts `string`, `ContentInterface`, or `ResultInterface`
   arguments — `TextResult`/`ThinkingResult`/`ToolCallResult`/`ExecutableCodeResult`/`CodeExecutionResult`
   map to their content equivalents and `MultiPartResult` is unwrapped recursively. Result types without
   a known mapping (e.g. `BinaryResult`, `ObjectResult`) throw `InvalidArgumentException` so unhandled
   cases surface; stringify them in the caller before passing them in:

   ```diff
   -Message::ofAssistant($objectResult);
   +Message::ofAssistant($objectResult->getContent()->toString());
   ```

 * Anthropic `ResultConverter` returns a `ThinkingResult` (or a `MultiPartResult` containing one) for
   responses with `thinking` blocks. A thinking-only response previously raised `RuntimeException`. Update
   any `try`/`catch` and any code that assumed the converter only returned `TextResult` or `ToolCallResult`.

Store
-----

 * Add support for `ScopingHttpClient` in Meilisearch `Store`
 * The `endpointUrl` parameter for Meilisearch `Store` has been removed
 * The `apiKey` parameter for Meilisearch `Store` has been removed
 * A `StoreFactory` has been introduced for Meilisearch `Store`
 * The Meilisearch `Store` no longer reads `$options['q']` in `query()`. Use `HybridQuery` to combine vector and full-text search:

   ```diff
   -$store->query(new VectorQuery($embedding), ['q' => 'keyword', 'semanticRatio' => 0.5]);
   +$store->query(new HybridQuery($embedding, 'keyword', 0.5));
   ```

 * Factory methods `fromPdo` and `fromDbal` for `Symfony\AI\Store\Bridge\Postgres\Store` moved to
   `Symfony\AI\Store\Bridge\Postgres\StoreFactory`:

   ```diff
   -Store::fromPdo($pdo, $tableName, $vectorFieldName, $distance);
   +StoreFactory::createStoreFromPdo($pdo, $tableName, $vectorFieldName, $distance, $lang);
   -Store::fromDbal($connection, $tableName, $vectorFieldName, $distance);
   +StoreFactory::createStoreFromDbal($connection, $tableName, $vectorFieldName, $distance, $lang);
   ```

UPGRADE FROM 0.7 to 0.8
=======================

Agent
-----

 * The `SimilaritySearch::$usedDocuments` property is no longer public. Use `getUsedDocuments()` instead:

   ```diff
   -$usedDocuments = $similaritySearch->usedDocuments;
   +$usedDocuments = $similaritySearch->getUsedDocuments();
   ```

 * The `public array $calls` property of `TraceableAgent` and `TraceableToolbox` has been changed to `private`. Use the new `getCalls()` method instead:

   ```diff
   -$traceableAgent->calls;
   +$traceableAgent->getCalls();

   -$traceableToolbox->calls;
   +$traceableToolbox->getCalls();
   ```

 * The constructors of `StaticMemoryProvider` and `ToolCallsExecuted` no longer accept variadic parameters. Pass an array instead:

   ```diff
   -new StaticMemoryProvider('fact1', 'fact2');
   +new StaticMemoryProvider(['fact1', 'fact2']);

   -new StaticMemoryProvider('fact1');
   +new StaticMemoryProvider(['fact1']);

   -new ToolCallsExecuted($toolResult1, $toolResult2);
   +new ToolCallsExecuted([$toolResult1, $toolResult2]);

   -new ToolCallsExecuted($toolResult1);
   +new ToolCallsExecuted([$toolResult1]);
   ```

AI Bundle
---------

 * The service ID `ai.agent.response_format_factory` has been renamed to `ai.platform.response_format_factory`:

   ```diff
   -$container->get('ai.agent.response_format_factory');
   +$container->get('ai.platform.response_format_factory');
   ```

Chat
----

 * The `public array $calls` property of `TraceableChat` and `TraceableMessageStore` has been changed to `private`. Use the new `getCalls()` method instead:

   ```diff
   -$traceableChat->calls;
   +$traceableChat->getCalls();

   -$traceableMessageStore->calls;
   +$traceableMessageStore->getCalls();
   ```

Platform
--------

 * The `#[With]` attribute has been renamed to `#[Schema]`. The `WithAttributeDescriber` class has been renamed to
   `SchemaAttributeDescriber` and the related service id `ai.platform.json_schema.describer.with_attribute` to
   `ai.platform.json_schema.describer.schema_attribute`.

   ```diff
   -use Symfony\AI\Platform\Contract\JsonSchema\Attribute\With;
   +use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;

   -#[With(minimum: 0, maximum: 10)]
   +#[Schema(minimum: 0, maximum: 10)]
    int $number,
   ```

 * The `ImageResult::$revisedPrompt` property is no longer public. Use `getRevisedPrompt()` instead:

   ```diff
   -$revisedPrompt = $imageResult->revisedPrompt;
   +$revisedPrompt = $imageResult->getRevisedPrompt();
   ```

 * The `public array $calls` property and `public \WeakMap $resultCache` property of `TraceablePlatform` have been changed to `private`. Use the new `getCalls()` and `getResultCache()` methods instead:

   ```diff
   -$traceablePlatform->calls;
   +$traceablePlatform->getCalls();

   -$traceablePlatform->resultCache;
   +$traceablePlatform->getResultCache();
   ```

 * Bridge factories are now unified as a single `Factory` class per bridge (replacing `PlatformFactory`), with explicit
   `createProvider()` and `createPlatform()` methods. `createPlatform()` returns a ready-to-use `Platform` for the
   standalone case (most common). `createProvider()` returns a `ProviderInterface` for composing multiple providers
   into one `Platform` (multi-provider auto-routing, load balancing, failover). Update your imports and method calls:

   ```diff
   -use Symfony\AI\Platform\Bridge\OpenAi\PlatformFactory;
   +use Symfony\AI\Platform\Bridge\OpenAi\Factory;

   -$platform = PlatformFactory::create(apiKey: 'sk-...');
   +$platform = Factory::createPlatform(apiKey: 'sk-...');
   ```

   The same rename applies to every bridge. Multi-provider composition is now straightforward:

   ```php
   use Symfony\AI\Platform\Bridge\Anthropic\Factory as AnthropicFactory;
   use Symfony\AI\Platform\Bridge\OpenAi\Factory as OpenAiFactory;
   use Symfony\AI\Platform\Platform;

   $platform = new Platform([
       OpenAiFactory::createProvider(apiKey: 'sk-...'),
       AnthropicFactory::createProvider(apiKey: 'sk-...'),
   ]);

   $platform->invoke('gpt-4o', $messages);             // → OpenAI
   $platform->invoke('claude-3-5-sonnet', $messages);  // → Anthropic
   ```

   `Platform` is now a router over one or more `ProviderInterface` instances. Its constructor signature changed to
   `(array $providers, ?ModelRouterInterface $modelRouter, ?EventDispatcherInterface $eventDispatcher)`. Model
   invocations dispatch a new `ModelRoutingEvent` before resolution, allowing listeners to modify the model name,
   input, options, or short-circuit routing by setting a provider directly via `$event->setProvider(...)`.

 * The constructors of `VectorResult`, `ToolCallResult`, `RerankingResult`, `ToolCallComplete`, and `ImageResult`
   (OpenAI DallE bridge) no longer accept variadic parameters. Pass an array instead:

   ```diff
   -new VectorResult($vector1, $vector2);
   +new VectorResult([$vector1, $vector2]);

   -new ToolCallResult($toolCall1, $toolCall2);
   +new ToolCallResult([$toolCall1, $toolCall2]);

   -new RerankingResult($entry1, $entry2);
   +new RerankingResult([$entry1, $entry2]);

   -new ToolCallComplete($toolCall1, $toolCall2);
   +new ToolCallComplete([$toolCall1, $toolCall2]);

   -new ImageResult(null, $image1, $image2);
   +new ImageResult(null, [$image1, $image2]);
   ```

 * Properties of all HuggingFace Output classes have been changed from public to private readonly. Use getter methods instead:

   ```diff
   -$classification->label;
   -$classification->score;
   +$classification->getLabel();
   +$classification->getScore();
   ```

   Affected classes: `Classification`, `ClassificationResult`, `DetectedObject`, `FillMaskResult`,
   `ImageSegment`, `ImageSegmentationResult`, `MaskFill`, `ObjectDetectionResult`,
   `QuestionAnsweringResult`, `SentenceSimilarityResult`, `TableQuestionAnsweringResult`,
   `Token`, `TokenClassificationResult`, `ZeroShotClassificationResult`.

 * The `Contract::create()` factory method and all bridge-specific `Contract::create()` methods no longer
   accept variadic `NormalizerInterface` arguments. Pass an array instead:

   ```diff
   -Contract::create(new MyNormalizer(), new AnotherNormalizer());
   +Contract::create([new MyNormalizer(), new AnotherNormalizer()]);

   -AnthropicContract::create(new MyNormalizer());
   +AnthropicContract::create([new MyNormalizer()]);
   ```

   This affects the following classes: `Contract`, `AnthropicContract`, `CartesiaContract`,
   `ClaudeCodeContract`, `CodexContract`, `DecartContract`, `ElevenLabsContract`,
   `GeminiContract` (Gemini and VertexAi bridges), `HuggingFaceContract`, `OllamaContract`,
   `OpenAiContract`, `OpenResponsesContract`, `PerplexityContract`, `VoyageContract`.

Store
-----

 * The `public array $calls` property of `TraceableStore` has been changed to `private`. Use the new `getCalls()` method instead:

   ```diff
   -$traceableStore->calls;
   +$traceableStore->getCalls();
   ```

UPGRADE FROM 0.6 to 0.7
=======================

Agent
-----

 * The `Symfony\AI\Agent\Toolbox\ToolFactory\AbstractToolFactory` class has been removed. If you extended it to create
   a custom tool factory, implement `ToolFactoryInterface` yourself and use `Symfony\AI\Platform\Contract\JsonSchema\Factory`
   directly if needed.
 * The `ToolFactoryInterface::getTool()` method signature has changed to accept `object|string` instead of `string`:

   ```diff
   -public function getTool(string $reference): iterable;
   +public function getTool(object|string $reference): iterable;
   ```

 * The `SimilaritySearch` tool now requires a `RetrieverInterface` instead of `VectorizerInterface` and `StoreInterface`:

   ```diff
   -use Symfony\AI\Store\Document\VectorizerInterface;
   -use Symfony\AI\Store\StoreInterface;
   +use Symfony\AI\Store\Retriever;

   -$similaritySearch = new SimilaritySearch($vectorizer, $store);
   +$retriever = new Retriever($store, $vectorizer);
   +$similaritySearch = new SimilaritySearch($retriever);
   ```

 * The `SimilaritySearch` tool now accepts an optional `$promptTemplate` parameter to customize the result header (default: `'Found documents with the following information:'`)
 * `Toolbox\StreamListener::onChunk()` has been renamed to `onDelta()`.
   The listener now checks `$delta instanceof TextDelta` instead of
   `is_string($chunk)` to accumulate the assistant text buffer.
 * The `StreamListener` now reacts to `ToolCallComplete` instead of
   `ToolCallResult`. If you have a custom `StreamListener` or check for
   `ToolCallResult` in stream consumers, update to `ToolCallComplete`.

AI Bundle
---------

 * The traceable profiler decorators have been moved to their respective components. Update your imports if you
   reference them directly:

   ```diff
   -use Symfony\AI\AiBundle\Profiler\TraceablePlatform;
   +use Symfony\AI\Platform\TraceablePlatform;

   -use Symfony\AI\AiBundle\Profiler\TraceableAgent;
   +use Symfony\AI\Agent\TraceableAgent;

   -use Symfony\AI\AiBundle\Profiler\TraceableToolbox;
   +use Symfony\AI\Agent\Toolbox\TraceableToolbox;

   -use Symfony\AI\AiBundle\Profiler\TraceableStore;
   +use Symfony\AI\Store\TraceableStore;

   -use Symfony\AI\AiBundle\Profiler\TraceableChat;
   +use Symfony\AI\Chat\TraceableChat;

   -use Symfony\AI\AiBundle\Profiler\TraceableMessageStore;
   +use Symfony\AI\Chat\TraceableMessageStore;
   ```

 * The `api_catalog` option for `Ollama` has been removed as the catalog is now automatically fetched from the Ollama server
 * The `api_key` option for `Ollama` is now `null` by default to allow the usage of a `ScopingHttpClient`
 * The `endpoint` option for `Ollama` is now `null` by default to allow the usage of a `ScopingHttpClient`
 * The `strategy` option for `Cache` store is now `cosine` by default
 * The `DistanceCalculator` is no longer a service when using `Cache` store

Chat
----

 * The `ChatInterface` now has a `stream()` method. If you implement this interface,
   you need to add this method to your implementation.

Mate
----

 * Run `vendor/bin/mate discover` to update the generated `AGENT_INSTRUCTIONS.md` file with the latest
   tool descriptions and agent instructions.

Platform
--------

 * `ModelCatalog` in `Ollama` has been replaced by `OllamaApiCatalog`
 * `OllamaApiCatalog` in `Ollama` has been renamed to `ModelCatalog`
 * `Ollama` model is now `final`
 * `ModelCatalog` in `ElevenLabs` has been replaced by `ElevenLabsApiCatalog`
 * `ElevenLabsApiCatalog` in `ElevenLabs` has been renamed to `ModelCatalog`
 * `ChunkEvent` has been replaced by `DeltaEvent`. The `onChunk(ChunkEvent)` method
   on `ListenerInterface` is now `onDelta(DeltaEvent)`. Update all implementations:
   - `onChunk(ChunkEvent $event)` → `onDelta(DeltaEvent $event)`
   - `$event->getChunk()` → `$event->getDelta()`
   - `$event->setChunk(...)` → `$event->setDelta(...)`
   - `$event->skipChunk()` → `$event->skipDelta()`
   - `$event->isChunkSkipped()` → `$event->isDeltaSkipped()`
 * Stream generators in bridge `ResultConverter` classes now yield typed
   `DeltaInterface` objects instead of raw strings. Consumers iterating
   `StreamResult::getContent()` that expect `string` chunks must check for
   `TextDelta` instead:
   - `is_string($chunk)` → `$chunk instanceof TextDelta`, then use `$chunk->getText()`
 * New streaming delta types in `Symfony\AI\Platform\Result\Stream\Delta\`:
   `TextDelta`, `ThinkingDelta`, `ThinkingSignature`, `ThinkingStart`,
   `ToolCallStart`, `ToolInputDelta`, `BinaryDelta`, `ChoiceDelta`,
   `ToolCallComplete`, `ThinkingComplete`. These are yielded by bridge converters during streaming.
 * `Symfony\AI\Platform\Bridge\Ollama\OllamaMessageChunk` has been removed.
   Ollama streams now yield semantic deltas like the other bridges:
   - text content → `TextDelta`
   - thinking content → `ThinkingDelta`
   - completed tool calls → `ToolCallComplete`
   - final usage → `TokenUsage`

   ```diff
   -if ($chunk instanceof OllamaMessageChunk) {
   -    echo $chunk->getContent();
   -}
   +if ($chunk instanceof TextDelta) {
   +    echo $chunk->getText();
   +}
   ```
 * `Symfony\AI\Platform\Bridge\Perplexity\PerplexitySearchResults`,
   `Symfony\AI\Platform\Bridge\Perplexity\PerplexityCitations`, and
   `Symfony\AI\Platform\Bridge\Perplexity\StreamListener` have been
   removed. Perplexity now emits generic `MetadataDelta` instances internally,
   which are promoted to result metadata during stream consumption.

   If you relied on those deltas directly, read metadata instead:

   ```diff
   -if ($delta instanceof PerplexitySearchResults) {
   -    $results = $delta->getSearchResults();
   -}
   -if ($delta instanceof PerplexityCitations) {
   -    $citations = $delta->getCitations();
   -}
   +$results = $result->getMetadata()->get('search_results');
   +$citations = $result->getMetadata()->get('citations');
   ```
 * `BinaryResult`, `ChoiceResult`, `ToolCallResult`, and `ThinkingContent` no
   longer implement `DeltaInterface`. Stream generators now yield proper delta
   types instead of result objects:
   - `ToolCallResult` → `ToolCallComplete`: use `$delta instanceof ToolCallComplete`
     and `$delta->getToolCalls()`.
   - `ThinkingContent` → `ThinkingComplete`: use `$delta instanceof ThinkingComplete`
     and `$delta->getThinking()` / `$delta->getSignature()`.
   - `BinaryResult` → `BinaryDelta`: use `$delta instanceof BinaryDelta`
     and `$delta->getData()` / `$delta->getMimeType()`.
   - `ChoiceResult` → `ChoiceDelta`: use `$delta instanceof ChoiceDelta`
     and `$delta->getDeltas()`.
 * `ThinkingContent` has been removed in favor of `ThinkingComplete`.
 * The `Usage` delta class has been removed. Bridges now yield `TokenUsage`
   objects directly in streams instead.

Store
-----

 * The `Retriever` constructor has a new `?EventDispatcherInterface $eventDispatcher` parameter
   inserted as 3rd argument before `LoggerInterface $logger`. If you pass `$logger` positionally,
   update to use a named argument:

   ```diff
   -$retriever = new Retriever($store, $vectorizer, $logger);
   +$retriever = new Retriever($store, $vectorizer, logger: $logger);
   ```
 * Add support for `ScopingHttpClient` in `AzureSearchStore`
 * The `endpointUrl` parameter for `AzureSearchStore` has been removed
 * The `apiKey` parameter for `AzureSearchStore` has been removed
 * The `apiVersion` parameter for `AzureSearchStore` has been removed
 * A `StoreFactory` has been introduced for `AzureSearchStore`
 * The `endpointUrl` parameter for Weaviate `Store` has been removed
 * The `apiKey` parameter for Weaviate `Store` has been removed
 * A `StoreFactory` has been introduced for `Cache`

UPGRADE FROM 0.5 to 0.6
=======================

AI Bundle
---------

 * The `api_key` option for `ElevenLabs` is not required anymore if a `ScopedHttpClient` is used in `http_client` option

Platform
--------

 * The `PlatformFactory` is now in charge of creating `ElevenLabsApiCatalog` if `apiCatalog` is provided as `true`
 * `Symfony\AI\Platform\TokenUsage\TokenUsageInterface` has two new methods:
   `getCacheCreationTokens()` and `getCacheReadTokens()`

UPGRADE FROM 0.4 to 0.5
=======================

Platform
--------

 * The `hostUrl` parameter for `ElevenLabsClient` has been removed
 * The `host` parameter for `ElevenLabsApiCatalog` has been removed
 * The `hostUrl` parameter for `PlatformFactory::create()` in `ElevenLabs` has been renamed to `endpoint`

UPGRADE FROM 0.3 to 0.4
=======================

Agent
-----

 * The `keepToolMessages` parameter of `AgentProcessor` has been removed and replaced with `excludeToolMessages`.
   Tool messages (`AssistantMessage` with tool call invocations and `ToolCallMessage` with tool call results) are now
   **preserved** in the `MessageBag` by default.

   If you were opting in to keep tool messages, just remove the parameter:

   ```diff
   -$processor = new AgentProcessor($toolbox, keepToolMessages: true);
   +$processor = new AgentProcessor($toolbox);
   ```

   If you were explicitly discarding tool messages, use the new parameter:

   ```diff
   -$processor = new AgentProcessor($toolbox, keepToolMessages: false);
   +$processor = new AgentProcessor($toolbox, excludeToolMessages: true);
   ```

   If you were relying on the previous default (tool messages discarded), opt in explicitly:

   ```diff
   -$processor = new AgentProcessor($toolbox);
   +$processor = new AgentProcessor($toolbox, excludeToolMessages: true);
   ```

 * The `Symfony\AI\Agent\Toolbox\Tool\Agent` class has been renamed to `Symfony\AI\Agent\Toolbox\Tool\Subagent`:

   ```diff
   -use Symfony\AI\Agent\Toolbox\Tool\Agent;
   +use Symfony\AI\Agent\Toolbox\Tool\Subagent;

   -$agentTool = new Agent($agent);
   +$subagent = new Subagent($agent);
   ```

AI Bundle
---------

 * The service ID prefix for agent tools wrapping sub-agents has changed from `ai.toolbox.{agent}.agent_wrapper.`
   to `ai.toolbox.{agent}.subagent.`:

   ```diff
   -$container->get('ai.toolbox.my_agent.agent_wrapper.research_agent');
   +$container->get('ai.toolbox.my_agent.subagent.research_agent');
   ```

 * An indexer configured with a `source`, now wraps the indexer with a `Symfony\AI\Store\Indexer\ConfiguredSourceIndexer` decorator. This is
   transparent - the configured source is still used by default, but can be overridden by passing a source to `index()`.

 * The `host_url` parameter for `Ollama` platform has been renamed `endpoint`.

Platform
-------

 * The `hostUrl` parameter for `OllamaClient` has been removed
 * The `host` parameter for `OllamaApiCatalog` has been removed
 * The `hostUrl` parameter for `PlatformFactory::create()` in `Ollama` has been renamed to `endpoint`

Store
-----

 * The `Symfony\AI\Store\Indexer` class has been replaced with two specialized implementations:
   - `Symfony\AI\Store\Indexer\SourceIndexer`: For indexing from sources (file paths, URLs, etc.) using a `LoaderInterface`
   - `Symfony\AI\Store\Indexer\DocumentIndexer`: For indexing documents directly without a loader

   ```diff
   -use Symfony\AI\Store\Indexer;
   +use Symfony\AI\Store\Indexer\SourceIndexer;

   -$indexer = new Indexer($loader, $vectorizer, $store, '/path/to/source');
   -$indexer->index();
   +$indexer = new SourceIndexer($loader, $vectorizer, $store);
   +$indexer->index('/path/to/file');
   ```

   For indexing documents directly:

   ```php
   use Symfony\AI\Store\Document\TextDocument;
   use Symfony\AI\Store\Indexer\DocumentIndexer;

   $indexer = new DocumentIndexer($processor);
   $indexer->index(new TextDocument($id, 'content'));
   $indexer->index([$document1, $document2]);
   ```

 * The `Symfony\AI\Store\ConfiguredIndexer` class has been renamed to `Symfony\AI\Store\Indexer\ConfiguredSourceIndexer`:

   ```diff
   -use Symfony\AI\Store\ConfiguredIndexer;
   +use Symfony\AI\Store\Indexer\ConfiguredSourceIndexer;

   -$indexer = new ConfiguredIndexer($innerIndexer, 'default-source');
   +$indexer = new ConfiguredSourceIndexer($sourceIndexer, 'default-source');
   ```

 * The `Symfony\AI\Store\IndexerInterface::index()` method signature has changed - the input parameter is no longer nullable:

   ```diff
   -public function index(string|iterable|null $source = null, array $options = []): void;
   +public function index(string|iterable|object $input, array $options = []): void;
   ```

 * The `Symfony\AI\Store\IndexerInterface::withSource()` method has been removed. Use the `$source` parameter of `index()` instead:

   ```diff
   -$indexer->withSource('/new/source')->index();
   +$indexer->index('/new/source');
   ```

 * The `Symfony\AI\Store\Document\TextDocument` and `Symfony\AI\Store\Document\VectorDocument` classes now only accept
   `string` or `int` types for the `$id` property. The `Uuid` type has been removed and auto-casting to `uuid` in store
   bridges has been removed as well:

   ```diff
    use Symfony\AI\Store\Document\TextDocument;
    use Symfony\AI\Store\Document\VectorDocument;
    use Symfony\Component\Uid\Uuid;

    -$textDoc = new TextDocument(Uuid::v4(), 'content');
    +$textDoc = new TextDocument(Uuid::v4()->toString(), 'content');

    -$vectorDoc = new VectorDocument(Uuid::v4(), [0.1, ...]);
    +$vectorDoc = new VectorDocument(Uuid::v4()->toString(), [0.1, ...]);
    ```

 * The `Symfony\AI\Store\Document\EmbeddableDocumentInterface::getId()` can only return `string` or `int` types now.

 * Properties of `Symfony\AI\Store\Document\VectorDocument` and `Symfony\AI\Store\Document\Loader\Rss\RssItem` have been changed to private, use getters instead of public properties:

   ```diff
   -$document->id;
   -$document->metadata;
   -$document->score;
   -$document->vector;
   +$document->getId();
   +$document->getMetadata();
   +$document->getScore();
   +$document->getVector();
   ```

 * The `StoreInterface::query()` method signature has changed to accept a `QueryInterface` instead of a `Vector`:

   ```diff
   -use Symfony\AI\Platform\Vector\Vector;
   +use Symfony\AI\Store\Query\VectorQuery;

   -$results = $store->query($vector, ['limit' => 10]);
   +$results = $store->query(new VectorQuery($vector), ['limit' => 10]);
   ```

   The Store component now supports multiple query types through a query abstraction system. Available query types:
   - `VectorQuery`: For vector similarity search (replaces the old `Vector` parameter)
   - `TextQuery`: For full-text search (when supported by the store)
   - `HybridQuery`: For combined vector + text search (when supported by the store)

   Check if a store supports a specific query type using the new `supports()` method:

   ```php
   if ($store->supports(VectorQuery::class)) {
       $results = $store->query(new VectorQuery($vector));
   }
   ```

 * The `Symfony\AI\Store\Retriever` constructor signature has changed - the first two arguments have been swapped:

   ```diff
   -use Symfony\AI\Store\Retriever;
   -
   -$retriever = new Retriever($vectorizer, $store, $logger);
   +$retriever = new Retriever($store, $vectorizer, $logger);
   ```

   This change aligns the constructor with the primary dependency (the store) being first, followed by the optional vectorizer.

UPGRADE FROM 0.2 to 0.3
=======================

Agent
-----

  * The `Symfony\AI\Agent\Toolbox\StreamResult` class has been removed in favor of a `StreamListener`. Checks should now target
    `Symfony\AI\Platform\Result\StreamResult` instead.
  * The `Symfony\AI\Agent\Toolbox\Source\SourceMap` class has been renamed to `SourceCollection`. Its methods have also been renamed:
    * `getSources()` is now `all()`
    * `addSource()` is now `add()`
  * The third argument of the `Symfony\AI\Agent\Toolbox\ToolResult::__construct()` method now expects a `SourceCollection` instead of an `array<int, Source>`

Platform
--------

 * The `TokenUsageAggregation::__construct()` method signature has changed from variadic to accept an array of `TokenUsageInterface`

   ```diff
   -$aggregation = new TokenUsageAggregation($usage1, $usage2);
   +$aggregation = new TokenUsageAggregation([$usage1, $usage2]);
   ```

 * The `Symfony\AI\Platform\CachedPlatform` has been renamed `Symfony\AI\Platform\Bridge\Cache\CachePlatform`
   * To use it, consider the following steps:
     * Run `composer require symfony/ai-cache-platform`
     * Change `Symfony\AI\Platform\CachedPlatform` namespace usages to `Symfony\AI\Platform\Bridge\Cache\CachePlatform`
     * The `ttl` option can be used in the configuration
 * Adopt usage of class `Symfony\AI\Platform\Serializer\StructuredOutputSerializer` to `Symfony\AI\Platform\StructuredOutput\Serializer`

UPGRADE FROM 0.1 to 0.2
=======================

Agent
-----

 * Constructor of `MemoryInputProcessor` now accepts an iterable of inputs instead of variadic arguments.

   ```php
   use Symfony\AI\Agent\Memory\MemoryInputProcessor;

   // Before
   $processor = new MemoryInputProcessor($input1, $input2);

   // After
   $processor = new MemoryInputProcessor([$input1, $input2]);
   ```

AI Bundle
---------

 * Agents are now injected using their configuration name directly, instead of appending Agent or MultiAgent

   ```diff
   public function __construct(
   -   private AgentInterface $blogAgent,
   +   private AgentInterface $blog,
   -   private AgentInterface $supportMultiAgent,
   +   private AgentInterface $support,
   ) {}
   ```

Platform
--------

 * The `ChoiceResult::__construct()` method signature has changed from variadic to accept an array of `ResultInterface`

   ```php
   use Symfony\AI\Platform\Result\ChoiceResult;

   // Before
   $choiceResult = new ChoiceResult($result1, $result2);

   // After
   $choiceResult = new ChoiceResult([$result1, $result2]);
   ```

Store
-----

* The `StoreInterface::remove()` method was added to the interface

  ```php
  public function remove(string|array $ids, array $options = []): void;

  // Usage
  $store->remove('vector-id-1');
  $store->remove(['vid-1', 'vid-2']);
  ```

 * The `StoreInterface::add()` method signature has changed from variadic to accept a single document or an array

   *Before:*
   ```php
   public function add(VectorDocument ...$documents): void;

   // Usage
   $store->add($document1, $document2);
   $store->add(...$documents);
   ```

   *After:*
   ```php
   public function add(VectorDocument|array $documents): void;

   // Usage
   $store->add($document);
   $store->add([$document1, $document2]);
   $store->add($documents);
   ```
