<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\AiBundle;

use Amp\Future;
use AsyncAws\S3Vectors\S3VectorsClient;
use Google\Auth\ApplicationDefaultCredentials;
use Google\Auth\FetchAuthTokenInterface;
use Mcp\Server\Capability\Attribute\Schema as McpSchema;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Attribute\AsOutputProcessor;
use Symfony\AI\Agent\Bridge\Cache\MessageStore as CacheMessageStore;
use Symfony\AI\Agent\Bridge\Cloudflare\MessageStore as CloudflareMessageStore;
use Symfony\AI\Agent\Bridge\Doctrine\DoctrineDbalMessageStore;
use Symfony\AI\Agent\Bridge\Mcp\McpToolbox;
use Symfony\AI\Agent\Bridge\Meilisearch\MessageStore as MeilisearchMessageStore;
use Symfony\AI\Agent\Bridge\MongoDb\MessageStore as MongoDbMessageStore;
use Symfony\AI\Agent\Bridge\Pogocache\MessageStore as PogocacheMessageStore;
use Symfony\AI\Agent\Bridge\Redis\MessageStore as RedisMessageStore;
use Symfony\AI\Agent\Bridge\Session\MessageStore as SessionMessageStore;
use Symfony\AI\Agent\Bridge\SurrealDb\MessageStore as SurrealDbMessageStore;
use Symfony\AI\Agent\InputProcessor\SystemPromptInputProcessor;
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\Agent\Memory\MemoryInputProcessor;
use Symfony\AI\Agent\Memory\StaticMemoryProvider;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Agent\MessageStore\ManagedMessageStoreInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Agent\MultiAgent\Handoff;
use Symfony\AI\Agent\MultiAgent\MultiAgent;
use Symfony\AI\Agent\OutputProcessorInterface;
use Symfony\AI\Agent\Speech\SpeechConfiguration;
use Symfony\AI\Agent\SpeechAgent;
use Symfony\AI\Agent\Toolbox\AmpToolExecutor;
use Symfony\AI\Agent\Toolbox\Approval\ApprovalPolicy;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\ChainToolbox;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\EventListener\SuspendToolCallsListener;
use Symfony\AI\Agent\Toolbox\FaultTolerantToolbox;
use Symfony\AI\Agent\Toolbox\FiberToolExecutor;
use Symfony\AI\Agent\Toolbox\Tool\Subagent;
use Symfony\AI\Agent\Toolbox\ToolFactory\ChainFactory;
use Symfony\AI\Agent\Toolbox\ToolFactory\MemoryToolFactory;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\AiBundle\DependencyInjection\DebugCompilerPass;
use Symfony\AI\AiBundle\DependencyInjection\DoctrineVectorDistancePass;
use Symfony\AI\AiBundle\DependencyInjection\FilePromptTemplateFactory;
use Symfony\AI\AiBundle\DependencyInjection\ProcessorCompilerPass;
use Symfony\AI\AiBundle\DependencyInjection\ProfilerDependenciesPass;
use Symfony\AI\AiBundle\DependencyInjection\RemovedToolEventsPass;
use Symfony\AI\AiBundle\DependencyInjection\SchemaProviderValidationPass;
use Symfony\AI\AiBundle\DependencyInjection\ToolEffectsPass;
use Symfony\AI\AiBundle\Exception\InvalidArgumentException;
use Symfony\AI\AiBundle\Mcp\ConnectionToolset;
use Symfony\AI\AiBundle\Platform\ModelOptionsPlatform;
use Symfony\AI\AiBundle\Profiler\DeferredToolbox;
use Symfony\AI\AiBundle\Security\Attribute\IsGrantedTool;
use Symfony\AI\McpBundle\Client\ServerConnectionInterface;
use Symfony\AI\Platform\Bridge\Albert\Factory as AlbertFactory;
use Symfony\AI\Platform\Bridge\AmazeeAi\Factory as AmazeeAiFactory;
use Symfony\AI\Platform\Bridge\Anthropic\Factory as AnthropicFactory;
use Symfony\AI\Platform\Bridge\Azure\OpenAi\Factory as AzureOpenAiFactory;
use Symfony\AI\Platform\Bridge\Bedrock\Factory as BedrockFactory;
use Symfony\AI\Platform\Bridge\Bedrock\Mantle\Factory as BedrockMantleFactory;
use Symfony\AI\Platform\Bridge\Cache\CachePlatform;
use Symfony\AI\Platform\Bridge\Cache\ResultNormalizer;
use Symfony\AI\Platform\Bridge\Cartesia\Factory as CartesiaFactory;
use Symfony\AI\Platform\Bridge\Cerebras\Factory as CerebrasFactory;
use Symfony\AI\Platform\Bridge\Cohere\Factory as CohereFactory;
use Symfony\AI\Platform\Bridge\Decart\Factory as DecartFactory;
use Symfony\AI\Platform\Bridge\Deepgram\Factory as DeepgramFactory;
use Symfony\AI\Platform\Bridge\DeepSeek\Factory as DeepSeekFactory;
use Symfony\AI\Platform\Bridge\DockerModelRunner\Factory as DockerModelRunnerFactory;
use Symfony\AI\Platform\Bridge\EdenAi\EdenAiJobClient;
use Symfony\AI\Platform\Bridge\EdenAi\Factory as EdenAiFactory;
use Symfony\AI\Platform\Bridge\ElevenLabs\Factory as ElevenLabsFactory;
use Symfony\AI\Platform\Bridge\Failover\FailoverModelRouter;
use Symfony\AI\Platform\Bridge\Fireworks\Factory as FireworksFactory;
use Symfony\AI\Platform\Bridge\Gemini\Batch\JobClient as GeminiJobClient;
use Symfony\AI\Platform\Bridge\Gemini\Factory as GeminiFactory;
use Symfony\AI\Platform\Bridge\Generic\Factory as GenericFactory;
use Symfony\AI\Platform\Bridge\Higgsfield\Factory as HiggsfieldFactory;
use Symfony\AI\Platform\Bridge\Higgsfield\HiggsfieldJobClient;
use Symfony\AI\Platform\Bridge\HuggingFace\Factory as HuggingFaceFactory;
use Symfony\AI\Platform\Bridge\LmStudio\Factory as LmStudioFactory;
use Symfony\AI\Platform\Bridge\MiniMax\Factory as MiniMaxFactory;
use Symfony\AI\Platform\Bridge\MiniMax\MiniMaxJobClient;
use Symfony\AI\Platform\Bridge\Mistral\Batch\JobClient as MistralJobClient;
use Symfony\AI\Platform\Bridge\Mistral\Factory as MistralFactory;
use Symfony\AI\Platform\Bridge\Ollama\Factory as OllamaFactory;
use Symfony\AI\Platform\Bridge\OpenAi\Batch\JobClient as OpenAiJobClient;
use Symfony\AI\Platform\Bridge\OpenAi\Factory as OpenAiFactory;
use Symfony\AI\Platform\Bridge\OpenResponses\Factory as OpenResponsesFactory;
use Symfony\AI\Platform\Bridge\OpenRouter\Factory as OpenRouterFactory;
use Symfony\AI\Platform\Bridge\Ovh\Factory as OvhFactory;
use Symfony\AI\Platform\Bridge\Perplexity\Factory as PerplexityFactory;
use Symfony\AI\Platform\Bridge\Scaleway\Factory as ScalewayFactory;
use Symfony\AI\Platform\Bridge\Together\Factory as TogetherFactory;
use Symfony\AI\Platform\Bridge\TransformersPhp\Factory as TransformersPhpFactory;
use Symfony\AI\Platform\Bridge\TypeSafe\Factory as TypeSafeFactory;
use Symfony\AI\Platform\Bridge\Venice\Factory as VeniceFactory;
use Symfony\AI\Platform\Bridge\Venice\VeniceJobClient;
use Symfony\AI\Platform\Bridge\VertexAi\Factory as VertexAiFactory;
use Symfony\AI\Platform\Bridge\Voyage\Factory as VoyageFactory;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Contract\JsonSchema\Provider\SchemaProviderInterface;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Job\JobClientInterface;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Message\Template;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\CachedModelCatalog;
use Symfony\AI\Platform\ModelCatalog\CompositeModelCatalog;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelCatalog\InMemoryModelCatalog;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\ProviderInterface;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\StructuredOutput\Validator\ViolationFormatterInterface;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\AI\Store\Bridge\AzureSearch\SearchStore as AzureSearchStore;
use Symfony\AI\Store\Bridge\AzureSearch\StoreFactory as AzureSearchStoreFactory;
use Symfony\AI\Store\Bridge\Cache\Store as CacheStore;
use Symfony\AI\Store\Bridge\Cache\StoreFactory as CacheStoreFactory;
use Symfony\AI\Store\Bridge\ChromaDb\Store as ChromaDbStore;
use Symfony\AI\Store\Bridge\ChromaDb\StoreFactory as ChromaDbStoreFactory;
use Symfony\AI\Store\Bridge\ClickHouse\Store as ClickHouseStore;
use Symfony\AI\Store\Bridge\ClickHouse\StoreFactory as ClickHouseStoreFactory;
use Symfony\AI\Store\Bridge\Cloudflare\Store as CloudflareStore;
use Symfony\AI\Store\Bridge\Cloudflare\StoreFactory as CloudflareStoreFactory;
use Symfony\AI\Store\Bridge\Doctrine\Dbal\Metric as DoctrineMetric;
use Symfony\AI\Store\Bridge\Doctrine\Dbal\Types\VectorType;
use Symfony\AI\Store\Bridge\Doctrine\EmbeddingListener;
use Symfony\AI\Store\Bridge\Doctrine\EntityEmbedder;
use Symfony\AI\Store\Bridge\Doctrine\EntityIndexer;
use Symfony\AI\Store\Bridge\Doctrine\Mirror\EntityRetriever;
use Symfony\AI\Store\Bridge\Doctrine\Mirror\MirrorListener;
use Symfony\AI\Store\Bridge\Doctrine\OrmStore as DoctrineOrmStore;
use Symfony\AI\Store\Bridge\Elasticsearch\Store as ElasticsearchStore;
use Symfony\AI\Store\Bridge\Elasticsearch\StoreFactory as ElasticsearchStoreFactory;
use Symfony\AI\Store\Bridge\ManticoreSearch\Store as ManticoreSearchStore;
use Symfony\AI\Store\Bridge\ManticoreSearch\StoreFactory as ManticoreSearchStoreFactory;
use Symfony\AI\Store\Bridge\MariaDb\Metric as MariaDbMetric;
use Symfony\AI\Store\Bridge\MariaDb\Store as MariaDbStore;
use Symfony\AI\Store\Bridge\Meilisearch\Store as MeilisearchStore;
use Symfony\AI\Store\Bridge\Meilisearch\StoreFactory as MeilisearchStoreFactory;
use Symfony\AI\Store\Bridge\Milvus\Store as MilvusStore;
use Symfony\AI\Store\Bridge\Milvus\StoreFactory as MilvusStoreFactory;
use Symfony\AI\Store\Bridge\MongoDb\Metric as MongoDbMetric;
use Symfony\AI\Store\Bridge\MongoDb\Store as MongoDbStore;
use Symfony\AI\Store\Bridge\Neo4j\Store as Neo4jStore;
use Symfony\AI\Store\Bridge\Neo4j\StoreFactory as Neo4jStoreFactory;
use Symfony\AI\Store\Bridge\OpenSearch\Store as OpenSearchStore;
use Symfony\AI\Store\Bridge\OpenSearch\StoreFactory as OpenSearchStoreFactory;
use Symfony\AI\Store\Bridge\Pinecone\Store as PineconeStore;
use Symfony\AI\Store\Bridge\Postgres\Metric as PostgresMetric;
use Symfony\AI\Store\Bridge\Postgres\Store as PostgresStore;
use Symfony\AI\Store\Bridge\Postgres\StoreFactory as PostgresStoreFactory;
use Symfony\AI\Store\Bridge\Qdrant\Store as QdrantStore;
use Symfony\AI\Store\Bridge\Qdrant\StoreFactory as QdrantStoreFactory;
use Symfony\AI\Store\Bridge\Redis\Metric as RedisMetric;
use Symfony\AI\Store\Bridge\Redis\Store as RedisStore;
use Symfony\AI\Store\Bridge\S3Vectors\Store as S3VectorsStore;
use Symfony\AI\Store\Bridge\Sqlite\Metric as SqliteMetric;
use Symfony\AI\Store\Bridge\Sqlite\Store as SqliteStore;
use Symfony\AI\Store\Bridge\Sqlite\StoreFactory as SqliteStoreFactory;
use Symfony\AI\Store\Bridge\Sqlite\VecStore as SqliteVecStore;
use Symfony\AI\Store\Bridge\Supabase\Store as SupabaseStore;
use Symfony\AI\Store\Bridge\Supabase\StoreFactory as SupabaseStoreFactory;
use Symfony\AI\Store\Bridge\SurrealDb\Store as SurrealDbStore;
use Symfony\AI\Store\Bridge\SurrealDb\StoreFactory as SurrealDbStoreFactory;
use Symfony\AI\Store\Bridge\Typesense\Store as TypesenseStore;
use Symfony\AI\Store\Bridge\Typesense\StoreFactory as TypesenseStoreFactory;
use Symfony\AI\Store\Bridge\Vektor\Store as VektorStore;
use Symfony\AI\Store\Bridge\Weaviate\Store as WeaviateStore;
use Symfony\AI\Store\Bridge\Weaviate\StoreFactory as WeaviateStoreFactory;
use Symfony\AI\Store\Distance\DistanceCalculator;
use Symfony\AI\Store\Distance\DistanceStrategy;
use Symfony\AI\Store\Document\Vectorizer;
use Symfony\AI\Store\Document\VectorizerInterface;
use Symfony\AI\Store\Indexer\ConfiguredSourceIndexer;
use Symfony\AI\Store\Indexer\DocumentIndexer;
use Symfony\AI\Store\Indexer\DocumentProcessor;
use Symfony\AI\Store\Indexer\SourceIndexer;
use Symfony\AI\Store\IndexerInterface;
use Symfony\AI\Store\InMemory\Store as InMemoryStore;
use Symfony\AI\Store\ManagedStoreInterface;
use Symfony\AI\Store\Retriever;
use Symfony\AI\Store\RetrieverInterface;
use Symfony\AI\Store\StoreInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class AiBundle extends AbstractBundle
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(new DebugCompilerPass());
        $container->addCompilerPass(new ProcessorCompilerPass());
        $container->addCompilerPass(new SchemaProviderValidationPass());
        $container->addCompilerPass(new ToolEffectsPass());
        $container->addCompilerPass(new DoctrineVectorDistancePass());
        $container->addCompilerPass(new ProfilerDependenciesPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->addCompilerPass(new RemovedToolEventsPass(), PassConfig::TYPE_BEFORE_REMOVING);
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (!$builder->hasExtension('doctrine') || !ContainerBuilder::willBeAvailable('symfony/ai-doctrine-store', VectorType::class, ['symfony/ai-bundle'])) {
            return;
        }

        foreach ($builder->getExtensionConfig('ai') as $config) {
            if ([] !== ($config['store']['doctrine'] ?? [])) {
                $builder->prependExtensionConfig('doctrine', ['dbal' => ['types' => [VectorType::NAME => VectorType::class]]]);

                return;
            }
        }
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->import('../config/options.php');
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->import('../config/services.php');

        $platformConfigs = $config['platform'] ?? [];
        if (isset($platformConfigs['failover'])) {
            // Built from the definitions of the other platforms
            $failover = $platformConfigs['failover'];
            unset($platformConfigs['failover']);
            $platformConfigs['failover'] = $failover;
        }

        foreach ($platformConfigs as $type => $platforms) {
            foreach ($platforms as $name => $platform) {
                $this->processPlatformConfig($type, $name, $platform, $builder);
            }

            if (isset($platforms['default'])) {
                $this->registerDefaultPlatformAliases($type, $builder);
            }
        }

        $taggedPlatforms = $builder->findTaggedServiceIds('ai.platform');
        $platformsByName = [];
        foreach ($taggedPlatforms as $serviceId => $tags) {
            foreach ($tags as $tag) {
                $tagName = $tag['name'] ?? '';
                if ('' === $tagName) {
                    continue;
                }

                $argumentName = (new Target(str_replace('.', '_', $tagName)))->getParsedName();
                if (isset($platformsByName[$argumentName])) {
                    throw new InvalidArgumentException(\sprintf('The platforms "%s" and "%s" have conflicting names, platform names must be unique.', $platformsByName[$argumentName], $serviceId));
                }
                $platformsByName[$argumentName] = $serviceId;
                $builder->registerAliasForArgument($serviceId, PlatformInterface::class, str_replace('.', '_', $tagName));
            }
        }
        if (1 === \count($taggedPlatforms)) {
            $builder->setAlias(PlatformInterface::class, array_key_first($taggedPlatforms));
        }

        if ([] !== ($config['agent'] ?? [])) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-agent', Agent::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Agent configuration requires "symfony/ai-agent" package. Try running "composer require symfony/ai-agent".');
            }

            foreach ($config['agent'] as $agentName => $agent) {
                $this->processAgentConfig($agentName, $agent, $builder);
            }
            if (1 === \count($config['agent']) && isset($agentName)) {
                $builder->setAlias(AgentInterface::class, 'ai.agent.'.$agentName);
            }
        }

        if ([] !== ($config['multi_agent'] ?? [])) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-agent', Agent::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Multi-agent configuration requires "symfony/ai-agent" package. Try running "composer require symfony/ai-agent".');
            }

            foreach ($config['multi_agent'] as $multiAgentName => $multiAgent) {
                $this->processMultiAgentConfig($multiAgentName, $multiAgent, $builder);
            }
        }

        if ([] !== ($config['store'] ?? [])) {
            $storeConfigured = \count($config['store']) !== \count($config['store'], \COUNT_RECURSIVE);
            if ($storeConfigured && !ContainerBuilder::willBeAvailable('symfony/ai-store', StoreInterface::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Store configuration requires "symfony/ai-store" package. Try running "composer require symfony/ai-store".');
            }

            foreach ($config['store'] as $type => $store) {
                $this->processStoreConfig($type, $store, $builder);
            }
        }

        $stores = array_keys($builder->findTaggedServiceIds('ai.store'));

        if (1 === \count($stores)) {
            $builder->setAlias(StoreInterface::class, reset($stores));
        }

        if ([] === $stores) {
            $builder->removeDefinition('ai.command.setup_store');
            $builder->removeDefinition('ai.command.drop_store');
            $builder->removeDefinition('ai.command.clear_store');
        }

        if ([] !== ($config['message_store'] ?? [])) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-agent', Agent::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Message store configuration requires "symfony/ai-agent" package. Try running "composer require symfony/ai-agent".');
            }

            foreach ($config['message_store'] as $type => $store) {
                $this->processMessageStoreConfig($type, $store, $builder);
            }
        }

        $messageStores = array_keys($builder->findTaggedServiceIds('ai.message_store'));

        if (1 === \count($messageStores)) {
            $builder->setAlias(MessageStoreInterface::class, reset($messageStores));
        }

        if ([] === $messageStores) {
            $builder->removeDefinition('ai.command.setup_message_store');
            $builder->removeDefinition('ai.command.drop_message_store');
        }

        if ([] !== ($config['vectorizer'] ?? [])) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-store', StoreInterface::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Vectorizer configuration requires "symfony/ai-store" package. Try running "composer require symfony/ai-store".');
            }

            foreach ($config['vectorizer'] as $vectorizerName => $vectorizer) {
                $this->processVectorizerConfig($vectorizerName, $vectorizer, $builder);
            }
        }

        if ([] !== ($config['indexer'] ?? [])) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-store', StoreInterface::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Indexer configuration requires "symfony/ai-store" package. Try running "composer require symfony/ai-store".');
            }

            foreach ($config['indexer'] as $indexerName => $indexer) {
                $this->processIndexerConfig($indexerName, $indexer, $builder);
            }
        }

        // stores register indexers as well, e.g. the Doctrine store
        $indexerIds = array_keys($builder->findTaggedServiceIds('ai.indexer'));
        if (1 === \count($indexerIds)) {
            $builder->setAlias(IndexerInterface::class, $indexerIds[0]);
        }

        if ([] !== ($config['retriever'] ?? [])) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-store', StoreInterface::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Retriever configuration requires "symfony/ai-store" package. Try running "composer require symfony/ai-store".');
            }

            foreach ($config['retriever'] as $retrieverName => $retriever) {
                $this->processRetrieverConfig($retrieverName, $retriever, $builder);
            }
            if (1 === \count($config['retriever']) && isset($retrieverName)) {
                $builder->setAlias(RetrieverInterface::class, 'ai.retriever.'.$retrieverName);
            }
        }

        if (ContainerBuilder::willBeAvailable('symfony/ai-agent', Agent::class, ['symfony/ai-bundle'])) {
            $builder->registerAttributeForAutoconfiguration(AsTool::class, static function (ChildDefinition $definition, AsTool $attribute, \ReflectionClass|\ReflectionMethod $reflector): void {
                if ($reflector instanceof \ReflectionMethod && '__invoke' !== $attribute->method && $reflector->getName() !== $attribute->method) {
                    throw new InvalidArgumentException(\sprintf('The #[AsTool] attribute on "%s::%s()" configures the method "%s", leave the method out when the attribute is placed on a method.', $reflector->class, $reflector->getName(), $attribute->method));
                }

                $definition->addTag('ai.tool', [
                    'name' => $attribute->name,
                    'description' => $attribute->description,
                    'method' => $reflector instanceof \ReflectionMethod ? $reflector->getName() : $attribute->method,
                ]);
            });

            $builder->registerAttributeForAutoconfiguration(AsInputProcessor::class, static function (ChildDefinition $definition, AsInputProcessor $attribute): void {
                $definition->addTag('ai.agent.input_processor', [
                    'agent' => $attribute->agent,
                    'priority' => $attribute->priority,
                ]);
            });

            $builder->registerAttributeForAutoconfiguration(AsOutputProcessor::class, static function (ChildDefinition $definition, AsOutputProcessor $attribute): void {
                $definition->addTag('ai.agent.output_processor', [
                    'agent' => $attribute->agent,
                    'priority' => $attribute->priority,
                ]);
            });

            $builder->registerForAutoconfiguration(InputProcessorInterface::class)
                ->addTag('ai.agent.input_processor', ['tagged_by' => 'interface']);
            $builder->registerForAutoconfiguration(OutputProcessorInterface::class)
                ->addTag('ai.agent.output_processor', ['tagged_by' => 'interface']);
        }

        $builder->registerForAutoconfiguration(ModelClientInterface::class)
            ->addTag('ai.platform.model_client');
        $builder->registerForAutoconfiguration(ResultConverterInterface::class)
            ->addTag('ai.platform.result_converter');
        $builder->registerForAutoconfiguration(SchemaProviderInterface::class)
            ->addTag('ai.platform.json_schema.provider');

        if (!ContainerBuilder::willBeAvailable('symfony/security-core', AuthorizationCheckerInterface::class, ['symfony/ai-bundle'])) {
            $builder->registerAttributeForAutoconfiguration(
                IsGrantedTool::class,
                static fn (ChildDefinition $definition, IsGrantedTool $attribute, \ReflectionClass|\ReflectionMethod $reflector) => throw new InvalidArgumentException('Using #[IsGrantedTool] attribute requires additional dependencies. Try running "composer install symfony/security-core".'),
            );
        }

        if (!ContainerBuilder::willBeAvailable('symfony/validator', ValidatorInterface::class, ['symfony/ai-bundle'])) {
            $builder->removeDefinition('ai.tool.validate_tool_call_arguments_listener');
            $builder->removeDefinition('ai.platform.structured_output.validator_subscriber');
            $builder->removeDefinition('ai.platform.structured_output.violation_formatter');
            $builder->removeAlias(ViolationFormatterInterface::class);
        }

        if (false === $builder->getParameter('kernel.debug')) {
            $builder->removeDefinition('ai.data_collector');
            $builder->removeDefinition('ai.traceable_toolbox');
        }

        // Remove service definitions for optional packages that are not installed
        if (!ContainerBuilder::willBeAvailable('symfony/ai-agent', Agent::class, ['symfony/ai-bundle'])) {
            $builder->removeDefinition('ai.command.chat');
            $builder->removeDefinition('ai.toolbox.abstract');
            $builder->removeDefinition('ai.tool_factory');
            $builder->removeDefinition('ai.tool_result_converter');
            $builder->removeDefinition('ai.tool_call_argument_resolver');
            $builder->removeDefinition('ai.tool.agent_processor.abstract');
            $builder->removeDefinition('ai.tool.validate_tool_call_arguments_listener');
            $builder->removeDefinition('ai.security.is_granted_attribute_listener');
            $builder->removeDefinition('ai.agent.source_collection_normalizer');
            $builder->removeDefinition('ai.agent.model_override_input_processor');
        }

        if (!ContainerBuilder::willBeAvailable('symfony/ai-store', StoreInterface::class, ['symfony/ai-bundle'])) {
            $builder->removeDefinition('ai.command.setup_store');
            $builder->removeDefinition('ai.command.drop_store');
            $builder->removeDefinition('ai.command.clear_store');
            $builder->removeDefinition('ai.command.index');
            $builder->removeDefinition('ai.command.retrieve');
        }

        if (ContainerBuilder::willBeAvailable('mcp/sdk', McpSchema::class, ['symfony/ai-bundle'])) {
            $builder->getDefinition('ai.platform.json_schema.enricher.schema_attribute')->clearTag('ai.platform.json_schema.enricher');
        } else {
            $builder->removeDefinition('ai.platform.json_schema.enricher.mcp_schema');
        }

        if (!ContainerBuilder::willBeAvailable('symfony/validator', ValidatorInterface::class, ['symfony/ai-bundle'])) {
            $builder->removeDefinition('ai.platform.json_schema.enricher.validator');
        }
    }

    private function registerDefaultPlatformAliases(string $type, ContainerBuilder $container): void
    {
        $platformId = 'ai.platform.'.$type.'.default';
        $container->setAlias('ai.platform.'.$type, $platformId);
        $container->getDefinition($platformId)->addTag('ai.platform', ['name' => $type]);

        $jobClientId = 'ai.platform.job_client.'.$type.'.default';
        if (!$container->hasDefinition($jobClientId)) {
            return;
        }

        $container->setAlias('ai.platform.job_client.'.$type, $jobClientId);
        $container->getDefinition($jobClientId)->addTag('ai.platform.job_client', ['key' => $type]);
        $container->registerAliasForArgument($jobClientId, JobClientInterface::class, $type);
    }

    /**
     * Creates the provider of a configured platform, to use it in a platform of several providers.
     */
    private function createProviderDefinition(string $id, string $platformId, ContainerBuilder $container): Definition
    {
        $factory = $container->has($id) ? $container->findDefinition($id)->getFactory() : null;

        if (!\is_array($factory) || !\is_string($factory[0]) || 'createPlatform' !== $factory[1]) {
            throw new InvalidArgumentException(\sprintf('The platform "%s" can only fail over between platforms of a single provider configured under "ai.platform", "%s" given.', $platformId, $id));
        }

        $platformArguments = [];
        foreach ((new \ReflectionMethod($factory[0], 'createPlatform'))->getParameters() as $parameter) {
            $platformArguments[$parameter->getName()] = $parameter->getPosition();
        }

        // Matched by name, as the order of the arguments differs between the factory methods
        $arguments = [];
        foreach ((new \ReflectionMethod($factory[0], 'createProvider'))->getParameters() as $parameter) {
            $position = $platformArguments[$parameter->getName()];
            if (\array_key_exists($position, $container->findDefinition($id)->getArguments())) {
                $arguments[$parameter->getPosition()] = $container->findDefinition($id)->getArgument($position);
            }
        }

        return (new Definition(ProviderInterface::class))
            ->setFactory([$factory[0], 'createProvider'])
            ->setArguments($arguments);
    }

    /**
     * @param array<string, mixed> $platform
     */
    private function processPlatformConfig(string $type, string $name, array $platform, ContainerBuilder $container): void
    {
        $platformName = $type.'.'.$name;
        $platformId = 'ai.platform.'.$platformName;
        $providerName = 'default' === $name ? $type : $platformName;

        if ('albert' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-albert-platform', AlbertFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Albert platform configuration requires "symfony/ai-albert-platform" package. Try running "composer require symfony/ai-albert-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(AlbertFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    $platform['base_url'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.albert')),
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('amazeeai' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-amazee-ai-platform', AmazeeAiFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('amazee.ai platform configuration requires "symfony/ai-amazee-ai-platform" package. Try running "composer require symfony/ai-amazee-ai-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(AmazeeAiFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['base_url'],
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], $this->createApiModelCatalog(AmazeeAiFactory::class, [
                        $platform['base_url'],
                        $platform['api_key'],
                        new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    ])),
                    null,
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('anthropic' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-anthropic-platform', AnthropicFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Anthropic platform configuration requires "symfony/ai-anthropic-platform" package. Try running "composer require symfony/ai-anthropic-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(AnthropicFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.anthropic')),
                    new Reference('ai.platform.contract.anthropic'),
                    new Reference('event_dispatcher'),
                    $platform['cache_retention'],
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('azure' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-azure-platform', AzureOpenAiFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Azure platform configuration requires "symfony/ai-azure-platform" package. Try running "composer require symfony/ai-azure-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(AzureOpenAiFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['base_url'],
                    $platform['deployment'],
                    $platform['api_version'],
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.azure.openai')),
                    new Reference('ai.platform.contract.openai'),
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('bedrock' === $type) {
            $isInvokeModel = 'invoke_model' === $platform['api'];
            $factory = $isInvokeModel ? BedrockFactory::class : BedrockMantleFactory::class;

            if (!ContainerBuilder::willBeAvailable('symfony/ai-bedrock-platform', $factory, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Bedrock platform configuration requires "symfony/ai-bedrock-platform" package. Try running "composer require symfony/ai-bedrock-platform".');
            }

            if ($isInvokeModel) {
                $arguments = [
                    $platform['bedrock_runtime_client'] ? new Reference($platform['bedrock_runtime_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE) : null,
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.bedrock')),
                    null,
                    new Reference('event_dispatcher'),
                    $providerName,
                ];
            } else {
                $arguments = [
                    $platform['api_key'] ?? null,
                    $platform['region'] ?? 'us-west-2',
                    $platform['api'],
                    isset($platform['credential_provider']) ? new Reference($platform['credential_provider']) : null,
                    new Reference($platform['http_client'] ?? 'http_client', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.bedrock.'.$platform['api'])),
                    null, // $contract
                    new Reference('event_dispatcher'),
                    $platform['cache_retention'] ?? null,
                    $platform['workspace'] ?? null,
                    $platform['path'] ?? null,
                    $providerName,
                ];
            }

            $definition = (new Definition(Platform::class))
                ->setFactory($factory.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments($arguments)
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if (ContainerBuilder::willBeAvailable('symfony/ai-cache-platform', CachePlatform::class, ['symfony/ai-bundle'])) {
            $container->register('ai.platform.cache.result_normalizer', ResultNormalizer::class)
                ->setArguments([
                    new Reference('serializer.normalizer.object'),
                ])
                ->addTag('serializer.normalizer');
        }

        if ('cache' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-cache-platform', CachePlatform::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('CachePlatform platform configuration requires "symfony/ai-cache-platform" package. Try running "composer require symfony/ai-cache-platform".');
            }

            $definition = (new Definition(CachePlatform::class))
                ->setLazy(true)
                ->setArguments([
                    new Reference($platform['platform']),
                    new Reference(ClockInterface::class),
                    new Reference($platform['service'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    new Reference('serializer'),
                    $platform['cache_key'] ?? $name,
                    $platform['ttl'] ?? null,
                ])
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('cartesia' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-cartesia-platform', CartesiaFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Cartesia platform configuration requires "symfony/ai-cartesia-platform" package. Try running "composer require symfony/ai-cartesia-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(CartesiaFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    $platform['version'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.cartesia')),
                    null,
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->addTag('ai.platform.speech', ['name' => $platformName])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('decart' === $type) {
            $definition = (new Definition(Platform::class))
                ->setFactory(DecartFactory::class.'::createPlatform')
                ->setLazy(true)
                ->setArguments([
                    $platform['api_key'],
                    $platform['host'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.decart')),
                    null,
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('elevenlabs' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-eleven-labs-platform', ElevenLabsFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('ElevenLabs platform configuration requires "symfony/ai-eleven-labs-platform" package. Try running "composer require symfony/ai-eleven-labs-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(ElevenLabsFactory::class.'::createPlatform')
                ->setLazy(true)
                ->setArguments([
                    $platform['endpoint'],
                    $platform['api_key'] ?? null,
                    new Reference($platform['http_client']),
                    new Reference('ai.platform.contract.'.$type),
                    new Reference('event_dispatcher'),
                    $providerName,
                    null,
                    $this->createModelCatalog($platformId, $platform['model_catalog'], $this->createApiModelCatalog(ElevenLabsFactory::class, [
                        $platform['endpoint'],
                        $platform['api_key'] ?? null,
                        new Reference($platform['http_client']),
                    ])),
                ])
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->addTag('ai.platform.speech', ['name' => $platformName])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('failover' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-failover-platform', FailoverModelRouter::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Failover platform configuration requires "symfony/ai-failover-platform" package. Try running "composer require symfony/ai-failover-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setLazy(true)
                ->setArguments([
                    \array_map(fn (string $id): Definition => $this->createProviderDefinition($id, $platformId, $container), $platform['platforms']),
                    (new Definition(FailoverModelRouter::class))->setArguments([
                        $platform['models'],
                        null !== $platform['rate_limiter'] ? new Reference($platform['rate_limiter']) : null,
                        new Reference(LoggerInterface::class),
                    ]),
                    new Reference('event_dispatcher'),
                ])
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->addTag('ai.platform', ['name' => $name]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('gemini' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-gemini-platform', GeminiFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Gemini platform configuration requires "symfony/ai-gemini-platform" package. Try running "composer require symfony/ai-gemini-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(GeminiFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.gemini'), $this->createApiModelCatalog(GeminiFactory::class, [
                        $platform['api_key'],
                        new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    ])),
                    new Reference('ai.platform.contract.gemini'),
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            $jobClientId = 'ai.platform.job_client.'.$platformName;
            $container->setDefinition($jobClientId, (new Definition(GeminiJobClient::class))
                ->setFactory(GeminiFactory::class.'::createJobClient')
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                ])
                ->addTag('ai.platform.job_client', ['key' => $platformName]));
            $container->registerAliasForArgument($jobClientId, JobClientInterface::class, str_replace('.', '_', $platformName));

            return;
        }

        if ('generic' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-generic-platform', GenericFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Generic platform configuration requires "symfony/ai-generic-platform" package. Try running "composer require symfony/ai-generic-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(GenericFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['base_url'],
                    $platform['api_key'] ?? null,
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.generic')),
                    null, // $contract
                    new Reference('event_dispatcher'),
                    $platform['supports_completions'],
                    $platform['supports_embeddings'],
                    $platform['completions_path'],
                    $platform['embeddings_path'],
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('higgsfield' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-higgsfield-platform', HiggsfieldFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Higgsfield platform configuration requires "symfony/ai-higgsfield-platform" package. Try running "composer require symfony/ai-higgsfield-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(HiggsfieldFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    $platform['api_secret'],
                    $platform['base_url'] ?? null,
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], $this->createApiModelCatalog(HiggsfieldFactory::class, [
                        $platform['api_key'],
                        $platform['api_secret'],
                        $platform['base_url'] ?? null,
                        new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    ])),
                    new Reference('ai.platform.contract.higgsfield'),
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            $jobClientId = 'ai.platform.job_client.'.$platformName;
            $container->setDefinition($jobClientId, (new Definition(HiggsfieldJobClient::class))
                ->setFactory(HiggsfieldFactory::class.'::createJobClient')
                ->setArguments([
                    $platform['api_key'],
                    $platform['api_secret'],
                    $platform['base_url'] ?? null,
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                ])
                ->addTag('ai.platform.job_client', ['key' => $platformName]));
            $container->registerAliasForArgument($jobClientId, JobClientInterface::class, str_replace('.', '_', $platformName));

            return;
        }

        if ('huggingface' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-hugging-face-platform', HuggingFaceFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('HuggingFace platform configuration requires "symfony/ai-hugging-face-platform" package. Try running "composer require symfony/ai-hugging-face-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(HuggingFaceFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    $platform['provider'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.huggingface'), $this->createApiModelCatalog(HuggingFaceFactory::class, [
                        $platform['api_key'],
                        $platform['provider'],
                        new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    ])),
                    new Reference('ai.platform.contract.huggingface'),
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('venice' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-venice-platform', VeniceFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Venice platform configuration requires "symfony/ai-venice-platform" package. Try running "composer require symfony/ai-venice-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(VeniceFactory::class.'::createPlatform')
                ->setLazy(true)
                ->setArguments([
                    $platform['api_key'],
                    $platform['endpoint'],
                    new Reference($platform['http_client']),
                    new Reference('ai.platform.contract.'.$type),
                    new Reference('event_dispatcher'),
                    $providerName,
                    null,
                    $this->createModelCatalog($platformId, $platform['model_catalog'], $this->createApiModelCatalog(VeniceFactory::class, [
                        $platform['api_key'],
                        $platform['endpoint'],
                        new Reference($platform['http_client']),
                    ])),
                ])
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            $jobClientId = 'ai.platform.job_client.'.$platformName;
            $container->setDefinition($jobClientId, (new Definition(VeniceJobClient::class))
                ->setFactory(VeniceFactory::class.'::createJobClient')
                ->setArguments([
                    $platform['api_key'],
                    $platform['endpoint'],
                    new Reference($platform['http_client']),
                ])
                ->addTag('ai.platform.job_client', ['key' => $platformName]));
            $container->registerAliasForArgument($jobClientId, JobClientInterface::class, str_replace('.', '_', $platformName));

            return;
        }

        if ('vertexai' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-vertex-ai-platform', VertexAiFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('VertexAI platform configuration requires "symfony/ai-vertex-ai-platform" package. Try running "composer require symfony/ai-vertex-ai-platform".');
            }

            $isProjectScoped = isset($platform['location'], $platform['project_id']);

            if ($isProjectScoped) {
                if (!class_exists(ApplicationDefaultCredentials::class)) {
                    throw new RuntimeException('For using the project-scoped Vertex AI endpoint, google/auth package is required. Try running "composer require google/auth".');
                }

                $credentials = (new Definition(FetchAuthTokenInterface::class))
                    ->setFactory([ApplicationDefaultCredentials::class, 'getCredentials'])
                    ->setArguments([
                        'https://www.googleapis.com/auth/cloud-platform',
                    ])
                ;

                $credentialsObject = new Definition(\ArrayObject::class, [(new Definition('array'))->setFactory([$credentials, 'fetchAuthToken'])]);

                $httpClient = (new Definition(HttpClientInterface::class))
                    ->setFactory([new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE), 'withOptions'])
                    ->setArgument(0, [
                        'auth_bearer' => (new Definition('string', ['access_token']))->setFactory([$credentialsObject, 'offsetGet']),
                    ])
                ;
            } else {
                $httpClient = new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE);
            }

            $definition = (new Definition(Platform::class))
                ->setFactory([VertexAiFactory::class, 'createPlatform'])
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['location'] ?? null,
                    $platform['project_id'] ?? null,
                    $platform['api_key'] ?? null,
                    $httpClient,
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.vertexai.gemini')),
                    new Reference('ai.platform.contract.vertexai.gemini'),
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('openai' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-open-ai-platform', OpenAiFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('OpenAI platform configuration requires "symfony/ai-open-ai-platform" package. Try running "composer require symfony/ai-open-ai-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(OpenAiFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.openai')),
                    new Reference('ai.platform.contract.openai'),
                    $platform['region'] ?? null,
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            $jobClientId = 'ai.platform.job_client.'.$platformName;
            $container->setDefinition($jobClientId, (new Definition(OpenAiJobClient::class))
                ->setFactory(OpenAiFactory::class.'::createJobClient')
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $platform['region'] ?? null,
                ])
                ->addTag('ai.platform.job_client', ['key' => $platformName]));
            $container->registerAliasForArgument($jobClientId, JobClientInterface::class, str_replace('.', '_', $platformName));

            return;
        }

        if ('openresponses' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-open-responses-platform', OpenResponsesFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('OpenResponses platform configuration requires "symfony/ai-open-responses-platform" package. Try running "composer require symfony/ai-open-responses-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(OpenResponsesFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['base_url'],
                    $platform['api_key'] ?? null,
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.openresponses')),
                    null, // $contract
                    new Reference('event_dispatcher'),
                    $platform['responses_path'],
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('openrouter' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-open-router-platform', OpenRouterFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('OpenRouter platform configuration requires "symfony/ai-open-router-platform" package. Try running "composer require symfony/ai-open-router-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(OpenRouterFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.openrouter'), $this->createApiModelCatalog(OpenRouterFactory::class, [
                        new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    ])),
                    null,
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('edenai' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-eden-ai-platform', EdenAiFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Eden AI platform configuration requires "symfony/ai-eden-ai-platform" package. Try running "composer require symfony/ai-eden-ai-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(EdenAiFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.edenai'), $this->createApiModelCatalog(EdenAiFactory::class, [
                        new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    ])),
                    null,
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            $jobClientId = 'ai.platform.job_client.'.$platformName;
            $container->setDefinition($jobClientId, (new Definition(EdenAiJobClient::class))
                ->setFactory(EdenAiFactory::class.'::createJobClient')
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    'https://api.edenai.run',
                    $providerName,
                ])
                ->addTag('ai.platform.job_client', ['key' => $platformName]));
            $container->registerAliasForArgument($jobClientId, JobClientInterface::class, str_replace('.', '_', $platformName));

            return;
        }

        if ('mistral' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-mistral-platform', MistralFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Mistral platform configuration requires "symfony/ai-mistral-platform" package. Try running "composer require symfony/ai-mistral-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(MistralFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.mistral')),
                    null,
                    new Reference('event_dispatcher'),
                    $providerName,
                    null,
                    $platform['base_url'],
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            $jobClientId = 'ai.platform.job_client.'.$platformName;
            $container->setDefinition($jobClientId, (new Definition(MistralJobClient::class))
                ->setFactory(MistralFactory::class.'::createJobClient')
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $platform['base_url'],
                ])
                ->addTag('ai.platform.job_client', ['key' => $platformName]));
            $container->registerAliasForArgument($jobClientId, JobClientInterface::class, str_replace('.', '_', $platformName));

            return;
        }

        if ('lmstudio' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-lm-studio-platform', LmStudioFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('LmStudio platform configuration requires "symfony/ai-lm-studio-platform" package. Try running "composer require symfony/ai-lm-studio-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(LmStudioFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['host_url'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.lmstudio')),
                    null,
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('mock' === $type) {
            $container->register($platformId, Platform::class)
                ->setFactory(MockPlatformFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    new Reference($platform['responses']),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Definition(FallbackModelCatalog::class)),
                    null,
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            return;
        }

        if ('ollama' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-ollama-platform', OllamaFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Ollama platform configuration requires "symfony/ai-ollama-platform" package. Try running "composer require symfony/ai-ollama-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(OllamaFactory::class.'::createPlatform')
                ->setLazy(true)
                ->setArguments([
                    $platform['endpoint'] ?? null,
                    $platform['api_key'] ?? null,
                    new Reference($platform['http_client']),
                    new Reference('ai.platform.contract.ollama'),
                    new Reference('event_dispatcher'),
                    $providerName,
                    null,
                    $this->createModelCatalog($platformId, $platform['model_catalog'], $this->createApiModelCatalog(OllamaFactory::class, [
                        $platform['endpoint'] ?? null,
                        $platform['api_key'] ?? null,
                        new Reference($platform['http_client']),
                    ])),
                    $platform['num_ctx'] ?? null,
                ])
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('minimax' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-mini-max-platform', MiniMaxFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('MiniMax platform configuration requires "symfony/ai-mini-max-platform" package. Try running "composer require symfony/ai-mini-max-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(MiniMaxFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $platform['endpoint'],
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.minimax')),
                    new Reference('ai.platform.contract.minimax'),
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            $jobClientId = 'ai.platform.job_client.'.$platformName;
            $container->setDefinition($jobClientId, (new Definition(MiniMaxJobClient::class))
                ->setFactory(MiniMaxFactory::class.'::createJobClient')
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $platform['endpoint'],
                ])
                ->addTag('ai.platform.job_client', ['key' => $platformName]));
            $container->registerAliasForArgument($jobClientId, JobClientInterface::class, str_replace('.', '_', $platformName));

            return;
        }

        if ('cerebras' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-cerebras-platform', CerebrasFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Cerebras platform configuration requires "symfony/ai-cerebras-platform" package. Try running "composer require symfony/ai-cerebras-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(CerebrasFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.cerebras')),
                    null,
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('cohere' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-cohere-platform', CohereFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Cohere platform configuration requires "symfony/ai-cohere-platform" package. Try running "composer require symfony/ai-cohere-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(CohereFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.cohere')),
                    null,
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('deepgram' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-deepgram-platform', DeepgramFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Deepgram platform configuration requires "symfony/ai-deepgram-platform" package. Try running "composer require symfony/ai-deepgram-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(DeepgramFactory::class.'::createPlatform')
                ->setLazy(true)
                ->setArguments([
                    $platform['endpoint'],
                    $platform['api_key'] ?? null,
                    new Reference($platform['http_client']),
                    new Reference('ai.platform.contract.deepgram'),
                    new Reference('event_dispatcher'),
                    $providerName,
                    null,
                    $this->createModelCatalog($platformId, $platform['model_catalog'], $this->createApiModelCatalog(DeepgramFactory::class, [
                        $platform['endpoint'],
                        $platform['api_key'] ?? null,
                        new Reference($platform['http_client']),
                    ])),
                ])
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->addTag('ai.platform.speech', ['name' => $platformName])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('deepseek' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-deep-seek-platform', DeepSeekFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('DeepSeek platform configuration requires "symfony/ai-deep-seek-platform" package. Try running "composer require symfony/ai-deep-seek-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(DeepSeekFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.deepseek')),
                    null,
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('fireworks' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-fireworks-platform', FireworksFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Fireworks platform configuration requires "symfony/ai-fireworks-platform" package. Try running "composer require symfony/ai-fireworks-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(FireworksFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    null, // $contract, defaults to Contract::create() inside the factory
                    new Reference('event_dispatcher'),
                    $providerName,
                    null,
                    $this->createModelCatalog($platformId, $platform['model_catalog'], $this->createApiModelCatalog(FireworksFactory::class, [
                        $platform['api_key'],
                        new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    ])),
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('typesafe' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-type-safe-platform', TypeSafeFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('TypeSafe platform configuration requires "symfony/ai-type-safe-platform" package. Try running "composer require symfony/ai-type-safe-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(TypeSafeFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.typesafe')),
                    null,
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('voyage' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-voyage-platform', VoyageFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Voyage platform configuration requires "symfony/ai-voyage-platform" package. Try running "composer require symfony/ai-voyage-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(VoyageFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.voyage')),
                    null,
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('perplexity' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-perplexity-platform', PerplexityFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Perplexity platform configuration requires "symfony/ai-perplexity-platform" package. Try running "composer require symfony/ai-perplexity-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(PerplexityFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.perplexity')),
                    new Reference('ai.platform.contract.perplexity'),
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('dockermodelrunner' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-docker-model-runner-platform', DockerModelRunnerFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Docker Model Runner platform configuration requires "symfony/ai-docker-model-runner-platform" package. Try running "composer require symfony/ai-docker-model-runner-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(DockerModelRunnerFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['host_url'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.dockermodelrunner')),
                    null,
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('scaleway' === $type && isset($platform['api_key'])) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-scaleway-platform', ScalewayFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Scaleway platform configuration requires "symfony/ai-scaleway-platform" package. Try running "composer require symfony/ai-scaleway-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(ScalewayFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.scaleway')),
                    null,
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('together' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-together-platform', TogetherFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Together platform configuration requires "symfony/ai-together-platform" package. Try running "composer require symfony/ai-together-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(TogetherFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['endpoint'] ?? null,
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    new Reference('ai.platform.contract.together'),
                    new Reference('event_dispatcher'),
                    $providerName,
                    null,
                    $this->createModelCatalog($platformId, $platform['model_catalog'], $this->createApiModelCatalog(TogetherFactory::class, [
                        $platform['endpoint'] ?? null,
                        $platform['api_key'],
                        new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    ])),
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('transformersphp' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-transformers-php-platform', TransformersPhpFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('TransformersPhp platform configuration requires "symfony/ai-transformers-php-platform" package. Try running "composer require symfony/ai-transformers-php-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(TransformersPhpFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.transformersphp')),
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        if ('ovh' === $type && isset($platform['api_key'])) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-ovh-platform', OvhFactory::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('OVH platform configuration requires "symfony/ai-ovh-platform" package. Try running "composer require symfony/ai-ovh-platform".');
            }

            $definition = (new Definition(Platform::class))
                ->setFactory(OvhFactory::class.'::createPlatform')
                ->setLazy(true)
                ->addTag('proxy', ['interface' => PlatformInterface::class])
                ->setArguments([
                    $platform['api_key'],
                    new Reference($platform['http_client'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    $this->createModelCatalog($platformId, $platform['model_catalog'], new Reference('ai.platform.model_catalog.ovh')),
                    null,
                    new Reference('event_dispatcher'),
                    $providerName,
                ])
                ->addTag('ai.platform', ['name' => $platformName]);

            $container->setDefinition($platformId, $definition);

            return;
        }

        throw new InvalidArgumentException(\sprintf('Platform "%s" is not supported for configuration via bundle at this point.', $type));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function processAgentConfig(string $name, array $config, ContainerBuilder $container): void
    {
        // AGENT
        $agentId = 'ai.agent.'.$name;
        $agentDefinition = (new Definition(Agent::class))
            ->addTag('ai.agent', ['name' => $name])
            ->setArguments([
                ...$this->createModelArguments($config['platform'], $config['model'], $container, $agentId),
                [], // placeholder until ProcessorCompilerPass process.
                [], // placeholder until ProcessorCompilerPass process.
                $name,
                null,
                null,
                $config['max_tool_calls'],
                false,
                null,
                new Definition(ToolResultConverter::class),
                null,
            ]);

        // TOOLBOX
        if ($config['tools']['enabled']) {
            // Setup toolbox for agent
            $memoryFactoryDefinition = new Definition(MemoryToolFactory::class, [
                new Reference('ai.toolbox.json_schema_factory'),
            ]);
            $container->setDefinition('ai.toolbox.'.$name.'.memory_factory', $memoryFactoryDefinition);

            $chainFactoryDefinition = new Definition(ChainFactory::class, [
                [new Reference('ai.toolbox.'.$name.'.memory_factory'), new Reference('ai.tool_factory')],
            ]);
            $container->setDefinition('ai.toolbox.'.$name.'.chain_factory', $chainFactoryDefinition);

            // An MCP server is a toolbox of its own, not a tool, so it sits next to the local one.
            $mcpServers = [];
            $services = [];
            foreach ($config['tools']['services'] as $tool) {
                if (isset($tool['mcp_server'])) {
                    $mcpServers[] = $tool;
                } else {
                    $services[] = $tool;
                }
            }

            $toolboxDefinition = (new ChildDefinition('ai.toolbox.abstract'))
                ->replaceArgument(1, new Reference('ai.toolbox.'.$name.'.chain_factory'));

            if ([] === $mcpServers) {
                // "ai.profiler_toolbox" is what the profiler builds its tool table from.
                $toolboxDefinition->addTag('ai.toolbox', ['name' => $name])
                    ->addTag('ai.profiler_toolbox');
                $container->setDefinition('ai.toolbox.'.$name, $toolboxDefinition);
            } else {
                $toolboxDefinition->addTag('ai.profiler_toolbox');
                $container->setDefinition('ai.toolbox.'.$name.'.local', $toolboxDefinition);

                $toolboxes = [new Reference('ai.toolbox.'.$name.'.local')];
                foreach ($this->registerMcpServers($name, $mcpServers, $container) as $reference) {
                    $toolboxes[] = $reference;
                }

                // Not the chain: asking it for its tools would connect to every server behind it.
                $container->setDefinition('ai.toolbox.'.$name, new Definition(ChainToolbox::class, [new IteratorArgument($toolboxes)]))
                    ->addTag('ai.toolbox', ['name' => $name]);
            }

            if ($config['fault_tolerant_toolbox']) {
                $container->setDefinition('ai.fault_tolerant_toolbox.'.$name, new Definition(FaultTolerantToolbox::class))
                    ->setArguments([new Reference('.inner')])
                    ->setDecoratedService('ai.toolbox.'.$name, null, -1024);
            }

            $agentDefinition
                ->replaceArgument(5, new Reference('ai.toolbox.'.$name))
                ->replaceArgument(8, $config['include_sources'])
                ->replaceArgument(9, new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE))
                ->replaceArgument(10, new Reference('ai.tool_result_converter'));

            // Define specific list of tools if are explicitly defined
            if ([] !== $services) {
                $tools = [];
                foreach ($services as $tool) {
                    if (isset($tool['agent'])) {
                        $tool['name'] ??= $tool['agent'];
                        $tool['service'] = \sprintf('ai.agent.%s', $tool['agent']);
                    }
                    $reference = new Reference($tool['service']);
                    // We use the memory factory in case method, description and name are set
                    if (isset($tool['name'], $tool['description'])) {
                        if (isset($tool['agent'])) {
                            $subagentDefinition = new Definition(Subagent::class, [$reference]);
                            $container->setDefinition('ai.toolbox.'.$name.'.subagent.'.$tool['name'], $subagentDefinition);
                            $reference = new Reference('ai.toolbox.'.$name.'.subagent.'.$tool['name']);
                        }
                        $arguments = [$reference, $tool['name'], $tool['description'], $tool['method'] ?? '__invoke'];
                        if (null !== $tool['effects']) {
                            array_push($arguments, [], \array_map($this->createToolEffect(...), $tool['effects']));
                        }
                        $memoryFactoryDefinition->addMethodCall('addTool', $arguments);
                    }
                    $tools[] = $reference;
                }

                $toolboxDefinition->replaceArgument(0, $tools);
            } elseif ([] !== $mcpServers) {
                // A list naming only MCP servers is still an explicit list: no tagged tool joins them.
                $toolboxDefinition->replaceArgument(0, []);
            }

            if ($config['require_approval']['enabled']) {
                $policy = isset($config['require_approval']['service'])
                    ? new Reference($config['require_approval']['service'])
                    : new Definition(ApprovalPolicy::class, [
                        \array_map($this->createToolEffect(...), $config['require_approval']['effects']),
                        $config['require_approval']['tools'],
                        $config['require_approval']['except'],
                    ]);

                $container->setDefinition('ai.agent.'.$name.'.suspend_tool_calls_listener', new Definition(SuspendToolCallsListener::class))
                    ->setArguments([$policy, $name, new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE)])
                    ->addTag('kernel.event_listener', ['event' => ToolCallRequested::class]);
            }

            // Wire a non-default tool executor when an execution strategy is configured.
            $executionStrategy = $config['tools']['execution_strategy'];
            if (null !== $executionStrategy && 'sequential' !== $executionStrategy) {
                if ('amp' === $executionStrategy && !ContainerBuilder::willBeAvailable('amphp/amp', Future::class, ['symfony/ai-bundle'])) {
                    throw new RuntimeException('The "amp" tool execution strategy requires "amphp/amp" package. Try running "composer require amphp/amp:^3".');
                }

                $executorClass = match ($executionStrategy) {
                    'fiber' => FiberToolExecutor::class,
                    'amp' => AmpToolExecutor::class,
                    default => null,
                };
                if (null !== $executorClass) {
                    $executorDefinition = new Definition($executorClass);
                    $container->setDefinition('ai.tool_executor.'.$name, $executorDefinition);
                    $agentDefinition->replaceArgument(6, new Reference('ai.tool_executor.'.$name));
                } else {
                    $agentDefinition->replaceArgument(6, new Reference($executionStrategy));
                }
            }
        }

        if ($config['require_approval']['enabled'] && !$config['tools']['enabled']) {
            throw new InvalidArgumentException(\sprintf('The agent "%s" requires the approval of tool calls, but has no tools.', $name));
        }

        // SYSTEM PROMPT
        if (isset($config['prompt'])) {
            $includeTools = isset($config['prompt']['include_tools']) && $config['prompt']['include_tools'];

            if ($includeTools && !$config['tools']['enabled']) {
                throw new InvalidArgumentException(\sprintf('Agent "%s" has "prompt.include_tools" enabled, but no tools are configured. Enable tools with "tools: true" or configure an explicit list of tools.', $name));
            }

            // Create prompt from file if configured, otherwise use text
            if (isset($config['prompt']['file'])) {
                $filePath = $config['prompt']['file'];
                // Keep the file path as a container argument so the prompt is read when the service is created.
                $promptId = 'ai.agent.prompt.'.$name;
                $templateDefinition = (new Definition(Template::class))
                    ->setFactory([FilePromptTemplateFactory::class, 'create'])
                    ->setArguments([$filePath]);

                $container->setDefinition($promptId, $templateDefinition);
                $prompt = new Reference($promptId);
            } elseif (isset($config['prompt']['text'])) {
                $promptText = $config['prompt']['text'];

                if ($config['prompt']['enable_translation']) {
                    if (!class_exists(TranslatableMessage::class)) {
                        throw new RuntimeException('For using prompt translataion, symfony/translation package is required. Try running "composer require symfony/translation".');
                    }

                    $promptId = 'ai.agent.prompt.'.$name;
                    $translatableDefinition = (new Definition(TranslatableMessage::class))
                        ->setArguments([$promptText, [], $config['prompt']['translation_domain']]);

                    $container->setDefinition($promptId, $translatableDefinition);
                    $prompt = new Reference($promptId);
                } else {
                    $prompt = $promptText;
                }
            } else {
                $prompt = '';
            }

            $systemPromptInputProcessorDefinition = (new Definition(SystemPromptInputProcessor::class))
                ->setArguments([
                    $prompt,
                    $includeTools ? new Reference('ai.toolbox.'.$name) : null,
                    new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
                ])
                ->addTag('ai.agent.input_processor', ['agent' => $agentId, 'priority' => -30]);

            $container->setDefinition('ai.agent.'.$name.'.system_prompt_processor', $systemPromptInputProcessorDefinition);
        }

        // MEMORY PROVIDER
        if (isset($config['memory'])) {
            $memoryValue = $config['memory'];

            if (\is_array($memoryValue) && isset($memoryValue['service'])) {
                // Array configuration with service key - use the service directly
                $memoryProviderReference = new Reference($memoryValue['service']);
            } else {
                // String configuration - always create StaticMemoryProvider, which expects a list of facts
                $staticMemoryProviderDefinition = (new Definition(StaticMemoryProvider::class))
                    ->setArguments([[$memoryValue]]);

                $staticMemoryServiceId = 'ai.agent.'.$name.'.static_memory_provider';
                $container->setDefinition($staticMemoryServiceId, $staticMemoryProviderDefinition);
                $memoryProviderReference = new Reference($staticMemoryServiceId);
            }

            $memoryInputProcessorDefinition = (new Definition(MemoryInputProcessor::class))
                ->setArguments([[$memoryProviderReference]])
                ->addTag('ai.agent.input_processor', ['agent' => $agentId, 'priority' => -40]);

            $container->setDefinition('ai.agent.'.$name.'.memory_input_processor', $memoryInputProcessorDefinition);
        }

        if (null !== $config['message_store']) {
            $agentDefinition->replaceArgument(11, new Reference($config['message_store']));
        }

        $container->setDefinition($agentId, $agentDefinition);
        $container->registerAliasForArgument($agentId, AgentInterface::class, (new Target($name))->getParsedName());

        // SPEECH DECORATOR
        if (isset($config['speech']) && $config['speech']['enabled']) {
            $container->setDefinition('ai.agent.'.$name.'.speech_configuration', new Definition(SpeechConfiguration::class))
                ->setArguments([
                    $config['speech']['tts_model'],
                    $config['speech']['tts_options'],
                    $config['speech']['stt_model'],
                    $config['speech']['stt_options'],
                ]);

            $container->setDefinition('ai.speech_agent.'.$name, new Definition(SpeechAgent::class))
                ->setArguments([
                    new Reference('.inner'),
                    new Reference('ai.agent.'.$name.'.speech_configuration'),
                    null !== $config['speech']['speech_to_text_platform'] ? new Reference($config['speech']['speech_to_text_platform']) : null,
                    null !== $config['speech']['text_to_speech_platform'] ? new Reference($config['speech']['text_to_speech_platform']) : null,
                ])
                ->setDecoratedService($agentId, null, -1024);
        }
    }

    /**
     * One toolset and toolbox per configured MCP server, on top of the bundle's own connection.
     *
     * @param list<array{mcp_server: string, prefix?: string}> $servers
     *
     * @return list<Reference>
     */
    private function registerMcpServers(string $agentName, array $servers, ContainerBuilder $container): array
    {
        if (!ContainerBuilder::willBeAvailable('symfony/ai-mcp-tool', McpToolbox::class, ['symfony/ai-bundle'])) {
            throw new RuntimeException('The "mcp_server" tool configuration requires "symfony/ai-mcp-tool" package. Try running "composer require symfony/ai-mcp-tool".');
        }

        if (!ContainerBuilder::willBeAvailable('symfony/mcp-bundle', ServerConnectionInterface::class, ['symfony/ai-bundle'])) {
            throw new RuntimeException('The "mcp_server" tool configuration requires "symfony/mcp-bundle" package. Try running "composer require symfony/mcp-bundle".');
        }

        $references = [];

        foreach ($servers as $server) {
            [$client, $remoteServer] = explode('.', $server['mcp_server'], 2);
            $suffix = $client.'.'.$remoteServer;

            $toolsetId = 'ai.toolbox.'.$agentName.'.mcp_toolset.'.$suffix;
            $container->setDefinition($toolsetId, new Definition(ConnectionToolset::class, [
                new Reference(\sprintf('mcp.client.%s.server.%s', $client, $remoteServer)),
            ]));

            $toolboxId = 'ai.toolbox.'.$agentName.'.mcp.'.$suffix;
            $container->setDefinition($toolboxId, new Definition(McpToolbox::class, [
                new Reference($toolsetId),
                $server['prefix'] ?? null,
                new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
                new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]))
                ->addTag('kernel.reset', ['method' => 'reset']);

            // The agent reaches the server through this, so the profiler reads the same instance.
            $deferredId = $toolboxId.'.deferred';
            $container->setDefinition($deferredId, new Definition(DeferredToolbox::class, [new Reference($toolboxId)]))
                ->addTag('ai.profiler_toolbox')
                ->addTag('kernel.reset', ['method' => 'reset']);

            $references[] = new Reference($deferredId);
        }

        return $references;
    }

    /**
     * @param array<string, mixed> $stores
     */
    private function processStoreConfig(string $type, array $stores, ContainerBuilder $container): void
    {
        if ([] === $stores) {
            return;
        }

        if ('azuresearch' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-azure-search-store', AzureSearchStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Azure Search store configuration requires "symfony/ai-azure-search-store" package. Try running "composer require symfony/ai-azure-search-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = (new Definition(AzureSearchStore::class))
                    ->setFactory(AzureSearchStoreFactory::class.'::create')
                    ->setLazy(true)
                    ->setArguments([
                        $store['index_name'] ?? $name,
                        $store['vector_field'],
                        $store['endpoint'] ?? null,
                        $store['api_key'] ?? null,
                        $store['api_version'] ?? null,
                        new Reference($store['http_client']),
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('cache' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-cache-store', CacheStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Cache store configuration requires "symfony/ai-cache-store" package. Try running "composer require symfony/ai-cache-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = (new Definition(CacheStore::class))
                    ->setFactory(CacheStoreFactory::class.'::create')
                    ->setLazy(true)
                    ->setArguments([
                        new Reference($store['service']),
                        $store['cache_key'] ?? $name,
                        $store['strategy'],
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('chromadb' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-chroma-db-store', ChromaDbStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('ChromaDB store configuration requires "symfony/ai-chroma-db-store" package. Try running "composer require symfony/ai-chroma-db-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = (new Definition(ChromaDbStore::class))
                    ->setFactory(ChromaDbStoreFactory::class.'::create')
                    ->setLazy(true)
                    ->setArguments([
                        new Reference($store['client']),
                        $store['collection'] ?? $name,
                        isset($store['embedding_function']) ? new Reference($store['embedding_function']) : null,
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('clickhouse' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-click-house-store', ClickHouseStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('ClickHouse store configuration requires "symfony/ai-click-house-store" package. Try running "composer require symfony/ai-click-house-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = (new Definition(ClickHouseStore::class))
                    ->setFactory(ClickHouseStoreFactory::class.'::create')
                    ->setLazy(true)
                    ->setArguments([
                        $store['database'],
                        $store['table'],
                        $store['dsn'] ?? null,
                        new Reference($store['http_client'] ?? 'http_client'),
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('cloudflare' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-cloudflare-store', CloudflareStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Cloudflare store configuration requires "symfony/ai-cloudflare-store" package. Try running "composer require symfony/ai-cloudflare-store".');
            }

            foreach ($stores as $name => $store) {
                $arguments = [
                    $store['index_name'] ?? $name,
                    $store['account_id'] ?? null,
                    $store['api_key'] ?? null,
                    new Reference($store['http_client']),
                    $store['dimensions'],
                    $store['metric'],
                ];

                if (\array_key_exists('endpoint', $store)) {
                    $arguments[6] = $store['endpoint'];
                }

                $definition = (new Definition(CloudflareStore::class))
                    ->setFactory(CloudflareStoreFactory::class.'::create')
                    ->setLazy(true)
                    ->setArguments($arguments)
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('elasticsearch' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-elasticsearch-store', ElasticsearchStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Elasticsearch store configuration requires "symfony/ai-elasticsearch-store" package. Try running "composer require symfony/ai-elasticsearch-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = (new Definition(ElasticsearchStore::class))
                    ->setFactory(ElasticsearchStoreFactory::class.'::create')
                    ->setLazy(true)
                    ->setArguments([
                        $store['index_name'] ?? $name,
                        $store['endpoint'] ?? null,
                        new Reference($store['http_client'] ?? 'http_client'),
                        $store['vectors_field'],
                        $store['dimensions'],
                        $store['metric'],
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('manticoresearch' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-manticore-search-store', ManticoreSearchStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('ManticoreSearch store configuration requires "symfony/ai-manticore-search-store" package. Try running "composer require symfony/ai-manticore-search-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = (new Definition(ManticoreSearchStore::class))
                    ->setFactory(ManticoreSearchStoreFactory::class.'::create')
                    ->setLazy(true)
                    ->setArguments([
                        $store['table'] ?? $name,
                        $store['endpoint'] ?? null,
                        new Reference($store['http_client'] ?? 'http_client'),
                        $store['field'],
                        $store['type'],
                        $store['metric'],
                        $store['dimensions'],
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                if (\array_key_exists('quantization', $store)) {
                    $definition->setArgument(7, $store['quantization']);
                }

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('mariadb' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-maria-db-store', MariaDbStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('MariaDB store configuration requires "symfony/ai-maria-db-store" package. Try running "composer require symfony/ai-maria-db-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = new Definition(MariaDbStore::class);
                $definition
                    ->setLazy(true)
                    ->setFactory([MariaDbStore::class, 'fromDbal'])
                    ->setArguments([
                        new Reference(\sprintf('doctrine.dbal.%s_connection', $store['connection'])),
                        $store['table_name'] ?? $name,
                        $store['index_name'],
                        $store['vector_field_name'],
                        MariaDbMetric::from($store['metric']),
                        $store['dimensions'],
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('meilisearch' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-meilisearch-store', MeilisearchStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Meilisearch store configuration requires "symfony/ai-meilisearch-store" package. Try running "composer require symfony/ai-meilisearch-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = (new Definition(MeilisearchStore::class))
                    ->setFactory(MeilisearchStoreFactory::class.'::create')
                    ->setLazy(true)
                    ->setArguments([
                        $store['index_name'] ?? $name,
                        $store['endpoint'] ?? null,
                        $store['api_key'] ?? null,
                        new Reference($store['http_client']),
                        $store['embedder'],
                        $store['vector_field'],
                        $store['dimensions'],
                        $store['semantic_ratio'],
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('memory' === $type) {
            foreach ($stores as $name => $store) {
                $arguments = [
                    new Definition(DistanceCalculator::class),
                ];

                if (\array_key_exists('strategy', $store) && null !== $store['strategy']) {
                    $distanceCalculatorDefinition = new Definition(DistanceCalculator::class);
                    $distanceCalculatorDefinition->setLazy(true);
                    $distanceCalculatorDefinition->setArgument(0, DistanceStrategy::from($store['strategy']));

                    $container->setDefinition('ai.store.distance_calculator.'.$name, $distanceCalculatorDefinition);

                    $arguments[0] = new Reference('ai.store.distance_calculator.'.$name);
                }

                $definition = new Definition(InMemoryStore::class);
                $definition
                    ->setArguments($arguments)
                    ->addTag('ai.store', ['name' => $name])
                    ->addTag('kernel.reset', ['method' => 'reset']);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('milvus' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-milvus-store', MilvusStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Milvus store configuration requires "symfony/ai-milvus-store" package. Try running "composer require symfony/ai-milvus-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = (new Definition(MilvusStore::class))
                    ->setFactory(MilvusStoreFactory::class.'::create')
                    ->setLazy(true)
                    ->setArguments([
                        $store['database'] ?? $name,
                        $store['collection'],
                        $store['endpoint'] ?? null,
                        $store['api_key'] ?? null,
                        new Reference($store['http_client'] ?? 'http_client'),
                        $store['vector_field'],
                        $store['dimensions'],
                        $store['metric'],
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('mongodb' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-mongo-db-store', MongoDbStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('MongoDB store configuration requires "symfony/ai-mongo-db-store" package. Try running "composer require symfony/ai-mongo-db-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = new Definition(MongoDbStore::class);
                $definition
                    ->setLazy(true)
                    ->setArguments([
                        new Reference($store['client']),
                        $store['database'],
                        $store['collection'] ?? $name,
                        $store['index_name'],
                        $store['vector_field'],
                        $store['bulk_write'],
                        new Definition(NullLogger::class),
                        $store['dimensions'],
                        MongoDbMetric::from($store['metric']),
                        $store['index_fields'] ?? [],
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('neo4j' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-neo4j-store', Neo4jStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Neo4j store configuration requires "symfony/ai-neo4j-store" package. Try running "composer require symfony/ai-neo4j-store".');
            }

            foreach ($stores as $name => $store) {
                $arguments = [
                    $store['database'] ?? $name,
                    $store['vector_index_name'],
                    $store['node_name'],
                    $store['endpoint'] ?? null,
                    $store['username'] ?? null,
                    $store['password'] ?? null,
                    new Reference($store['http_client'] ?? 'http_client'),
                    $store['vector_field'],
                    $store['dimensions'],
                    $store['metric'],
                ];

                if (\array_key_exists('quantization', $store)) {
                    $arguments[10] = $store['quantization'];
                }

                $definition = (new Definition(Neo4jStore::class))
                    ->setFactory(Neo4jStoreFactory::class.'::create')
                    ->setLazy(true)
                    ->setArguments($arguments)
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('opensearch' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-open-search-store', OpenSearchStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('OpenSearch store configuration requires "symfony/ai-open-search-store" package. Try running "composer require symfony/ai-open-search-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = (new Definition(OpenSearchStore::class))
                    ->setFactory(OpenSearchStoreFactory::class.'::create')
                    ->setLazy(true)
                    ->setArguments([
                        $store['index_name'] ?? $name,
                        $store['endpoint'] ?? null,
                        new Reference($store['http_client'] ?? 'http_client'),
                        $store['vectors_field'],
                        $store['dimensions'],
                        $store['metric'],
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('pinecone' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-pinecone-store', PineconeStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Pinecone store configuration requires "symfony/ai-pinecone-store" package. Try running "composer require symfony/ai-pinecone-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = new Definition(PineconeStore::class);
                $definition
                    ->setLazy(true)
                    ->setArguments([
                        new Reference($store['http_client']),
                        $store['api_key'],
                        $store['index_name'],
                        $store['namespace'] ?? $name,
                        $store['filter'],
                        $store['limit'],
                        $store['dimensions'],
                        $store['metric'],
                        $store['cloud'],
                        $store['region'],
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('doctrine' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-doctrine-store', DoctrineOrmStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Doctrine store configuration requires "symfony/ai-doctrine-store" package. Try running "composer require symfony/ai-doctrine-store".');
            }

            foreach ($stores as $name => $store) {
                if (null !== $store['mirror_to']) {
                    $this->processDoctrineMirrorConfig((string) $name, $store, $container);

                    continue;
                }

                $definition = (new Definition(DoctrineOrmStore::class))
                    ->setLazy(true)
                    ->setArguments([
                        new Reference($store['entity_manager']),
                        $store['entity'],
                        DoctrineMetric::from($store['metric']),
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);

                if (null !== $store['vectorizer']) {
                    $this->processDoctrineEmbeddingConfig((string) $name, $store, $container);
                }
            }
        }

        if ('postgres' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-postgres-store', PostgresStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Postgres store configuration requires "symfony/ai-postgres-store" package. Try running "composer require symfony/ai-postgres-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = new Definition(PostgresStore::class);

                $arguments = [
                    $store['table_name'] ?? $name,
                    $store['vector_field'],
                    PostgresMetric::tryFrom($store['metric']),
                    $store['lang'],
                    $store['dimensions'],
                    $store['vector_type'],
                    $store['index_method'],
                    $store['index_opclass'],
                ];

                if (\array_key_exists('dbal_connection', $store)) {
                    $definition
                        ->setFactory([PostgresStoreFactory::class, 'createStoreFromDbal'])
                        ->setArguments([new Reference($store['dbal_connection']), ...$arguments]);
                } else {
                    $connectionOptions = [];
                    if (isset($store['username'])) {
                        $connectionOptions['db_username'] = $store['username'];
                    }
                    if (isset($store['password'])) {
                        $connectionOptions['db_password'] = $store['password'];
                    }

                    $definition->setArguments([$store['dsn'], ...$arguments, $connectionOptions]);
                }

                $definition
                    ->setLazy(true)
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('qdrant' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-qdrant-store', QdrantStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Qdrant store configuration requires "symfony/ai-qdrant-store" package. Try running "composer require symfony/ai-qdrant-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = (new Definition(QdrantStore::class))
                    ->setFactory(QdrantStoreFactory::class.'::create')
                    ->setLazy(true)
                    ->setArguments([
                        $store['collection_name'] ?? $name,
                        $store['endpoint'] ?? null,
                        $store['api_key'] ?? null,
                        new Reference($store['http_client']),
                        $store['dimensions'],
                        $store['metric'],
                        $store['async'],
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('redis' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-redis-store', RedisStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Redis store configuration requires "symfony/ai-redis-store" package. Try running "composer require symfony/ai-redis-store".');
            }

            foreach ($stores as $name => $store) {
                if (isset($store['client'])) {
                    $redisClient = new Reference($store['client']);
                } else {
                    $redisClient = new Definition(\Redis::class);
                    $redisClient->setArguments([$store['connection_parameters']]);
                }

                $definition = new Definition(RedisStore::class);
                $definition
                    ->setLazy(true)
                    ->setArguments([
                        $redisClient,
                        $store['index_name'] ?? $name,
                        $store['key_prefix'],
                        RedisMetric::from($store['metric']),
                        $store['dimensions'],
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('s3vectors' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-s3vectors-store', S3VectorsStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('S3Vectors store configuration requires "symfony/ai-s3vectors-store" package. Try running "composer require symfony/ai-s3vectors-store".');
            }

            foreach ($stores as $name => $store) {
                if (isset($store['client'])) {
                    $s3VectorsClient = new Reference($store['client']);
                } else {
                    $s3VectorsClient = new Definition(S3VectorsClient::class);
                    $s3VectorsClient->setArguments([$store['configuration'] ?? []]);
                }

                $definition = new Definition(S3VectorsStore::class);
                $definition
                    ->setLazy(true)
                    ->setArguments([
                        $s3VectorsClient,
                        $store['vector_bucket_name'],
                        $store['index_name'] ?? $name,
                        $store['filter'],
                        $store['limit'],
                        $store['dimensions'],
                        $store['metric'],
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('sqlite' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-sqlite-store', SqliteStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('SQLite store configuration requires "symfony/ai-sqlite-store" package. Try running "composer require symfony/ai-sqlite-store".');
            }

            foreach ($stores as $name => $store) {
                $isVec = $store['vec'] ?? false;

                if ($isVec) {
                    $metric = SqliteMetric::from($store['metric'] ?? 'cosine');
                    $dimensions = $store['dimensions'] ?? 1536;

                    $definition = new Definition(SqliteVecStore::class);

                    if (\array_key_exists('connection', $store) && null !== $store['connection']) {
                        $definition->setFactory([SqliteVecStore::class, 'fromDbal'])
                            ->setArguments([
                                new Reference(\sprintf('doctrine.dbal.%s_connection', $store['connection'])),
                                $store['table_name'] ?? $name,
                                $metric,
                                $dimensions,
                            ]);
                    } else {
                        $definition->setFactory([SqliteStoreFactory::class, 'createVecStore'])
                            ->setArguments([
                                $store['dsn'],
                                $store['table_name'] ?? $name,
                                $metric,
                                $dimensions,
                            ]);
                    }
                } else {
                    $strategy = \array_key_exists('strategy', $store) && null !== $store['strategy']
                        ? DistanceStrategy::from($store['strategy'])
                        : null;

                    $definition = new Definition(SqliteStore::class);

                    if (\array_key_exists('connection', $store) && null !== $store['connection']) {
                        $distanceCalculatorDefinition = new Definition(DistanceCalculator::class);
                        $distanceCalculatorDefinition->setLazy(true);

                        if (null !== $strategy) {
                            $distanceCalculatorDefinition->setArgument(0, $strategy);
                        }

                        $container->setDefinition('ai.store.distance_calculator.'.$name, $distanceCalculatorDefinition);

                        $definition->setFactory([SqliteStore::class, 'fromDbal'])
                            ->setArguments([
                                new Reference(\sprintf('doctrine.dbal.%s_connection', $store['connection'])),
                                $store['table_name'] ?? $name,
                                new Reference('ai.store.distance_calculator.'.$name),
                            ]);
                    } else {
                        $definition->setFactory([SqliteStoreFactory::class, 'create'])
                            ->setArguments([
                                $store['dsn'],
                                $store['table_name'] ?? $name,
                                $strategy,
                            ]);
                    }
                }

                $definition
                    ->setLazy(true)
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('supabase' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-supabase-store', SupabaseStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Supabase store configuration requires "symfony/ai-supabase-store" package. Try running "composer require symfony/ai-supabase-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = (new Definition(SupabaseStore::class))
                    ->setFactory(SupabaseStoreFactory::class.'::create')
                    ->setLazy(true)
                    ->setArguments([
                        $store['url'] ?? null,
                        $store['api_key'] ?? null,
                        new Reference($store['http_client'] ?? 'http_client'),
                        $store['table'] ?? $name,
                        $store['vector_field'],
                        $store['dimensions'],
                        $store['function_name'],
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.supabase.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('surrealdb' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-surreal-db-store', SurrealDbStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('SurrealDB store configuration requires "symfony/ai-surreal-db-store" package. Try running "composer require symfony/ai-surreal-db-store".');
            }

            foreach ($stores as $name => $store) {
                $arguments = [
                    $store['namespace'],
                    $store['database'],
                    $store['username'],
                    $store['password'],
                    $store['endpoint'] ?? null,
                    new Reference($store['http_client']),
                    $store['table'] ?? $name,
                    $store['vector_field'],
                    $store['metric'],
                    $store['dimensions'],
                ];

                if (\array_key_exists('namespaced_user', $store)) {
                    $arguments[10] = $store['namespaced_user'];
                }

                $definition = (new Definition(SurrealDbStore::class))
                    ->setFactory(SurrealDbStoreFactory::class.'::create')
                    ->setLazy(true)
                    ->setArguments($arguments)
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('typesense' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-typesense-store', TypesenseStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Typesense store configuration requires "symfony/ai-typesense-store" package. Try running "composer require symfony/ai-typesense-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = (new Definition(TypesenseStore::class))
                    ->setFactory(TypesenseStoreFactory::class.'::create')
                    ->setLazy(true)
                    ->setArguments([
                        $store['collection'] ?? $name,
                        $store['endpoint'] ?? null,
                        $store['api_key'] ?? null,
                        new Reference($store['http_client']),
                        $store['vector_field'],
                        $store['dimensions'],
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('vektor' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-vektor-store', VektorStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Vektor store configuration requires "symfony/ai-vektor-store" package. Try running "composer require symfony/ai-vektor-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = new Definition(VektorStore::class);
                $definition
                    ->setLazy(true)
                    ->setArguments([
                        $store['storage_path'],
                        $store['dimensions'],
                        new Reference('filesystem'),
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }

        if ('weaviate' === $type) {
            if (!ContainerBuilder::willBeAvailable('symfony/ai-weaviate-store', WeaviateStore::class, ['symfony/ai-bundle'])) {
                throw new RuntimeException('Weaviate store configuration requires "symfony/ai-weaviate-store" package. Try running "composer require symfony/ai-weaviate-store".');
            }

            foreach ($stores as $name => $store) {
                $definition = (new Definition(WeaviateStore::class))
                    ->setFactory(WeaviateStoreFactory::class.'::create')
                    ->setLazy(true)
                    ->setArguments([
                        $store['collection'] ?? $name,
                        $store['endpoint'],
                        $store['api_key'],
                        new Reference($store['http_client']),
                    ])
                    ->addTag('proxy', ['interface' => StoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedStoreInterface::class])
                    ->addTag('ai.store', ['name' => $name]);

                $container->setDefinition('ai.store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.store.'.$type.'.'.$name, StoreInterface::class, $name);
            }
        }
    }

    /**
     * @param array{entity: class-string, entity_manager: string, vectorizer: string} $store
     */
    private function processDoctrineEmbeddingConfig(string $name, array $store, ContainerBuilder $container): void
    {
        $embedderId = 'ai.store.doctrine.'.$name.'.embedder';
        $container->setDefinition($embedderId, new Definition(EntityEmbedder::class, [new Reference($store['vectorizer'])]));

        $container->setDefinition('ai.store.doctrine.'.$name.'.embedding_listener', (new Definition(EmbeddingListener::class, [
            new Reference($embedderId),
            $store['entity'],
            new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
        ]))->addTag('doctrine.event_listener', ['event' => 'onFlush']));

        $this->processDoctrineEntityIndexer($name, $store, $embedderId, null, $container);
    }

    /**
     * @param array{entity: class-string, entity_manager: string, vectorizer: string|null, mirror_to: string} $store
     */
    private function processDoctrineMirrorConfig(string $name, array $store, ContainerBuilder $container): void
    {
        if (null === $store['vectorizer']) {
            throw new InvalidArgumentException(\sprintf('The Doctrine store "%s" needs a "vectorizer" to mirror its entity into "%s".', $name, $store['mirror_to']));
        }

        $embedderId = 'ai.store.doctrine.'.$name.'.embedder';
        $container->setDefinition($embedderId, new Definition(EntityEmbedder::class, [new Reference($store['vectorizer'])]));

        $listenerId = 'ai.store.doctrine.'.$name.'.mirror_listener';
        $container->setDefinition($listenerId, (new Definition(MirrorListener::class, [
            new Reference($embedderId),
            new Reference($store['mirror_to']),
            $store['entity'],
            new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
        ]))
            ->addTag('doctrine.event_listener', ['event' => 'onFlush'])
            ->addTag('doctrine.event_listener', ['event' => 'postFlush']));

        $this->processDoctrineEntityIndexer($name, $store, $embedderId, $listenerId, $container);

        $innerRetrieverId = 'ai.store.doctrine.'.$name.'.retriever';
        $container->setDefinition($innerRetrieverId, new Definition(Retriever::class, [
            new Reference($store['mirror_to']),
            new Reference($store['vectorizer']),
            new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
        ]));

        $retrieverId = 'ai.retriever.'.$name;
        $container->setDefinition($retrieverId, (new Definition(EntityRetriever::class, [
            new Reference($innerRetrieverId),
            new Reference($store['entity_manager']),
        ]))->addTag('ai.retriever', ['name' => $name]));
        $container->registerAliasForArgument($retrieverId, RetrieverInterface::class, (new Target($name))->getParsedName());
    }

    /**
     * @param array{entity: class-string, entity_manager: string} $store
     */
    private function processDoctrineEntityIndexer(string $name, array $store, string $embedderId, ?string $mirrorListenerId, ContainerBuilder $container): void
    {
        $entityIndexerId = 'ai.store.doctrine.'.$name.'.entity_indexer';
        $entityIndexer = new Definition(EntityIndexer::class, [
            new Reference($store['entity_manager']),
            new Reference($embedderId),
            100,
            null !== $mirrorListenerId ? new Reference($mirrorListenerId) : null,
        ]);

        $container->setDefinition($entityIndexerId, $entityIndexer);

        $indexerId = 'ai.indexer.'.$name;
        $container->setDefinition($indexerId, (new Definition(ConfiguredSourceIndexer::class, [
            new Reference($entityIndexerId),
            $store['entity'],
        ]))->addTag('ai.indexer', ['name' => $name]));
        $container->registerAliasForArgument($indexerId, IndexerInterface::class, (new Target($name))->getParsedName());
    }

    /**
     * @param array<string, mixed> $messageStores
     */
    private function processMessageStoreConfig(string $type, array $messageStores, ContainerBuilder $container): void
    {
        if ('cache' === $type) {
            foreach ($messageStores as $name => $messageStore) {
                if (!ContainerBuilder::willBeAvailable('symfony/ai-cache-message-store', CacheMessageStore::class, ['symfony/ai-bundle'])) {
                    throw new RuntimeException('Cache message store configuration requires "symfony/ai-cache-message-store" package. Try running "composer require symfony/ai-cache-message-store".');
                }

                $arguments = [
                    new Reference($messageStore['service']),
                    $messageStore['key'] ?? $name,
                ];

                if (\array_key_exists('ttl', $messageStore)) {
                    $arguments[2] = $messageStore['ttl'];
                }

                $definition = new Definition(CacheMessageStore::class);
                $definition
                    ->setLazy(true)
                    ->setArguments($arguments)
                    ->addTag('proxy', ['interface' => MessageStoreInterface::class])
                    ->addTag('ai.message_store');

                $container->setDefinition('ai.message_store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.message_store.'.$type.'.'.$name, MessageStoreInterface::class, $name);
            }
        }

        if ('cloudflare' === $type) {
            foreach ($messageStores as $name => $messageStore) {
                if (!ContainerBuilder::willBeAvailable('symfony/ai-cloudflare-message-store', CloudflareMessageStore::class, ['symfony/ai-bundle'])) {
                    throw new RuntimeException('Cloudflare message store configuration requires "symfony/ai-cloudflare-message-store" package. Try running "composer require symfony/ai-cloudflare-message-store".');
                }

                $arguments = [
                    new Reference('http_client'),
                    $messageStore['namespace'],
                    $messageStore['account_id'],
                    $messageStore['api_key'],
                    new Reference('serializer'),
                ];

                if (\array_key_exists('endpoint_url', $messageStore)) {
                    $arguments[5] = $messageStore['endpoint_url'];
                }

                $definition = new Definition(CloudflareMessageStore::class);
                $definition
                    ->setLazy(true)
                    ->setArguments($arguments)
                    ->addTag('proxy', ['interface' => MessageStoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedMessageStoreInterface::class])
                    ->addTag('ai.message_store');

                $container->setDefinition('ai.message_store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.message_store.'.$type.'.'.$name, MessageStoreInterface::class, $name);
            }
        }

        if ('doctrine' === $type) {
            foreach ($messageStores['dbal'] ?? [] as $name => $dbalMessageStore) {
                if (!ContainerBuilder::willBeAvailable('symfony/ai-doctrine-message-store', DoctrineDbalMessageStore::class, ['symfony/ai-bundle'])) {
                    throw new RuntimeException('Doctrine Dbal message store configuration requires "symfony/ai-doctrine-message-store" package. Try running "composer require symfony/ai-doctrine-message-store".');
                }

                $definition = new Definition(DoctrineDbalMessageStore::class);
                $definition
                    ->setLazy(true)
                    ->setArguments([
                        $dbalMessageStore['table_name'] ?? $name,
                        new Reference(\sprintf('doctrine.dbal.%s_connection', $dbalMessageStore['connection'])),
                        new Reference('serializer'),
                    ])
                    ->addTag('proxy', ['interface' => MessageStoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedMessageStoreInterface::class])
                    ->addTag('ai.message_store');

                $container->setDefinition('ai.message_store.'.$type.'.dbal.'.$name, $definition);
                $container->registerAliasForArgument('ai.message_store.'.$type.'.dbal.'.$name, MessageStoreInterface::class, $name);
            }
        }

        if ('meilisearch' === $type) {
            foreach ($messageStores as $name => $messageStore) {
                if (!ContainerBuilder::willBeAvailable('symfony/ai-meilisearch-message-store', MeilisearchMessageStore::class, ['symfony/ai-bundle'])) {
                    throw new RuntimeException('Meilisearch message store configuration requires "symfony/ai-meilisearch-message-store" package. Try running "composer require symfony/ai-meilisearch-message-store".');
                }

                $definition = new Definition(MeilisearchMessageStore::class);
                $definition
                    ->setLazy(true)
                    ->setArguments([
                        $messageStore['endpoint'],
                        $messageStore['api_key'],
                        new Reference(ClockInterface::class),
                        $messageStore['index_name'],
                        new Reference('serializer'),
                    ])
                    ->addTag('proxy', ['interface' => MessageStoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedMessageStoreInterface::class])
                    ->addTag('ai.message_store');

                $container->setDefinition('ai.message_store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.message_store.'.$type.'.'.$name, MessageStoreInterface::class, $name);
            }
        }

        if ('memory' === $type) {
            foreach ($messageStores as $name => $messageStore) {
                $definition = new Definition(InMemoryMessageStore::class);
                $definition
                    ->addTag('ai.message_store')
                    ->addTag('kernel.reset', ['method' => 'reset']);

                $container->setDefinition('ai.message_store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.message_store.'.$type.'.'.$name, MessageStoreInterface::class, $name);
            }
        }

        if ('mongodb' === $type) {
            foreach ($messageStores as $name => $messageStore) {
                if (!ContainerBuilder::willBeAvailable('symfony/ai-mongo-db-message-store', MongoDbMessageStore::class, ['symfony/ai-bundle'])) {
                    throw new RuntimeException('MongoDb message store configuration requires "symfony/ai-mongo-db-message-store" package. Try running "composer require symfony/ai-mongo-db-message-store".');
                }

                $definition = new Definition(MongoDbMessageStore::class);
                $definition
                    ->setLazy(true)
                    ->setArguments([
                        new Reference($messageStore['client']),
                        $messageStore['database'],
                        $messageStore['collection'],
                        new Reference('serializer'),
                    ])
                    ->addTag('proxy', ['interface' => MessageStoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedMessageStoreInterface::class])
                    ->addTag('ai.message_store');

                $container->setDefinition('ai.message_store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.message_store.'.$type.'.'.$name, MessageStoreInterface::class, $name);
            }
        }

        if ('pogocache' === $type) {
            foreach ($messageStores as $name => $messageStore) {
                if (!ContainerBuilder::willBeAvailable('symfony/ai-pogocache-message-store', PogocacheMessageStore::class, ['symfony/ai-bundle'])) {
                    throw new RuntimeException('Pogocache message store configuration requires "symfony/ai-pogocache-message-store" package. Try running "composer require symfony/ai-pogocache-message-store".');
                }

                $definition = new Definition(PogocacheMessageStore::class);
                $definition
                    ->setLazy(true)
                    ->setArguments([
                        new Reference('http_client'),
                        $messageStore['endpoint'],
                        $messageStore['password'],
                        $messageStore['key'],
                        new Reference('serializer'),
                    ])
                    ->addTag('proxy', ['interface' => MessageStoreInterface::class])
                    ->addTag('ai.message_store');

                $container->setDefinition('ai.message_store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.message_store.'.$type.'.'.$name, MessageStoreInterface::class, $name);
            }
        }

        if ('redis' === $type) {
            foreach ($messageStores as $name => $messageStore) {
                if (!ContainerBuilder::willBeAvailable('symfony/ai-redis-message-store', RedisMessageStore::class, ['symfony/ai-bundle'])) {
                    throw new RuntimeException('Redis message store configuration requires "symfony/ai-redis-message-store" package. Try running "composer require symfony/ai-redis-message-store".');
                }

                if (isset($messageStore['client'])) {
                    $redisClient = new Reference($messageStore['client']);
                } else {
                    $redisClient = new Definition(\Redis::class);
                    $redisClient->setArguments([$messageStore['connection_parameters']]);
                }

                $definition = new Definition(RedisMessageStore::class);
                $definition
                    ->setLazy(true)
                    ->setArguments([
                        $redisClient,
                        $messageStore['index_name'],
                        new Reference('serializer'),
                    ])
                    ->addTag('proxy', ['interface' => MessageStoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedMessageStoreInterface::class])
                    ->addTag('ai.message_store');

                $container->setDefinition('ai.message_store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.message_store.'.$type.'.'.$name, MessageStoreInterface::class, $name);
            }
        }

        if ('session' === $type) {
            foreach ($messageStores as $name => $messageStore) {
                if (!ContainerBuilder::willBeAvailable('symfony/ai-session-message-store', SessionMessageStore::class, ['symfony/ai-bundle'])) {
                    throw new RuntimeException('Session message store configuration requires "symfony/ai-session-message-store" package. Try running "composer require symfony/ai-session-message-store".');
                }

                $definition = new Definition(SessionMessageStore::class);
                $definition
                    ->setLazy(true)
                    ->setArguments([
                        new Reference('request_stack'),
                        $messageStore['identifier'],
                    ])
                    ->addTag('proxy', ['interface' => MessageStoreInterface::class])
                    ->addTag('ai.message_store');

                $container->setDefinition('ai.message_store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.message_store.'.$type.'.'.$name, MessageStoreInterface::class, $name);
            }
        }

        if ('surrealdb' === $type) {
            foreach ($messageStores as $name => $messageStore) {
                if (!ContainerBuilder::willBeAvailable('symfony/ai-surreal-db-message-store', SurrealDbMessageStore::class, ['symfony/ai-bundle'])) {
                    throw new RuntimeException('SurrealDb message store configuration requires "symfony/ai-surreal-db-message-store" package. Try running "composer require symfony/ai-surreal-db-message-store".');
                }

                $arguments = [
                    new Reference('http_client'),
                    $messageStore['endpoint'],
                    $messageStore['username'],
                    $messageStore['password'],
                    $messageStore['namespace'],
                    $messageStore['database'],
                    new Reference('serializer'),
                    $messageStore['table'] ?? $name,
                ];

                if (\array_key_exists('namespaced_user', $messageStore)) {
                    $arguments[8] = $messageStore['namespaced_user'];
                }

                $definition = new Definition(SurrealDbMessageStore::class);
                $definition
                    ->setLazy(true)
                    ->addTag('proxy', ['interface' => MessageStoreInterface::class])
                    ->addTag('proxy', ['interface' => ManagedMessageStoreInterface::class])
                    ->addTag('ai.message_store')
                    ->setArguments($arguments);

                $container->setDefinition('ai.message_store.'.$type.'.'.$name, $definition);
                $container->registerAliasForArgument('ai.message_store.'.$type.'.'.$name, MessageStoreInterface::class, $name);
            }
        }
    }

    /**
     * @param string|array{name: string, options: array<string, mixed>} $model
     *
     * @return array{Reference|Definition, string}
     */
    private function createModelArguments(string $platform, string|array $model, ContainerBuilder $container, ?string $agentId = null): array
    {
        $service = str_starts_with($container->resolveEnvPlaceholders($platform), '%env(')
            ? (new Definition(PlatformInterface::class, [$platform]))->setFactory([new Reference('ai.platform_locator'), 'get'])
            : new Reference($platform);

        if ($service instanceof Definition && null !== $agentId && $container->getParameter('kernel.debug')) {
            // Share the runtime selection with the profiler, before wrapping it with the model options.
            $container->setDefinition('.'.$agentId.'.platform', $service)->addTag('ai.agent_platform', ['agent' => $agentId]);
            $service = new Reference('.'.$agentId.'.platform');
        }

        if (\is_string($model)) {
            return [$service, $model];
        }

        $options = $model['options'];
        array_walk_recursive($options, static function (mixed &$value): void {
            if (\is_string($value)) {
                $value = str_replace('%', '%%', $value);
            }
        });

        return [
            new Definition(ModelOptionsPlatform::class, [$service, $model['name'], $options]),
            $model['name'],
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function processVectorizerConfig(string $name, array $config, ContainerBuilder $container): void
    {
        $definition = new Definition(Vectorizer::class);
        $definition
            ->setLazy(true)
            ->setArguments([
                ...$this->createModelArguments($config['platform'], $config['model'], $container),
                new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
            ])
            ->addTag('proxy', ['interface' => VectorizerInterface::class])
            ->addTag('ai.vectorizer', ['name' => $name]);

        $container->setDefinition('ai.vectorizer.'.$name, $definition);
        $container->registerAliasForArgument('ai.vectorizer.'.$name, VectorizerInterface::class, $name);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function processIndexerConfig(int|string $name, array $config, ContainerBuilder $container): void
    {
        if ($container->hasDefinition('ai.indexer.'.$name)) {
            throw new InvalidArgumentException(\sprintf('Indexer "%s" is already defined by the doctrine store of the same name, rename one of them.', $name));
        }

        $transformers = [];
        foreach ($config['transformers'] as $transformer) {
            $transformers[] = new Reference($transformer);
        }

        $filters = [];
        foreach ($config['filters'] as $filter) {
            $filters[] = new Reference($filter);
        }

        $processorServiceId = 'ai.indexer.'.$name.'.processor';
        $processorDefinition = new Definition(DocumentProcessor::class, [
            new Reference($config['vectorizer']),
            new Reference($config['store']),
            $filters,
            $transformers,
            new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
        ]);
        $container->setDefinition($processorServiceId, $processorDefinition);

        $serviceId = 'ai.indexer.'.$name;

        if (null === $config['loader']) {
            if (null !== $config['source']) {
                throw new InvalidArgumentException(\sprintf('Indexer "%s" has a "source" configured but no "loader". A loader is required to process sources.', $name));
            }

            // No loader configured: DocumentIndexer for direct document indexing
            $definition = new Definition(DocumentIndexer::class, [
                new Reference($processorServiceId),
            ]);
        } elseif (null !== $config['source']) {
            // Loader and source configured: ConfiguredSourceIndexer wrapping SourceIndexer
            $innerServiceId = 'ai.indexer.'.$name.'.inner';
            $indexerDefinition = new Definition(SourceIndexer::class, [
                new Reference($config['loader']),
                new Reference($processorServiceId),
            ]);
            $container->setDefinition($innerServiceId, $indexerDefinition);

            $definition = new Definition(ConfiguredSourceIndexer::class, [
                new Reference($innerServiceId),
                $config['source'],
            ]);
        } else {
            // Loader configured without source: SourceIndexer for runtime source input
            $definition = new Definition(SourceIndexer::class, [
                new Reference($config['loader']),
                new Reference($processorServiceId),
            ]);
        }

        $definition->addTag('ai.indexer', ['name' => $name]);
        $container->setDefinition($serviceId, $definition);
        $container->registerAliasForArgument($serviceId, IndexerInterface::class, (new Target((string) $name))->getParsedName());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function processRetrieverConfig(int|string $name, array $config, ContainerBuilder $container): void
    {
        $serviceId = 'ai.retriever.'.$name;

        if ($container->hasDefinition($serviceId)) {
            throw new InvalidArgumentException(\sprintf('Retriever "%s" is already defined by the doctrine store of the same name, rename one of them.', $name));
        }

        $definition = new Definition(Retriever::class, [
            new Reference($config['store']),
            new Reference($config['vectorizer']),
            new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
        ]);
        $definition->addTag('ai.retriever', ['name' => $name]);

        $container->setDefinition($serviceId, $definition);
        $container->registerAliasForArgument($serviceId, RetrieverInterface::class, (new Target((string) $name))->getParsedName());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function processMultiAgentConfig(string $name, array $config, ContainerBuilder $container): void
    {
        $orchestratorServiceId = self::normalizeAgentServiceId($config['orchestrator']);

        $handoffReferences = [];

        foreach ($config['handoffs'] as $agentName => $whenConditions) {
            // Create handoff definitions directly (not as separate services)
            // The container will inline simple value objects like Handoff
            $handoffReferences[] = new Definition(Handoff::class, [
                new Reference(self::normalizeAgentServiceId($agentName)),
                $whenConditions,
            ]);
        }

        $multiAgentId = 'ai.multi_agent.'.$name;
        $multiAgentDefinition = new Definition(MultiAgent::class, [
            new Reference($orchestratorServiceId),
            $handoffReferences,
            new Reference(self::normalizeAgentServiceId($config['fallback'])),
            $name,
        ]);

        $multiAgentDefinition->addTag('ai.multi_agent', ['name' => $name]);
        $multiAgentDefinition->addTag('ai.agent', ['name' => $name]);

        $container->setDefinition($multiAgentId, $multiAgentDefinition);
        $container->registerAliasForArgument($multiAgentId, AgentInterface::class, (new Target($name))->getParsedName());
    }

    /**
     * Ensures an agent name has the 'ai.agent.' prefix for service resolution.
     *
     * @param non-empty-string $agentName
     *
     * @return non-empty-string
     */
    private static function normalizeAgentServiceId(string $agentName): string
    {
        return str_starts_with($agentName, 'ai.agent.') ? $agentName : 'ai.agent.'.$agentName;
    }

    /**
     * @param array{service?: string, api?: bool, models: array<string, array{class: class-string<Model>, capabilities: list<Capability>}>, cache: array{enabled: bool, service: string, ttl: int}} $config
     */
    private function createModelCatalog(string $platformId, array $config, Reference|Definition $defaultCatalog, ?Definition $apiCatalog = null): Reference|Definition
    {
        if (isset($config['service'])) {
            $modelCatalog = new Reference($config['service']);
        } elseif (null !== $apiCatalog && ($config['api'] ?? false)) {
            $modelCatalog = $apiCatalog;
        } else {
            $modelCatalog = $defaultCatalog;
        }

        if ($config['cache']['enabled']) {
            $modelCatalog = new Definition(CachedModelCatalog::class, [
                $modelCatalog,
                new Reference($config['cache']['service']),
                $config['cache']['ttl'],
                $platformId,
            ]);
        }

        if ([] === $config['models']) {
            return $modelCatalog;
        }

        return new Definition(CompositeModelCatalog::class, [[
            new Definition(InMemoryModelCatalog::class, [$config['models']]),
            $modelCatalog,
        ]]);
    }

    /**
     * @param class-string $factory
     * @param list<mixed>  $arguments
     */
    private function createApiModelCatalog(string $factory, array $arguments): Definition
    {
        return (new Definition(ModelCatalogInterface::class))
            ->setFactory([$factory, 'createModelCatalog'])
            ->setArguments($arguments);
    }

    private function createToolEffect(string $effect): Effect
    {
        return match ($effect) {
            'read_only' => Effect::ReadOnly,
            'destructive' => Effect::Destructive,
            'idempotent' => Effect::Idempotent,
            'open_world' => Effect::OpenWorld,
            default => throw new InvalidArgumentException(\sprintf('Unknown tool effect "%s".', $effect)),
        };
    }
}
