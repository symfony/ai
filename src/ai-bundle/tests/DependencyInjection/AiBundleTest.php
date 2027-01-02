<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\AiBundle\Tests\DependencyInjection;

use AsyncAws\BedrockRuntime\BedrockRuntimeClient;
use AsyncAws\S3Vectors\S3VectorsClient;
use Codewithkyrian\ChromaDB\Client;
use MongoDB\Client as MongoDbClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Bridge\Mcp\McpToolbox;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\Memory\MemoryInputProcessor;
use Symfony\AI\Agent\Memory\StaticMemoryProvider;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Agent\MessageStore\ManagedMessageStoreInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Agent\MultiAgent\Handoff;
use Symfony\AI\Agent\MultiAgent\MultiAgent;
use Symfony\AI\Agent\Speech\SpeechConfiguration;
use Symfony\AI\Agent\Toolbox\AmpToolExecutor;
use Symfony\AI\Agent\Toolbox\ChainToolbox;
use Symfony\AI\Agent\Toolbox\FiberToolExecutor;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\AiBundle\AiBundle;
use Symfony\AI\AiBundle\DependencyInjection\DebugCompilerPass;
use Symfony\AI\AiBundle\DependencyInjection\FilePromptTemplateFactory;
use Symfony\AI\AiBundle\DependencyInjection\ProcessorCompilerPass;
use Symfony\AI\AiBundle\Exception\InvalidArgumentException;
use Symfony\AI\AiBundle\Mcp\ConnectionToolset;
use Symfony\AI\AiBundle\Platform\ModelOptionsPlatform;
use Symfony\AI\AiBundle\Profiler\DeferredToolbox;
use Symfony\AI\Platform\Bridge\AmazeeAi\Factory as AmazeeAiFactory;
use Symfony\AI\Platform\Bridge\Bedrock\Factory as BedrockFactory;
use Symfony\AI\Platform\Bridge\Bedrock\Mantle\Factory as BedrockMantleFactory;
use Symfony\AI\Platform\Bridge\Cache\CachePlatform;
use Symfony\AI\Platform\Bridge\Decart\Factory as DecartFactory;
use Symfony\AI\Platform\Bridge\Deepgram\Factory as DeepgramFactory;
use Symfony\AI\Platform\Bridge\EdenAi\EdenAiJobClient;
use Symfony\AI\Platform\Bridge\EdenAi\Factory as EdenAiFactory;
use Symfony\AI\Platform\Bridge\ElevenLabs\Factory as ElevenLabsFactory;
use Symfony\AI\Platform\Bridge\Failover\FailoverModelRouter;
use Symfony\AI\Platform\Bridge\Fireworks\Factory as FireworksFactory;
use Symfony\AI\Platform\Bridge\Gemini\Factory as GeminiFactory;
use Symfony\AI\Platform\Bridge\Higgsfield\Factory as HiggsfieldFactory;
use Symfony\AI\Platform\Bridge\HuggingFace\Factory as HuggingFaceFactory;
use Symfony\AI\Platform\Bridge\MiniMax\Factory as MiniMaxFactory;
use Symfony\AI\Platform\Bridge\Mistral\Factory as MistralFactory;
use Symfony\AI\Platform\Bridge\Ollama\Factory as OllamaFactory;
use Symfony\AI\Platform\Bridge\OpenAi\Factory as OpenAiFactory;
use Symfony\AI\Platform\Bridge\OpenAi\Gpt;
use Symfony\AI\Platform\Bridge\Together\Factory as TogetherFactory;
use Symfony\AI\Platform\Bridge\Venice\Factory as VeniceFactory;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\AI\Platform\EventListener\StringToMessageBagListener;
use Symfony\AI\Platform\EventListener\TemplateRendererListener;
use Symfony\AI\Platform\Job\JobClientInterface;
use Symfony\AI\Platform\Job\JobRunner;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Template;
use Symfony\AI\Platform\Message\TemplateRenderer\ExpressionLanguageTemplateRenderer;
use Symfony\AI\Platform\Message\TemplateRenderer\StringTemplateRenderer;
use Symfony\AI\Platform\Message\TemplateRenderer\TemplateRendererRegistry;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\CachedModelCatalog;
use Symfony\AI\Platform\ModelCatalog\CompositeModelCatalog;
use Symfony\AI\Platform\ModelCatalog\InMemoryModelCatalog;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\StructuredOutput\Validator\ViolationFormatter;
use Symfony\AI\Platform\StructuredOutput\Validator\ViolationFormatterInterface;
use Symfony\AI\Store\Bridge\AzureSearch\SearchStore as AzureStore;
use Symfony\AI\Store\Bridge\AzureSearch\StoreFactory as AzureSearchStoreFactory;
use Symfony\AI\Store\Bridge\Cache\Store as CacheStore;
use Symfony\AI\Store\Bridge\Cache\StoreFactory as CacheStoreFactory;
use Symfony\AI\Store\Bridge\ChromaDb\Store as ChromaDbStore;
use Symfony\AI\Store\Bridge\ChromaDb\StoreFactory as ChromaDbStoreFactory;
use Symfony\AI\Store\Bridge\ClickHouse\Store as ClickhouseStore;
use Symfony\AI\Store\Bridge\ClickHouse\StoreFactory as ClickHouseStoreFactory;
use Symfony\AI\Store\Bridge\Cloudflare\Store as CloudflareStore;
use Symfony\AI\Store\Bridge\Cloudflare\StoreFactory as CloudflareStoreFactory;
use Symfony\AI\Store\Bridge\Doctrine\Dbal\Types\VectorType;
use Symfony\AI\Store\Bridge\Doctrine\EmbeddingListener;
use Symfony\AI\Store\Bridge\Doctrine\EntityEmbedder;
use Symfony\AI\Store\Bridge\Doctrine\EntityIndexer;
use Symfony\AI\Store\Bridge\Doctrine\Mirror\EntityRetriever;
use Symfony\AI\Store\Bridge\Doctrine\Mirror\MirrorListener;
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
use Symfony\AI\Store\Document\Filter\TextContainsFilter;
use Symfony\AI\Store\Document\Loader\InMemoryLoader;
use Symfony\AI\Store\Document\Transformer\TextTrimTransformer;
use Symfony\AI\Store\Document\Vectorizer;
use Symfony\AI\Store\Document\VectorizerInterface;
use Symfony\AI\Store\Indexer\ConfiguredSourceIndexer;
use Symfony\AI\Store\Indexer\DocumentIndexer;
use Symfony\AI\Store\Indexer\SourceIndexer;
use Symfony\AI\Store\IndexerInterface;
use Symfony\AI\Store\InMemory\Store as InMemoryStore;
use Symfony\AI\Store\ManagedStoreInterface;
use Symfony\AI\Store\RetrieverInterface;
use Symfony\AI\Store\StoreInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\Configuration;
use Symfony\Component\Config\Definition\Dumper\JsonSchemaDumper;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ResolveChildDefinitionsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Serializer;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class AiBundleTest extends TestCase
{
    public function testExtensionLoadDoesNotThrow()
    {
        $container = $this->buildContainer($this->getFullConfig());

        // Mock services that are used as platform create arguments, but should not be tested here or are not available.
        $container->set('event_dispatcher', $this->createMock(EventDispatcherInterface::class));
        $container->findDefinition('ai.platform.vertexai')->replaceArgument(3, $this->createMock(HttpClientInterface::class));

        $platforms = $container->findTaggedServiceIds('ai.platform');

        foreach (array_keys($platforms) as $platformId) {
            $def = $container->getDefinition($platformId);
            $factory = $def->getFactory();

            if (\is_array($factory)) {
                $method = new \ReflectionMethod($factory[0], $factory[1]);
                $this->assertGreaterThanOrEqual($method->getNumberOfRequiredParameters(), \count($def->getArguments()));
                $this->assertLessThanOrEqual($method->getNumberOfParameters(), \count($def->getArguments()));
            }

            try {
                $platformService = $container->get($platformId);
                $platformService->getModelCatalog();
            } catch (\Throwable $e) {
                $failureMessage = \sprintf(
                    'Failed to load platform service "%s" or call getModelCatalog(). '.
                    'Original error: %s (in %s:%d)',
                    $platformId,
                    $e->getMessage(),
                    $e->getFile(),
                    $e->getLine()
                );
                $this->fail($failureMessage);
            }
        }
    }

    public function testDataCollectorTagIncludesId()
    {
        $container = $this->buildContainer($this->getFullConfig());
        $definition = $container->getDefinition('ai.data_collector');
        $this->assertTrue($definition->hasTag('data_collector'));
        $this->assertSame([['id' => 'ai']], $definition->getTag('data_collector'));
    }

    public function testJobRunnerIsAvailableAsAServiceUsingTheApplicationClock()
    {
        $container = $this->buildContainer($this->getFullConfig());
        $definition = $container->getDefinition('ai.platform.job_runner');

        $this->assertSame(JobRunner::class, $definition->getClass());

        // Injected rather than defaulted, so a test can control how a job is waited for.
        $this->assertSame('clock', (string) $definition->getArgument(0));

        $this->assertSame('ai.platform.job_runner', (string) $container->getAlias(JobRunner::class));
    }

    public function testTemplateRendererListenerReceivesNormalizer()
    {
        $container = $this->buildContainer($this->getFullConfig());
        $definition = $container->getDefinition('ai.platform.template_renderer_listener');

        $this->assertTrue($definition->hasTag('kernel.event_subscriber'));

        $arguments = $definition->getArguments();
        $this->assertCount(2, $arguments);
        $this->assertSame('ai.platform.template_renderer_registry', (string) $arguments[0]);

        // Without a normalizer the listener rejects object template vars, which makes
        // `template_options.normalizer_context` unusable.
        $this->assertSame('serializer', (string) $arguments[1]);
    }

    public function testValidatorSubscriberReceivesTheViolationFormatter()
    {
        $container = $this->buildContainer($this->getFullConfig());

        $formatter = $container->getDefinition('ai.platform.structured_output.violation_formatter');
        $this->assertSame(ViolationFormatter::class, $formatter->getClass());
        $this->assertSame('translator', (string) $formatter->getArgument(1));
        $this->assertSame('ai.platform.structured_output.violation_formatter', (string) $container->getAlias(ViolationFormatterInterface::class));

        $subscriber = $container->getDefinition('ai.platform.structured_output.validator_subscriber');
        $this->assertSame('ai.platform.structured_output.violation_formatter', (string) $subscriber->getArgument(2));
    }

    public function testStoreCommandsArentDefinedWithoutStore()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.command.setup_store'));
        $this->assertFalse($container->hasDefinition('ai.command.drop_store'));
        $this->assertFalse($container->hasDefinition('ai.command.clear_store'));
        $removedIds = $container->getRemovedIds();
        $this->assertArrayHasKey('ai.command.setup_store', $removedIds);
        $this->assertArrayHasKey('ai.command.drop_store', $removedIds);
        $this->assertArrayHasKey('ai.command.clear_store', $removedIds);
        $this->assertArrayHasKey('ai.command.setup_message_store', $removedIds);
        $this->assertArrayHasKey('ai.command.drop_message_store', $removedIds);
    }

    public function testMessageStoreCommandsArentDefinedWithoutMessageStore()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.command.setup_message_store'));
        $this->assertFalse($container->hasDefinition('ai.command.drop_message_store'));
        $removedIds = $container->getRemovedIds();
        $this->assertArrayHasKey('ai.command.setup_store', $removedIds);
        $this->assertArrayHasKey('ai.command.drop_store', $removedIds);
        $this->assertArrayHasKey('ai.command.setup_message_store', $removedIds);
        $this->assertArrayHasKey('ai.command.drop_message_store', $removedIds);
    }

    public function testStoreCommandsAreDefined()
    {
        $container = $this->buildContainer($this->getFullConfig());

        $this->assertTrue($container->hasDefinition('ai.command.setup_store'));

        $setupStoreCommandDefinition = $container->getDefinition('ai.command.setup_store');
        $this->assertCount(1, $setupStoreCommandDefinition->getArguments());
        $this->assertArrayHasKey('console.command', $setupStoreCommandDefinition->getTags());

        $this->assertTrue($container->hasDefinition('ai.command.drop_store'));

        $dropStoreCommandDefinition = $container->getDefinition('ai.command.drop_store');
        $this->assertCount(1, $dropStoreCommandDefinition->getArguments());
        $this->assertArrayHasKey('console.command', $dropStoreCommandDefinition->getTags());

        $this->assertTrue($container->hasDefinition('ai.command.clear_store'));

        $clearStoreCommandDefinition = $container->getDefinition('ai.command.clear_store');
        $this->assertCount(1, $clearStoreCommandDefinition->getArguments());
        $this->assertArrayHasKey('console.command', $clearStoreCommandDefinition->getTags());
    }

    public function testMessageStoreCommandsAreDefined()
    {
        $container = $this->buildContainer($this->getFullConfig());

        $this->assertTrue($container->hasDefinition('ai.command.setup_message_store'));

        $setupStoreCommandDefinition = $container->getDefinition('ai.command.setup_message_store');
        $this->assertCount(1, $setupStoreCommandDefinition->getArguments());
        $this->assertArrayHasKey('console.command', $setupStoreCommandDefinition->getTags());

        $this->assertTrue($container->hasDefinition('ai.command.drop_message_store'));

        $dropStoreCommandDefinition = $container->getDefinition('ai.command.drop_message_store');
        $this->assertCount(1, $dropStoreCommandDefinition->getArguments());
        $this->assertArrayHasKey('console.command', $dropStoreCommandDefinition->getTags());
    }

    public function testMessageBagNormalizerIsRegistered()
    {
        $container = $this->buildContainer($this->getFullConfig());

        $this->assertTrue($container->hasDefinition('ai.platform.message_normalizer'));
        $this->assertTrue($container->hasDefinition('ai.platform.message_bag_normalizer'));
        $this->assertTrue($container->hasDefinition('ai.agent.source_collection_normalizer'));
    }

    public function testModelOverrideInputProcessorIsAppliedToEveryAgent()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'dispatcher' => ['model' => 'gpt-4o-mini'],
                    'technical' => ['model' => 'gpt-4'],
                    'general' => ['model' => 'gpt-4'],
                ],
                'multi_agent' => [
                    'support' => [
                        'orchestrator' => 'dispatcher',
                        'fallback' => 'general',
                        'handoffs' => [
                            'technical' => ['code', 'debug'],
                        ],
                    ],
                ],
            ],
        ]);

        (new ProcessorCompilerPass())->process($container);

        $this->assertSame('ai.agent.general', (string) $container->getDefinition('ai.multi_agent.support')->getArgument(2));

        foreach (['ai.agent.dispatcher', 'ai.agent.technical', 'ai.agent.general'] as $agentId) {
            $inputProcessors = \array_map('strval', $container->getDefinition($agentId)->getArgument(2));

            $this->assertContains('ai.agent.model_override_input_processor', $inputProcessors);
        }
    }

    public function testResponseFormatFactoryServiceIsRegistered()
    {
        $container = $this->buildContainer($this->getFullConfig());

        $this->assertTrue($container->hasDefinition('ai.platform.response_format_factory'));
    }

    public function testInjectionAgentAliasIsRegistered()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasAlias(AgentInterface::class));
        $this->assertTrue($container->hasAlias(AgentInterface::class.' $myAgent'));
    }

    public function testInjectionStoreAliasIsRegistered()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'main' => [
                            'strategy' => 'cosine',
                        ],
                        'secondary_with_custom_strategy' => [
                            'strategy' => 'manhattan',
                        ],
                    ],
                    'weaviate' => [
                        'secondary' => [
                            'endpoint' => 'http://localhost:8080',
                            'api_key' => 'bar',
                            'collection' => 'my_weaviate_collection',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertSame('ai.store.memory.main', (string) $container->getAlias(StoreInterface::class.' $main'));
        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $secondary_with_custom_strategy'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $secondaryWithCustomStrategy'));
        $this->assertSame('ai.store.weaviate.secondary', (string) $container->getAlias(StoreInterface::class.' $secondary'));
        $this->assertFalse($container->hasAlias(StoreInterface::class.' $memoryMain'));
        $this->assertFalse($container->hasAlias(StoreInterface::class.' $weaviateSecondary'));
    }

    public function testInjectionMessageStoreAliasIsRegistered()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'memory' => [
                        'main' => [],
                    ],
                    'session' => [
                        'session' => [
                            'identifier' => 'session',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasAlias(MessageStoreInterface::class.' $main'));
        $this->assertTrue($container->hasAlias(MessageStoreInterface::class.' $session'));
        $this->assertFalse($container->hasAlias(MessageStoreInterface::class.' $memoryMain'));
    }

    public function testAgentContinuesConversationsInItsMessageStore()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'message_store' => 'ai.message_store.memory.main',
                    ],
                ],
                'message_store' => [
                    'memory' => [
                        'main' => [],
                    ],
                ],
            ],
        ]);

        $messageStore = $container->getDefinition('ai.agent.my_agent')->getArgument(11);
        $this->assertInstanceOf(Reference::class, $messageStore);
        $this->assertSame('ai.message_store.memory.main', (string) $messageStore);
        $this->assertSame(InMemoryMessageStore::class, $container->getDefinition('ai.message_store.memory.main')->getClass());
    }

    public function testAgentHasTag()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                    ],
                ],
            ],
        ]);

        $this->assertArrayHasKey('ai.agent.my_agent', $container->findTaggedServiceIds('ai.agent'));
    }

    public function testAgentNameIsSetFromConfigKey()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_custom_agent' => [
                        'model' => 'gpt-4',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.agent.my_custom_agent'));

        $agentDefinition = $container->getDefinition('ai.agent.my_custom_agent');
        $arguments = $agentDefinition->getArguments();

        // The name argument should be the config key as agent name
        $this->assertSame('my_custom_agent', $arguments[4]);

        // Check that the tag uses the config key as name
        $tags = $agentDefinition->getTag('ai.agent');
        $this->assertNotEmpty($tags, 'Agent should have ai.agent tag');
        $this->assertSame('my_custom_agent', $tags[0]['name'], 'Agent tag should use config key as name');
    }

    #[TestWith([true], 'enabled')]
    #[TestWith([false], 'disabled')]
    public function testFaultTolerantAgentSpecificToolbox(bool $enabled)
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => [
                            ['service' => 'some_service', 'description' => 'Some tool'],
                        ],
                        'fault_tolerant_toolbox' => $enabled,
                    ],
                ],
            ],
        ]);

        $this->assertSame($enabled, $container->hasDefinition('ai.fault_tolerant_toolbox.my_agent'));
    }

    #[TestWith([true], 'enabled')]
    #[TestWith([false], 'disabled')]
    public function testFaultTolerantDefaultToolbox(bool $enabled)
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => true,
                        'fault_tolerant_toolbox' => $enabled,
                    ],
                ],
            ],
        ]);

        $this->assertSame($enabled, $container->hasDefinition('ai.fault_tolerant_toolbox.my_agent'));
    }

    public function testAgentsCanBeRegisteredAsTools()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'main_agent' => [
                        'model' => 'gpt-4',
                        'tools' => [
                            ['agent' => 'another_agent', 'description' => 'Agent tool with implicit name'],
                            ['agent' => 'another_agent', 'name' => 'another_agent_instance', 'description' => 'Agent tool with explicit name'],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.toolbox.main_agent.subagent.another_agent'));
        $this->assertTrue($container->hasDefinition('ai.toolbox.main_agent.subagent.another_agent_instance'));
    }

    public function testAgentsAsToolsCannotDefineService()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'main_agent' => [
                        'model' => 'gpt-4',
                        'tools' => [['agent' => 'another_agent', 'service' => 'foo_bar', 'description' => 'Agent with service']],
                    ],
                ],
            ],
        ]);
    }

    public function testMcpServersWireToolsetsAndToolboxesIntoAChain()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'research' => [
                        'model' => 'gpt-4o-mini',
                        'tools' => [
                            ['mcp_server' => 'filesystem.local'],
                            ['mcp_server' => 'web.search', 'prefix' => 'web__'],
                        ],
                    ],
                ],
            ],
        ]);

        $localToolset = $container->getDefinition('ai.toolbox.research.mcp_toolset.filesystem.local');
        $this->assertSame(ConnectionToolset::class, $localToolset->getClass());
        $this->assertSame('mcp.client.filesystem.server.local', (string) $localToolset->getArgument(0));

        $localToolbox = $container->getDefinition('ai.toolbox.research.mcp.filesystem.local');
        $this->assertSame(McpToolbox::class, $localToolbox->getClass());
        $this->assertSame('ai.toolbox.research.mcp_toolset.filesystem.local', (string) $localToolbox->getArgument(0));
        $this->assertNull($localToolbox->getArgument(1));
        $this->assertSame([['method' => 'reset']], $localToolbox->getTag('kernel.reset'));

        $searchToolset = $container->getDefinition('ai.toolbox.research.mcp_toolset.web.search');
        $this->assertSame('mcp.client.web.server.search', (string) $searchToolset->getArgument(0));
        $this->assertSame('web__', $container->getDefinition('ai.toolbox.research.mcp.web.search')->getArgument(1));

        $toolboxDefinition = $container->getDefinition('ai.toolbox.research');
        $this->assertSame(ChainToolbox::class, $toolboxDefinition->getClass());
        $this->assertTrue($toolboxDefinition->hasTag('ai.toolbox'));

        $chained = $toolboxDefinition->getArgument(0);
        $this->assertInstanceOf(IteratorArgument::class, $chained);
        $this->assertSame(
            ['ai.toolbox.research.local', 'ai.toolbox.research.mcp.filesystem.local.deferred', 'ai.toolbox.research.mcp.web.search.deferred'],
            \array_map(static fn ($reference) => (string) $reference, $chained->getValues()),
        );

        // The agent reaches every MCP toolbox through the deferred wrapper the profiler reads from.
        $deferred = $container->getDefinition('ai.toolbox.research.mcp.filesystem.local.deferred');
        $this->assertSame(DeferredToolbox::class, $deferred->getClass());
        $this->assertSame('ai.toolbox.research.mcp.filesystem.local', (string) $deferred->getArgument(0));
        $this->assertTrue($deferred->hasTag('ai.profiler_toolbox'));
    }

    public function testMcpServerReferenceWithoutServerNameThrows()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid MCP server reference, expected the "<client>.<server>" format.');

        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'research' => [
                        'model' => 'gpt-4o-mini',
                        'tools' => [['mcp_server' => 'filesystem']],
                    ],
                ],
            ],
        ]);
    }

    public function testPrefixWithoutMcpServerThrows()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "prefix" option is only supported together with "mcp_server".');

        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'research' => [
                        'model' => 'gpt-4o-mini',
                        'tools' => [['service' => 'app.tool', 'prefix' => 'nope_']],
                    ],
                ],
            ],
        ]);
    }

    public function testEmptyPrefixExposesTheRemoteToolNamesUnchanged()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'research' => [
                        'model' => 'gpt-4o-mini',
                        'tools' => [['mcp_server' => 'filesystem.local', 'prefix' => '']],
                    ],
                ],
            ],
        ]);

        $this->assertSame('', $container->getDefinition('ai.toolbox.research.mcp.filesystem.local')->getArgument(1));
    }

    public function testAListOfOnlyMcpServersInjectsNoTaggedTools()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'research' => [
                        'model' => 'gpt-4o-mini',
                        'tools' => [['mcp_server' => 'filesystem.local']],
                    ],
                ],
            ],
        ]);

        $localToolbox = $container->getDefinition('ai.toolbox.research.local');
        $this->assertInstanceOf(ChildDefinition::class, $localToolbox);
        $this->assertSame('ai.toolbox.abstract', $localToolbox->getParent());
        $this->assertFalse($localToolbox->hasTag('ai.toolbox'));

        (new ResolveChildDefinitionsPass())->process($container);

        $this->assertSame([], $container->getDefinition('ai.toolbox.research.local')->getArgument(0));
    }

    public function testEnablingToolsWithoutAListStillInjectsEveryTaggedTool()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'research' => [
                        'model' => 'gpt-4o-mini',
                        'tools' => true,
                    ],
                ],
            ],
        ]);

        (new ResolveChildDefinitionsPass())->process($container);

        $tools = $container->getDefinition('ai.toolbox.research')->getArgument(0);
        $this->assertInstanceOf(TaggedIteratorArgument::class, $tools);
        $this->assertSame('ai.tool', $tools->getTag());
    }

    public function testTheJsonSchemaAcceptsAListOfTools()
    {
        if (!class_exists(JsonSchemaDumper::class)) {
            $this->markTestSkipped('The JSON schema of the configuration needs symfony/config 8.2 or higher.');
        }

        $tree = (new Configuration(new AiBundle(), new ContainerBuilder(), 'ai'))->getConfigTreeBuilder()->buildTree();
        $this->assertInstanceOf(ArrayNode::class, $tree);
        $agents = $tree->getChildren()['agent'];
        $this->assertInstanceOf(PrototypedArrayNode::class, $agents);
        $agent = $agents->getPrototype();
        $this->assertInstanceOf(ArrayNode::class, $agent);

        $schema = (new JsonSchemaDumper())->dumpNode($agent->getChildren()['tools']);

        $lists = array_filter($schema['anyOf'] ?? [], static fn (array $alternative): bool => str_starts_with($alternative['$ref'] ?? '', '#/$defs/types/array'));
        $this->assertCount(1, $lists, json_encode($schema));
    }

    public function testMcpToolboxesSitNextToAnExplicitToolList()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'research' => [
                        'model' => 'gpt-4o-mini',
                        'tools' => [
                            'app.explicit_tool',
                            ['mcp_server' => 'filesystem.local'],
                        ],
                    ],
                ],
            ],
        ]);

        $tools = $container->getDefinition('ai.toolbox.research.local')->getArgument(0);
        $this->assertSame(['app.explicit_tool'], \array_map(static fn ($reference) => (string) $reference, $tools));

        $chained = $container->getDefinition('ai.toolbox.research')->getArgument(0);
        $this->assertSame(
            ['ai.toolbox.research.local', 'ai.toolbox.research.mcp.filesystem.local.deferred'],
            \array_map(static fn ($reference) => (string) $reference, $chained->getValues()),
        );
    }

    public function testToolboxWithoutMcpServersIsNotChained()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'research' => [
                        'model' => 'gpt-4o-mini',
                        'tools' => ['app.explicit_tool'],
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.toolbox.research.local'));
        $this->assertTrue($container->getDefinition('ai.toolbox.research')->hasTag('ai.toolbox'));
    }

    public function testAzureStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'azuresearch' => [
                        'my_azuresearch_store' => [
                            'endpoint' => 'https://mysearch.search.windows.net',
                            'api_key' => 'azure_search_key',
                            'index_name' => 'my-documents',
                            'api_version' => '2023-11-01',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.azuresearch.my_azuresearch_store'));

        $definition = $container->getDefinition('ai.store.azuresearch.my_azuresearch_store');
        $this->assertSame([AzureSearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(AzureStore::class, $definition->getClass());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(6, $definition->getArguments());
        $this->assertSame('my-documents', (string) $definition->getArgument(0));
        $this->assertSame('vector', $definition->getArgument(1));
        $this->assertSame('https://mysearch.search.windows.net', $definition->getArgument(2));
        $this->assertSame('azure_search_key', $definition->getArgument(3));
        $this->assertSame('2023-11-01', $definition->getArgument(4));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(5));
        $this->assertSame('http_client', (string) $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => StoreInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_azuresearch_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myAzuresearchStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        // Custom vector field
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'azuresearch' => [
                        'my_azuresearch_store' => [
                            'endpoint' => 'https://mysearch.search.windows.net',
                            'api_key' => 'azure_search_key',
                            'index_name' => 'my-documents',
                            'api_version' => '2023-11-01',
                            'vector_field' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.azuresearch.my_azuresearch_store'));

        $definition = $container->getDefinition('ai.store.azuresearch.my_azuresearch_store');
        $this->assertSame([AzureSearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(AzureStore::class, $definition->getClass());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(6, $definition->getArguments());
        $this->assertSame('my-documents', (string) $definition->getArgument(0));
        $this->assertSame('foo', $definition->getArgument(1));
        $this->assertSame('https://mysearch.search.windows.net', $definition->getArgument(2));
        $this->assertSame('azure_search_key', $definition->getArgument(3));
        $this->assertSame('2023-11-01', $definition->getArgument(4));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(5));
        $this->assertSame('http_client', (string) $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => StoreInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_azuresearch_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myAzuresearchStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        // Scoped HttpClient
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'azuresearch' => [
                        'my_azuresearch_store' => [
                            'http_client' => 'scoped_http_client',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.azuresearch.my_azuresearch_store'));

        $definition = $container->getDefinition('ai.store.azuresearch.my_azuresearch_store');
        $this->assertSame([AzureSearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(AzureStore::class, $definition->getClass());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(6, $definition->getArguments());
        $this->assertSame('my_azuresearch_store', (string) $definition->getArgument(0));
        $this->assertSame('vector', $definition->getArgument(1));
        $this->assertNull($definition->getArgument(2));
        $this->assertNull($definition->getArgument(3));
        $this->assertNull($definition->getArgument(4));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(5));
        $this->assertSame('scoped_http_client', (string) $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => StoreInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_azuresearch_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myAzuresearchStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testCacheStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'cache' => [
                        'my_cache_store' => [
                            'service' => 'cache.system',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.cache.my_cache_store'));
        $this->assertFalse($container->hasDefinition('ai.store.distance_calculator.my_cache_store'));

        $definition = $container->getDefinition('ai.store.cache.my_cache_store');
        $this->assertSame([CacheStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(CacheStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(3, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('cache.system', (string) $definition->getArgument(0));
        $this->assertSame('my_cache_store', $definition->getArgument(1));
        $this->assertSame('cosine', $definition->getArgument(2));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_cache_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myCacheStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        // Custom cache key
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'cache' => [
                        'my_cache_store_with_custom_key' => [
                            'service' => 'cache.system',
                            'cache_key' => 'random',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.cache.my_cache_store_with_custom_key'));
        $this->assertFalse($container->hasDefinition('ai.store.distance_calculator.my_cache_store_with_custom_key'));

        $definition = $container->getDefinition('ai.store.cache.my_cache_store_with_custom_key');
        $this->assertSame([CacheStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(CacheStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(3, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('cache.system', (string) $definition->getArgument(0));
        $this->assertSame('random', $definition->getArgument(1));
        $this->assertSame('cosine', $definition->getArgument(2));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myCacheStoreWithCustomKey'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        // Custom strategy
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'cache' => [
                        'my_cache_store_with_custom_strategy' => [
                            'service' => 'cache.system',
                            'strategy' => 'chebyshev',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.cache.my_cache_store_with_custom_strategy'));
        $this->assertFalse($container->hasDefinition('ai.store.distance_calculator.my_cache_store_with_custom_strategy'));

        $definition = $container->getDefinition('ai.store.cache.my_cache_store_with_custom_strategy');
        $this->assertSame([CacheStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(CacheStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(3, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('cache.system', (string) $definition->getArgument(0));
        $this->assertSame('my_cache_store_with_custom_strategy', $definition->getArgument(1));
        $this->assertSame('chebyshev', $definition->getArgument(2));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myCacheStoreWithCustomStrategy'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        // Custom cache key and strategy
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'cache' => [
                        'my_cache_store_with_custom_strategy_and_custom_key' => [
                            'service' => 'cache.system',
                            'cache_key' => 'random',
                            'strategy' => 'chebyshev',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.cache.my_cache_store_with_custom_strategy_and_custom_key'));
        $this->assertFalse($container->hasDefinition('ai.store.distance_calculator.my_cache_store_with_custom_strategy_and_custom_key'));

        $definition = $container->getDefinition('ai.store.cache.my_cache_store_with_custom_strategy_and_custom_key');
        $this->assertSame([CacheStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(CacheStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(3, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('cache.system', (string) $definition->getArgument(0));
        $this->assertSame('random', $definition->getArgument(1));
        $this->assertSame('chebyshev', $definition->getArgument(2));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myCacheStoreWithCustomStrategyAndCustomKey'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testChromaDbStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'chromadb' => [
                        'my_chromadb_store' => [
                            'collection' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.chromadb.my_chromadb_store'));

        $definition = $container->getDefinition('ai.store.chromadb.my_chromadb_store');
        $this->assertSame([ChromaDbStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(ChromaDbStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(3, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame(Client::class, (string) $definition->getArgument(0));
        $this->assertSame('foo', (string) $definition->getArgument(1));
        $this->assertNull($definition->getArgument(2));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myChromadbStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        // Custom client
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'chromadb' => [
                        'my_chromadb_store_with_custom_client' => [
                            'client' => 'bar',
                            'collection' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.chromadb.my_chromadb_store_with_custom_client'));

        $definition = $container->getDefinition('ai.store.chromadb.my_chromadb_store_with_custom_client');
        $this->assertSame([ChromaDbStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(ChromaDbStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(3, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('bar', (string) $definition->getArgument(0));
        $this->assertSame('foo', (string) $definition->getArgument(1));
        $this->assertNull($definition->getArgument(2));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myChromadbStoreWithCustomClient'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        // Empty collection name
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'chromadb' => [
                        'my_chromadb_store' => [],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.chromadb.my_chromadb_store'));

        $definition = $container->getDefinition('ai.store.chromadb.my_chromadb_store');
        $this->assertSame([ChromaDbStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(ChromaDbStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(3, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame(Client::class, (string) $definition->getArgument(0));
        $this->assertSame('my_chromadb_store', (string) $definition->getArgument(1));
        $this->assertNull($definition->getArgument(2));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myChromadbStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testChromaDbStoreCanBeConfiguredWithEmbeddingFunction()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'chromadb' => [
                        'my_chromadb_store' => [
                            'collection' => 'foo',
                            'embedding_function' => 'app.chromadb.embedding_function',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.chromadb.my_chromadb_store');

        $this->assertCount(3, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('app.chromadb.embedding_function', (string) $definition->getArgument(2));
    }

    #[TestDox('Configuring only one store type does not require packages for other store types')]
    public function testConfiguringOnlyOneStoreTypeDoesNotRequireOtherStorePackages()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'chromadb' => [
                        'my_store' => [
                            'collection' => 'test_collection',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.chromadb.my_store'));
        $this->assertFalse($container->hasDefinition('ai.store.azuresearch.my_store'));
    }

    public function testClickhouseStoreWithCustomHttpClientCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'clickhouse' => [
                        'my_clickhouse_store' => [
                            'http_client' => 'clickhouse.http_client',
                            'database' => 'my_db',
                            'table' => 'my_table',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.clickhouse.my_clickhouse_store'));

        $definition = $container->getDefinition('ai.store.clickhouse.my_clickhouse_store');
        $this->assertSame([ClickHouseStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(ClickhouseStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(4, $definition->getArguments());
        $this->assertSame('my_db', $definition->getArgument(0));
        $this->assertSame('my_table', $definition->getArgument(1));
        $this->assertNull($definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('clickhouse.http_client', (string) $definition->getArgument(3));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_clickhouse_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myClickhouseStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testClickhouseStoreWithCustomDsnCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'clickhouse' => [
                        'my_clickhouse_store' => [
                            'dsn' => 'http://foo:bar@1.2.3.4:9999',
                            'database' => 'my_db',
                            'table' => 'my_table',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.clickhouse.my_clickhouse_store'));

        $definition = $container->getDefinition('ai.store.clickhouse.my_clickhouse_store');
        $this->assertSame([ClickHouseStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(ClickhouseStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(4, $definition->getArguments());
        $this->assertSame('my_db', $definition->getArgument(0));
        $this->assertSame('my_table', $definition->getArgument(1));
        $this->assertSame('http://foo:bar@1.2.3.4:9999', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('http_client', (string) $definition->getArgument(3));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_clickhouse_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myClickhouseStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testClickhouseStoreWithCustomHttpClientAndDsnCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'clickhouse' => [
                        'my_clickhouse_store' => [
                            'dsn' => 'http://foo:bar@1.2.3.4:9999',
                            'http_client' => 'clickhouse.http_client',
                            'database' => 'my_db',
                            'table' => 'my_table',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.clickhouse.my_clickhouse_store');
        $this->assertSame([ClickHouseStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(ClickhouseStore::class, $definition->getClass());

        $this->assertSame('http://foo:bar@1.2.3.4:9999', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('clickhouse.http_client', (string) $definition->getArgument(3));
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('provideInvalidHttpStoreConfigurations')]
    public function testHttpStoreWithInvalidEndpointConfigurationThrowsException(string $type, array $config, string $message)
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->buildContainer([
            'ai' => [
                'store' => [
                    $type => [
                        'my_store' => $config,
                    ],
                ],
            ],
        ]);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function provideInvalidHttpStoreConfigurations(): iterable
    {
        yield 'clickhouse without dsn and http_client' => ['clickhouse', ['database' => 'my_db', 'table' => 'my_table'], 'Either "dsn" or "http_client" must be configured.'];
        yield 'elasticsearch without endpoint and http_client' => ['elasticsearch', [], 'Either "endpoint" or "http_client" must be configured.'];
        yield 'manticoresearch without endpoint and http_client' => ['manticoresearch', [], 'Either "endpoint" or "http_client" must be configured.'];
        yield 'milvus without endpoint and http_client' => ['milvus', ['collection' => 'my_collection'], 'Either "endpoint" or "http_client" must be configured.'];
        yield 'milvus with api_key but without endpoint' => ['milvus', ['collection' => 'my_collection', 'http_client' => 'milvus.http_client', 'api_key' => 'foo'], 'The "api_key" requires an "endpoint"'];
        yield 'neo4j without endpoint and http_client' => ['neo4j', ['vector_index_name' => 'my_index', 'node_name' => 'my_node'], 'Either "endpoint" or "http_client" must be configured.'];
        yield 'neo4j with credentials but without endpoint' => ['neo4j', ['vector_index_name' => 'my_index', 'node_name' => 'my_node', 'http_client' => 'neo4j.http_client', 'username' => 'neo4j', 'password' => 'secret'], 'The "username" and "password" require an "endpoint"'];
        yield 'neo4j with password but without username' => ['neo4j', ['vector_index_name' => 'my_index', 'node_name' => 'my_node', 'endpoint' => 'http://127.0.0.1:7474', 'password' => 'secret'], 'The "password" requires a "username".'];
        yield 'opensearch without endpoint and http_client' => ['opensearch', [], 'Either "endpoint" or "http_client" must be configured.'];
        yield 'supabase without url and http_client' => ['supabase', [], 'Either "url" or "http_client" must be configured.'];
        yield 'supabase with api_key but without url' => ['supabase', ['http_client' => 'supabase.http_client', 'api_key' => 'foo'], 'The "api_key" requires a "url"'];
    }

    public function testCloudflareStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'cloudflare' => [
                        'my_cloudflare_store' => [
                            'account_id' => 'foo',
                            'api_key' => 'bar',
                            'index_name' => 'random',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.cloudflare.my_cloudflare_store'));

        $definition = $container->getDefinition('ai.store.cloudflare.my_cloudflare_store');
        $this->assertSame([CloudflareStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(CloudflareStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());
        $this->assertSame('random', $definition->getArgument(0));
        $this->assertSame('foo', $definition->getArgument(1));
        $this->assertSame('bar', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('http_client', (string) $definition->getArgument(3));
        $this->assertSame(1536, $definition->getArgument(4));
        $this->assertSame('cosine', $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_cloudflare_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myCloudflareStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        // Custom index
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'cloudflare' => [
                        'my_cloudflare_store' => [
                            'account_id' => 'foo',
                            'api_key' => 'bar',
                            'index_name' => 'random',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.cloudflare.my_cloudflare_store'));

        $definition = $container->getDefinition('ai.store.cloudflare.my_cloudflare_store');
        $this->assertSame([CloudflareStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(CloudflareStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());
        $this->assertSame('random', $definition->getArgument(0));
        $this->assertSame('foo', $definition->getArgument(1));
        $this->assertSame('bar', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('http_client', (string) $definition->getArgument(3));
        $this->assertSame(1536, $definition->getArgument(4));
        $this->assertSame('cosine', $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_cloudflare_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myCloudflareStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        // Custom dimensions
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'cloudflare' => [
                        'my_cloudflare_store' => [
                            'account_id' => 'foo',
                            'api_key' => 'bar',
                            'dimensions' => 768,
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.cloudflare.my_cloudflare_store'));

        $definition = $container->getDefinition('ai.store.cloudflare.my_cloudflare_store');
        $this->assertSame([CloudflareStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(CloudflareStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());
        $this->assertSame('my_cloudflare_store', $definition->getArgument(0));
        $this->assertSame('foo', $definition->getArgument(1));
        $this->assertSame('bar', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('http_client', (string) $definition->getArgument(3));
        $this->assertSame(768, $definition->getArgument(4));
        $this->assertSame('cosine', $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_cloudflare_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myCloudflareStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        // Custom endpoint
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'cloudflare' => [
                        'my_cloudflare_store' => [
                            'account_id' => 'foo',
                            'api_key' => 'bar',
                            'dimensions' => 1536,
                            'metric' => 'cosine',
                            'endpoint' => 'https://api.cloudflare.com/client/v5/accounts',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.cloudflare.my_cloudflare_store'));

        $definition = $container->getDefinition('ai.store.cloudflare.my_cloudflare_store');
        $this->assertSame([CloudflareStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(CloudflareStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(7, $definition->getArguments());
        $this->assertSame('my_cloudflare_store', $definition->getArgument(0));
        $this->assertSame('foo', $definition->getArgument(1));
        $this->assertSame('bar', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('http_client', (string) $definition->getArgument(3));
        $this->assertSame(1536, $definition->getArgument(4));
        $this->assertSame('cosine', $definition->getArgument(5));
        $this->assertSame('https://api.cloudflare.com/client/v5/accounts', $definition->getArgument(6));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_cloudflare_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myCloudflareStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        // Custom HttpClient
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'cloudflare' => [
                        'my_cloudflare_store' => [
                            'http_client' => 'my.scoped_http_client',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.cloudflare.my_cloudflare_store');
        $this->assertSame([CloudflareStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(CloudflareStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());
        $this->assertSame('my_cloudflare_store', $definition->getArgument(0));
        $this->assertNull($definition->getArgument(1));
        $this->assertNull($definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('my.scoped_http_client', (string) $definition->getArgument(3));
        $this->assertSame(1536, $definition->getArgument(4));
        $this->assertSame('cosine', $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_cloudflare_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myCloudflareStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testElasticsearchStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'elasticsearch' => [
                        'my_elasticsearch_store' => [
                            'endpoint' => 'http://127.0.0.1:9200',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.elasticsearch.my_elasticsearch_store'));

        $definition = $container->getDefinition('ai.store.elasticsearch.my_elasticsearch_store');
        $this->assertSame([ElasticsearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(ElasticsearchStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());
        $this->assertSame('my_elasticsearch_store', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:9200', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertSame('_vectors', $definition->getArgument(3));
        $this->assertSame(1536, $definition->getArgument(4));
        $this->assertSame('cosine', $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_elasticsearch_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myElasticsearchStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testElasticsearchStoreWithCustomIndexCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'elasticsearch' => [
                        'my_elasticsearch_store' => [
                            'endpoint' => 'http://127.0.0.1:9200',
                            'index_name' => 'foo',
                            'vectors_field' => 'embedding',
                            'dimensions' => 768,
                            'metric' => 'dot_product',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.elasticsearch.my_elasticsearch_store');
        $this->assertSame([ElasticsearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(ElasticsearchStore::class, $definition->getClass());

        $this->assertSame('foo', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:9200', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertSame('embedding', $definition->getArgument(3));
        $this->assertSame(768, $definition->getArgument(4));
        $this->assertSame('dot_product', $definition->getArgument(5));
    }

    public function testElasticsearchStoreWithCustomHttpClientCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'elasticsearch' => [
                        'my_elasticsearch_store' => [
                            'endpoint' => 'http://127.0.0.1:9200',
                            'http_client' => 'my.scoped_http_client',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.elasticsearch.my_elasticsearch_store');
        $this->assertSame([ElasticsearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(ElasticsearchStore::class, $definition->getClass());

        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('my.scoped_http_client', (string) $definition->getArgument(2));
    }

    public function testManticoreSearchStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'manticoresearch' => [
                        'my_manticoresearch_store' => [
                            'endpoint' => 'http://127.0.0.1:9306',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.manticoresearch.my_manticoresearch_store'));

        $definition = $container->getDefinition('ai.store.manticoresearch.my_manticoresearch_store');
        $this->assertSame([ManticoreSearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(ManticoreSearchStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(7, $definition->getArguments());
        $this->assertSame('my_manticoresearch_store', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:9306', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertSame('_vectors', $definition->getArgument(3));
        $this->assertSame('hnsw', $definition->getArgument(4));
        $this->assertSame('cosine', $definition->getArgument(5));
        $this->assertSame(1536, $definition->getArgument(6));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_manticoresearch_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myManticoresearchStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testManticoreSearchStoreWithCustomTableCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'manticoresearch' => [
                        'my_manticoresearch_store' => [
                            'endpoint' => 'http://127.0.0.1:9306',
                            'table' => 'test',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.manticoresearch.my_manticoresearch_store'));

        $definition = $container->getDefinition('ai.store.manticoresearch.my_manticoresearch_store');
        $this->assertSame([ManticoreSearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(ManticoreSearchStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(7, $definition->getArguments());
        $this->assertSame('test', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:9306', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertSame('_vectors', $definition->getArgument(3));
        $this->assertSame('hnsw', $definition->getArgument(4));
        $this->assertSame('cosine', $definition->getArgument(5));
        $this->assertSame(1536, $definition->getArgument(6));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_manticoresearch_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myManticoresearchStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testManticoreSearchStoreWithCustomFieldCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'manticoresearch' => [
                        'my_manticoresearch_store' => [
                            'endpoint' => 'http://127.0.0.1:9306',
                            'field' => '_foo',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.manticoresearch.my_manticoresearch_store'));

        $definition = $container->getDefinition('ai.store.manticoresearch.my_manticoresearch_store');
        $this->assertSame([ManticoreSearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(ManticoreSearchStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(7, $definition->getArguments());
        $this->assertSame('my_manticoresearch_store', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:9306', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertSame('_foo', $definition->getArgument(3));
        $this->assertSame('hnsw', $definition->getArgument(4));
        $this->assertSame('cosine', $definition->getArgument(5));
        $this->assertSame(1536, $definition->getArgument(6));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_manticoresearch_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myManticoresearchStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testManticoreSearchStoreWithCustomDimensionsCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'manticoresearch' => [
                        'my_manticoresearch_store' => [
                            'endpoint' => 'http://127.0.0.1:9306',
                            'dimensions' => 768,
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.manticoresearch.my_manticoresearch_store'));

        $definition = $container->getDefinition('ai.store.manticoresearch.my_manticoresearch_store');
        $this->assertSame([ManticoreSearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(ManticoreSearchStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(7, $definition->getArguments());
        $this->assertSame('my_manticoresearch_store', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:9306', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertSame('_vectors', $definition->getArgument(3));
        $this->assertSame('hnsw', $definition->getArgument(4));
        $this->assertSame('cosine', $definition->getArgument(5));
        $this->assertSame(768, $definition->getArgument(6));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_manticoresearch_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myManticoresearchStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testManticoreSearchStoreWithQuantizationCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'manticoresearch' => [
                        'my_manticoresearch_store' => [
                            'endpoint' => 'http://127.0.0.1:9306',
                            'field' => 'foo_vector',
                            'type' => 'hnsw',
                            'metric' => 'cosine',
                            'dimensions' => 768,
                            'quantization' => '1bit',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.manticoresearch.my_manticoresearch_store'));

        $definition = $container->getDefinition('ai.store.manticoresearch.my_manticoresearch_store');
        $this->assertSame([ManticoreSearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(ManticoreSearchStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(8, $definition->getArguments());
        $this->assertSame('my_manticoresearch_store', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:9306', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertSame('foo_vector', $definition->getArgument(3));
        $this->assertSame('hnsw', $definition->getArgument(4));
        $this->assertSame('cosine', $definition->getArgument(5));
        $this->assertSame(768, $definition->getArgument(6));
        $this->assertSame('1bit', $definition->getArgument(7));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_manticoresearch_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myManticoresearchStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testManticoreSearchStoreWithCustomHttpClientCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'manticoresearch' => [
                        'my_manticoresearch_store' => [
                            'http_client' => 'my.scoped_http_client',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.manticoresearch.my_manticoresearch_store');
        $this->assertSame([ManticoreSearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(ManticoreSearchStore::class, $definition->getClass());

        $this->assertSame('my_manticoresearch_store', $definition->getArgument(0));
        $this->assertNull($definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('my.scoped_http_client', (string) $definition->getArgument(2));
    }

    public function testMariaDbStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'mariadb' => [
                        'my_mariadb_store' => [
                            'connection' => 'default',
                            'index_name' => 'vector_idx',
                            'vector_field_name' => 'vector',
                            'dimensions' => 1024,
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.mariadb.my_mariadb_store'));

        $definition = $container->getDefinition('ai.store.mariadb.my_mariadb_store');
        $this->assertSame(MariaDbStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('doctrine.dbal.default_connection', (string) $definition->getArgument(0));
        $this->assertSame('my_mariadb_store', $definition->getArgument(1));
        $this->assertSame('vector_idx', $definition->getArgument(2));
        $this->assertSame('vector', $definition->getArgument(3));
        $this->assertSame(MariaDbMetric::Euclidean, $definition->getArgument(4));
        $this->assertSame(1024, $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_mariadb_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testMariaDbStoreWithCustomTableCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'mariadb' => [
                        'my_mariadb_store' => [
                            'connection' => 'default',
                            'table_name' => 'vector_table',
                            'index_name' => 'vector_idx',
                            'vector_field_name' => 'vector',
                            'dimensions' => 1024,
                            'metric' => 'cosine',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.mariadb.my_mariadb_store'));

        $definition = $container->getDefinition('ai.store.mariadb.my_mariadb_store');
        $this->assertSame(MariaDbStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('doctrine.dbal.default_connection', (string) $definition->getArgument(0));
        $this->assertSame('vector_table', $definition->getArgument(1));
        $this->assertSame('vector_idx', $definition->getArgument(2));
        $this->assertSame('vector', $definition->getArgument(3));
        $this->assertSame(MariaDbMetric::Cosine, $definition->getArgument(4));
        $this->assertSame(1024, $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_mariadb_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testMeilisearchStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'meilisearch' => [
                        'custom' => [
                            'endpoint' => 'http://127.0.0.1:7700',
                            'api_key' => 'foo',
                            'embedder' => 'default',
                            'vector_field' => '_vectors',
                            'dimensions' => 768,
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.meilisearch.custom');
        $this->assertSame([MeilisearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(MeilisearchStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(8, $definition->getArguments());
        $this->assertSame('custom', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:7700', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('http_client', (string) $definition->getArgument(3));
        $this->assertSame('default', $definition->getArgument(4));
        $this->assertSame('_vectors', $definition->getArgument(5));
        $this->assertSame(768, $definition->getArgument(6));
        $this->assertSame(1.0, $definition->getArgument(7));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias(StoreInterface::class.' $custom'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'meilisearch' => [
                        'custom' => [
                            'endpoint' => 'http://127.0.0.1:7700',
                            'api_key' => 'foo',
                            'index_name' => 'test',
                            'embedder' => 'default',
                            'vector_field' => '_vectors',
                            'dimensions' => 768,
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.meilisearch.custom');
        $this->assertSame([MeilisearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(MeilisearchStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(8, $definition->getArguments());
        $this->assertSame('test', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:7700', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('http_client', (string) $definition->getArgument(3));
        $this->assertSame('default', $definition->getArgument(4));
        $this->assertSame('_vectors', $definition->getArgument(5));
        $this->assertSame(768, $definition->getArgument(6));
        $this->assertSame(1.0, $definition->getArgument(7));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias(StoreInterface::class.' $custom'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        // Custom semantic ratio
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'meilisearch' => [
                        'custom' => [
                            'endpoint' => 'http://127.0.0.1:7700',
                            'api_key' => 'foo',
                            'index_name' => 'test',
                            'embedder' => 'default',
                            'vector_field' => '_vectors',
                            'dimensions' => 768,
                            'semantic_ratio' => 0.5,
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.meilisearch.custom');
        $this->assertSame([MeilisearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(MeilisearchStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(8, $definition->getArguments());
        $this->assertSame('test', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:7700', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('http_client', (string) $definition->getArgument(3));
        $this->assertSame('default', $definition->getArgument(4));
        $this->assertSame('_vectors', $definition->getArgument(5));
        $this->assertSame(768, $definition->getArgument(6));
        $this->assertSame(0.5, $definition->getArgument(7));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias(StoreInterface::class.' $custom'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        // Custom HttpClient
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'meilisearch' => [
                        'custom' => [
                            'http_client' => 'my.scoped_http_client',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.meilisearch.custom');
        $this->assertSame([MeilisearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(MeilisearchStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(8, $definition->getArguments());
        $this->assertSame('custom', $definition->getArgument(0));
        $this->assertNull($definition->getArgument(1));
        $this->assertNull($definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('my.scoped_http_client', (string) $definition->getArgument(3));
        $this->assertSame('default', $definition->getArgument(4));
        $this->assertSame('_vectors', $definition->getArgument(5));
        $this->assertSame(1536, $definition->getArgument(6));
        $this->assertSame(1.0, $definition->getArgument(7));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias(StoreInterface::class.' $custom'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testInMemoryStoreWithoutCustomStrategyCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_memory_store_with_custom_strategy' => [],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.memory.my_memory_store_with_custom_strategy'));

        $definition = $container->getDefinition('ai.store.memory.my_memory_store_with_custom_strategy');
        $this->assertSame(InMemoryStore::class, $definition->getClass());

        $this->assertFalse($definition->isLazy());
        $this->assertCount(1, $definition->getArguments());
        $this->assertInstanceOf(Definition::class, $definition->getArgument(0));
        $this->assertSame(DistanceCalculator::class, $definition->getArgument(0)->getClass());

        $this->assertFalse($definition->hasTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));
        $this->assertTrue($definition->hasTag('kernel.reset'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_memory_store_with_custom_strategy'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myMemoryStoreWithCustomStrategy'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testInMemoryStoreWithCustomStrategyCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_memory_store_with_custom_strategy' => [
                            'strategy' => 'chebyshev',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.memory.my_memory_store_with_custom_strategy'));
        $this->assertTrue($container->hasDefinition('ai.store.distance_calculator.my_memory_store_with_custom_strategy'));

        $definition = $container->getDefinition('ai.store.memory.my_memory_store_with_custom_strategy');
        $this->assertSame(InMemoryStore::class, $definition->getClass());

        $this->assertFalse($definition->isLazy());
        $this->assertCount(1, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('ai.store.distance_calculator.my_memory_store_with_custom_strategy', (string) $definition->getArgument(0));

        $this->assertFalse($definition->hasTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));
        $this->assertTrue($definition->hasTag('kernel.reset'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_memory_store_with_custom_strategy'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myMemoryStoreWithCustomStrategy'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testMilvusStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'milvus' => [
                        'my_milvus_store' => [
                            'endpoint' => 'http://127.0.0.1:19530',
                            'api_key' => 'foo',
                            'collection' => 'default',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.milvus.my_milvus_store'));

        $definition = $container->getDefinition('ai.store.milvus.my_milvus_store');
        $this->assertSame([MilvusStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(MilvusStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(8, $definition->getArguments());
        $this->assertSame('my_milvus_store', $definition->getArgument(0));
        $this->assertSame('default', $definition->getArgument(1));
        $this->assertSame('http://127.0.0.1:19530', $definition->getArgument(2));
        $this->assertSame('foo', $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('http_client', (string) $definition->getArgument(4));
        $this->assertSame('_vectors', $definition->getArgument(5));
        $this->assertSame(1536, $definition->getArgument(6));
        $this->assertSame('COSINE', $definition->getArgument(7));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_milvus_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myMilvusStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testMilvusStoreWithCustomDatabaseCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'milvus' => [
                        'my_milvus_store' => [
                            'endpoint' => 'http://127.0.0.1:19530',
                            'api_key' => 'foo',
                            'database' => 'test',
                            'collection' => 'default',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.milvus.my_milvus_store'));

        $definition = $container->getDefinition('ai.store.milvus.my_milvus_store');
        $this->assertSame([MilvusStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(MilvusStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(8, $definition->getArguments());
        $this->assertSame('test', $definition->getArgument(0));
        $this->assertSame('default', $definition->getArgument(1));
        $this->assertSame('http://127.0.0.1:19530', $definition->getArgument(2));
        $this->assertSame('foo', $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('http_client', (string) $definition->getArgument(4));
        $this->assertSame('_vectors', $definition->getArgument(5));
        $this->assertSame(1536, $definition->getArgument(6));
        $this->assertSame('COSINE', $definition->getArgument(7));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_milvus_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myMilvusStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testMilvusStoreWithCustomMetricsCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'milvus' => [
                        'my_milvus_store' => [
                            'endpoint' => 'http://127.0.0.1:19530',
                            'api_key' => 'foo',
                            'collection' => 'default',
                            'metric' => 'COSINE',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.milvus.my_milvus_store'));

        $definition = $container->getDefinition('ai.store.milvus.my_milvus_store');
        $this->assertSame([MilvusStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(MilvusStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(8, $definition->getArguments());
        $this->assertSame('my_milvus_store', $definition->getArgument(0));
        $this->assertSame('default', $definition->getArgument(1));
        $this->assertSame('http://127.0.0.1:19530', $definition->getArgument(2));
        $this->assertSame('foo', $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('http_client', (string) $definition->getArgument(4));
        $this->assertSame('_vectors', $definition->getArgument(5));
        $this->assertSame(1536, $definition->getArgument(6));
        $this->assertSame('COSINE', $definition->getArgument(7));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_milvus_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myMilvusStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testMilvusStoreWithCustomHttpClientCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'milvus' => [
                        'my_milvus_store' => [
                            'http_client' => 'my.scoped_http_client',
                            'collection' => 'default',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.milvus.my_milvus_store');
        $this->assertSame([MilvusStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(MilvusStore::class, $definition->getClass());

        $this->assertSame('my_milvus_store', $definition->getArgument(0));
        $this->assertSame('default', $definition->getArgument(1));
        $this->assertNull($definition->getArgument(2));
        $this->assertNull($definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('my.scoped_http_client', (string) $definition->getArgument(4));
    }

    public function testMongoDbStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'mongodb' => [
                        'my_mongo_store' => [
                            'database' => 'my_db',
                            'index_name' => 'vector_index',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.mongodb.my_mongo_store'));

        $definition = $container->getDefinition('ai.store.mongodb.my_mongo_store');
        $this->assertSame(MongoDbStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(10, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame(MongoDbClient::class, (string) $definition->getArgument(0));
        $this->assertSame('my_db', $definition->getArgument(1));
        $this->assertSame('my_mongo_store', $definition->getArgument(2));
        $this->assertSame('vector_index', $definition->getArgument(3));
        $this->assertSame('vector', $definition->getArgument(4));
        $this->assertFalse($definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_mongo_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myMongoStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testMongoDbStoreWithCustomCollectionCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'mongodb' => [
                        'my_mongo_store' => [
                            'database' => 'my_db',
                            'collection' => 'my_collection',
                            'index_name' => 'vector_index',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.mongodb.my_mongo_store'));

        $definition = $container->getDefinition('ai.store.mongodb.my_mongo_store');
        $this->assertSame(MongoDbStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(10, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame(MongoDbClient::class, (string) $definition->getArgument(0));
        $this->assertSame('my_db', $definition->getArgument(1));
        $this->assertSame('my_collection', $definition->getArgument(2));
        $this->assertSame('vector_index', $definition->getArgument(3));
        $this->assertSame('vector', $definition->getArgument(4));
        $this->assertFalse($definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_mongo_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myMongoStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testMongoDbStoreWithCustomVectorFieldCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'mongodb' => [
                        'my_mongo_store' => [
                            'database' => 'my_db',
                            'index_name' => 'foo',
                            'vector_field' => 'random',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.mongodb.my_mongo_store'));

        $definition = $container->getDefinition('ai.store.mongodb.my_mongo_store');
        $this->assertSame(MongoDbStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(10, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame(MongoDbClient::class, (string) $definition->getArgument(0));
        $this->assertSame('my_db', $definition->getArgument(1));
        $this->assertSame('my_mongo_store', $definition->getArgument(2));
        $this->assertSame('foo', $definition->getArgument(3));
        $this->assertSame('random', $definition->getArgument(4));
        $this->assertFalse($definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_mongo_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myMongoStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testMongoDbStoreWithCustomClientCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'mongodb' => [
                        'my_mongo_store' => [
                            'client' => 'foo',
                            'database' => 'my_db',
                            'index_name' => 'vector_index',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.mongodb.my_mongo_store'));

        $definition = $container->getDefinition('ai.store.mongodb.my_mongo_store');
        $this->assertSame(MongoDbStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(10, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('foo', (string) $definition->getArgument(0));
        $this->assertSame('my_db', $definition->getArgument(1));
        $this->assertSame('my_mongo_store', $definition->getArgument(2));
        $this->assertSame('vector_index', $definition->getArgument(3));
        $this->assertSame('vector', $definition->getArgument(4));
        $this->assertFalse($definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_mongo_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myMongoStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testMongoDbStoreWithBulkWriteCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'mongodb' => [
                        'my_mongo_store' => [
                            'database' => 'my_db',
                            'index_name' => 'vector_index',
                            'vector_field' => 'embedding',
                            'bulk_write' => true,
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.mongodb.my_mongo_store'));

        $definition = $container->getDefinition('ai.store.mongodb.my_mongo_store');
        $this->assertSame(MongoDbStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(10, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame(MongoDbClient::class, (string) $definition->getArgument(0));
        $this->assertSame('my_db', $definition->getArgument(1));
        $this->assertSame('my_mongo_store', $definition->getArgument(2));
        $this->assertSame('vector_index', $definition->getArgument(3));
        $this->assertSame('embedding', $definition->getArgument(4));
        $this->assertTrue($definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_mongo_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myMongoStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testMongoDbStoreWithDimensionsAndSimilarityCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'mongodb' => [
                        'my_mongo_store' => [
                            'database' => 'my_db',
                            'index_name' => 'vector_index',
                            'dimensions' => 768,
                            'metric' => 'cosine',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.mongodb.my_mongo_store');

        $this->assertSame(768, $definition->getArgument(7));
        $this->assertSame(MongoDbMetric::Cosine, $definition->getArgument(8));
    }

    public function testNeo4jStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'neo4j' => [
                        'my_neo4j_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'username' => 'test',
                            'password' => 'test',
                            'vector_index_name' => 'test',
                            'node_name' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.neo4j.my_neo4j_store'));

        $definition = $container->getDefinition('ai.store.neo4j.my_neo4j_store');
        $this->assertSame([Neo4jStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(Neo4jStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(10, $definition->getArguments());
        $this->assertSame('my_neo4j_store', $definition->getArgument(0));
        $this->assertSame('test', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertSame('http://127.0.0.1:8000', $definition->getArgument(3));
        $this->assertSame('test', $definition->getArgument(4));
        $this->assertSame('test', $definition->getArgument(5));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(6));
        $this->assertSame('http_client', (string) $definition->getArgument(6));
        $this->assertSame('embeddings', $definition->getArgument(7));
        $this->assertSame(1536, $definition->getArgument(8));
        $this->assertSame('cosine', $definition->getArgument(9));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_neo4j_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myNeo4jStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testNeo4jStoreWithCustomDatabaseCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'neo4j' => [
                        'my_neo4j_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'username' => 'test',
                            'password' => 'test',
                            'database' => 'foo',
                            'vector_index_name' => 'test',
                            'node_name' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.neo4j.my_neo4j_store'));

        $definition = $container->getDefinition('ai.store.neo4j.my_neo4j_store');
        $this->assertSame([Neo4jStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(Neo4jStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(10, $definition->getArguments());
        $this->assertSame('foo', $definition->getArgument(0));
        $this->assertSame('test', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertSame('http://127.0.0.1:8000', $definition->getArgument(3));
        $this->assertSame('test', $definition->getArgument(4));
        $this->assertSame('test', $definition->getArgument(5));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(6));
        $this->assertSame('http_client', (string) $definition->getArgument(6));
        $this->assertSame('embeddings', $definition->getArgument(7));
        $this->assertSame(1536, $definition->getArgument(8));
        $this->assertSame('cosine', $definition->getArgument(9));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_neo4j_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myNeo4jStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testNeo4jStoreWithQuantizationCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'neo4j' => [
                        'my_neo4j_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'username' => 'test',
                            'password' => 'test',
                            'database' => 'foo',
                            'vector_index_name' => 'test',
                            'node_name' => 'foo',
                            'vector_field' => '_vectors',
                            'dimensions' => 768,
                            'metric' => 'cosine',
                            'quantization' => true,
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.neo4j.my_neo4j_store'));

        $definition = $container->getDefinition('ai.store.neo4j.my_neo4j_store');
        $this->assertSame([Neo4jStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(Neo4jStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(11, $definition->getArguments());
        $this->assertSame('foo', $definition->getArgument(0));
        $this->assertSame('test', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertSame('http://127.0.0.1:8000', $definition->getArgument(3));
        $this->assertSame('test', $definition->getArgument(4));
        $this->assertSame('test', $definition->getArgument(5));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(6));
        $this->assertSame('http_client', (string) $definition->getArgument(6));
        $this->assertSame('_vectors', $definition->getArgument(7));
        $this->assertSame(768, $definition->getArgument(8));
        $this->assertSame('cosine', $definition->getArgument(9));
        $this->assertTrue($definition->getArgument(10));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_neo4j_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myNeo4jStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testNeo4jStoreWithCustomHttpClientCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'neo4j' => [
                        'my_neo4j_store' => [
                            'http_client' => 'my.scoped_http_client',
                            'vector_index_name' => 'test',
                            'node_name' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.neo4j.my_neo4j_store');
        $this->assertSame([Neo4jStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(Neo4jStore::class, $definition->getClass());

        $this->assertCount(10, $definition->getArguments());
        $this->assertSame('my_neo4j_store', $definition->getArgument(0));
        $this->assertNull($definition->getArgument(3));
        $this->assertNull($definition->getArgument(4));
        $this->assertNull($definition->getArgument(5));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(6));
        $this->assertSame('my.scoped_http_client', (string) $definition->getArgument(6));
    }

    public function testOpenSearchStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'opensearch' => [
                        'my_opensearch_store' => [
                            'endpoint' => 'http://127.0.0.1:9200',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.opensearch.my_opensearch_store'));

        $definition = $container->getDefinition('ai.store.opensearch.my_opensearch_store');
        $this->assertSame([OpenSearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(OpenSearchStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());
        $this->assertSame('my_opensearch_store', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:9200', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertSame('_vectors', $definition->getArgument(3));
        $this->assertSame(1536, $definition->getArgument(4));
        $this->assertSame('l2', $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_opensearch_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myOpensearchStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testOpenSearchStoreWithCustomIndexCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'opensearch' => [
                        'my_opensearch_store' => [
                            'endpoint' => 'http://127.0.0.1:9200',
                            'index_name' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.opensearch.my_opensearch_store'));

        $definition = $container->getDefinition('ai.store.opensearch.my_opensearch_store');
        $this->assertSame([OpenSearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(OpenSearchStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());
        $this->assertSame('foo', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:9200', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertSame('_vectors', $definition->getArgument(3));
        $this->assertSame(1536, $definition->getArgument(4));
        $this->assertSame('l2', $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_opensearch_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myOpensearchStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testOpenSearchStoreWithCustomFieldCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'opensearch' => [
                        'my_opensearch_store' => [
                            'endpoint' => 'http://127.0.0.1:9200',
                            'vectors_field' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.opensearch.my_opensearch_store'));

        $definition = $container->getDefinition('ai.store.opensearch.my_opensearch_store');
        $this->assertSame([OpenSearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(OpenSearchStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());
        $this->assertSame('my_opensearch_store', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:9200', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertSame('foo', $definition->getArgument(3));
        $this->assertSame(1536, $definition->getArgument(4));
        $this->assertSame('l2', $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_opensearch_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myOpensearchStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testOpenSearchStoreWithCustomDimensionsCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'opensearch' => [
                        'my_opensearch_store' => [
                            'endpoint' => 'http://127.0.0.1:9200',
                            'dimensions' => 768,
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.opensearch.my_opensearch_store'));

        $definition = $container->getDefinition('ai.store.opensearch.my_opensearch_store');
        $this->assertSame([OpenSearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(OpenSearchStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());
        $this->assertSame('my_opensearch_store', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:9200', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertSame('_vectors', $definition->getArgument(3));
        $this->assertSame(768, $definition->getArgument(4));
        $this->assertSame('l2', $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_opensearch_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myOpensearchStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testOpenSearchStoreWithCustomSpaceTypeCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'opensearch' => [
                        'my_opensearch_store' => [
                            'endpoint' => 'http://127.0.0.1:9200',
                            'metric' => 'l1',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.opensearch.my_opensearch_store'));

        $definition = $container->getDefinition('ai.store.opensearch.my_opensearch_store');
        $this->assertSame([OpenSearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(OpenSearchStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());
        $this->assertSame('my_opensearch_store', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:9200', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertSame('_vectors', $definition->getArgument(3));
        $this->assertSame(1536, $definition->getArgument(4));
        $this->assertSame('l1', $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_opensearch_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myOpensearchStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testOpenSearchStoreWithScopedHttpClientOnlyCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'opensearch' => [
                        'my_opensearch_store' => [
                            'http_client' => 'my.scoped_http_client',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.opensearch.my_opensearch_store');
        $this->assertSame([OpenSearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(OpenSearchStore::class, $definition->getClass());

        $this->assertSame('my_opensearch_store', $definition->getArgument(0));
        $this->assertNull($definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('my.scoped_http_client', (string) $definition->getArgument(2));
    }

    public function testOpenSearchStoreWithCustomHttpClientCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'opensearch' => [
                        'my_opensearch_store' => [
                            'endpoint' => 'http://127.0.0.1:9200',
                            'http_client' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.opensearch.my_opensearch_store'));

        $definition = $container->getDefinition('ai.store.opensearch.my_opensearch_store');
        $this->assertSame([OpenSearchStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(OpenSearchStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());
        $this->assertSame('my_opensearch_store', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:9200', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('foo', (string) $definition->getArgument(2));
        $this->assertSame('_vectors', $definition->getArgument(3));
        $this->assertSame(1536, $definition->getArgument(4));
        $this->assertSame('l2', $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_opensearch_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myOpensearchStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testPineconeStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'pinecone' => [
                        'my_pinecone_store' => [
                            'api_key' => 'pckey',
                            'index_name' => 'my_index',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.pinecone.my_pinecone_store'));

        $definition = $container->getDefinition('ai.store.pinecone.my_pinecone_store');
        $this->assertSame(PineconeStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(10, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('http_client', (string) $definition->getArgument(0));
        $this->assertSame('pckey', $definition->getArgument(1));
        $this->assertSame('my_index', $definition->getArgument(2));
        $this->assertSame('my_pinecone_store', $definition->getArgument(3));
        $this->assertSame([], $definition->getArgument(4));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => StoreInterface::class], ['interface' => ManagedStoreInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_pinecone_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myPineconeStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testPineconeStoreWithIndexConfigurationCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'pinecone' => [
                        'my_pinecone_store' => [
                            'api_key' => 'pckey',
                            'index_name' => 'my-index',
                            'dimensions' => 1536,
                            'metric' => 'cosine',
                            'cloud' => 'aws',
                            'region' => 'us-east-1',
                        ],
                        'my_pinecone_store_without_index_configuration' => [
                            'api_key' => 'pckey',
                            'index_name' => 'my-other-index',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.pinecone.my_pinecone_store');
        $this->assertSame(1536, $definition->getArgument(6));
        $this->assertSame('cosine', $definition->getArgument(7));
        $this->assertSame('aws', $definition->getArgument(8));
        $this->assertSame('us-east-1', $definition->getArgument(9));

        $this->assertCount(10, $container->getDefinition('ai.store.pinecone.my_pinecone_store_without_index_configuration')->getArguments());
    }

    public function testPineconeStoreRejectsUnknownDistance()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value "dot_product" is not allowed for path "ai.store.pinecone.my_pinecone_store.metric".');

        $this->buildContainer([
            'ai' => [
                'store' => [
                    'pinecone' => [
                        'my_pinecone_store' => [
                            'api_key' => 'pckey',
                            'index_name' => 'my-index',
                            'metric' => 'dot_product',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testPineconeStoreWithCustomIndexNameCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'pinecone' => [
                        'my_pinecone_store' => [
                            'api_key' => 'pckey',
                            'index_name' => 'custom_index',
                            'namespace' => 'my_namespace',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.pinecone.my_pinecone_store'));

        $definition = $container->getDefinition('ai.store.pinecone.my_pinecone_store');
        $this->assertSame(PineconeStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(10, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('http_client', (string) $definition->getArgument(0));
        $this->assertSame('pckey', $definition->getArgument(1));
        $this->assertSame('custom_index', $definition->getArgument(2));
        $this->assertSame('my_namespace', $definition->getArgument(3));
        $this->assertSame([], $definition->getArgument(4));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => StoreInterface::class], ['interface' => ManagedStoreInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_pinecone_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myPineconeStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testPostgresStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'postgres' => [
                        'db' => [
                            'dsn' => 'pgsql:host=localhost;port=5432;dbname=testdb;user=app;password=mypass',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.postgres.db'));

        $definition = $container->getDefinition('ai.store.postgres.db');
        $this->assertSame(PostgresStore::class, $definition->getClass());
        $this->assertNull($definition->getFactory());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(10, $definition->getArguments());
        $this->assertSame('pgsql:host=localhost;port=5432;dbname=testdb;user=app;password=mypass', $definition->getArgument(0));
        $this->assertSame([], $definition->getArgument(9));
        $this->assertSame('db', $definition->getArgument(1));
        $this->assertSame('embedding', $definition->getArgument(2));
        $this->assertSame(PostgresMetric::L2, $definition->getArgument(3));
        $this->assertSame('english', $definition->getArgument(4));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias(StoreInterface::class.' $db'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'postgres' => [
                        'db' => [
                            'dsn' => 'pgsql:host=localhost;port=5432;dbname=testdb',
                            'username' => 'foo',
                            'password' => 'bar',
                            'vector_field' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.postgres.db'));

        $definition = $container->getDefinition('ai.store.postgres.db');
        $this->assertSame(PostgresStore::class, $definition->getClass());
        $this->assertNull($definition->getFactory());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(10, $definition->getArguments());
        $this->assertSame('pgsql:host=localhost;port=5432;dbname=testdb', $definition->getArgument(0));
        $this->assertSame(['db_username' => 'foo', 'db_password' => 'bar'], $definition->getArgument(9));
        $this->assertSame('db', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertSame(PostgresMetric::L2, $definition->getArgument(3));
        $this->assertSame('english', $definition->getArgument(4));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias(StoreInterface::class.' $db'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'postgres' => [
                        'db' => [
                            'dbal_connection' => 'my_connection',
                            'vector_field' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.postgres.db');
        $this->assertSame(PostgresStore::class, $definition->getClass());
        $this->assertSame([PostgresStoreFactory::class, 'createStoreFromDbal'], $definition->getFactory());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(9, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('my_connection', (string) $definition->getArgument(0));
        $this->assertSame('db', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertSame(PostgresMetric::L2, $definition->getArgument(3));
        $this->assertSame('english', $definition->getArgument(4));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias(StoreInterface::class.' $db'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'postgres' => [
                        'db' => [
                            'dbal_connection' => 'my_connection',
                            'vector_field' => 'foo',
                            'metric' => PostgresMetric::L1->value,
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.postgres.db');
        $this->assertSame(PostgresStore::class, $definition->getClass());
        $this->assertSame([PostgresStoreFactory::class, 'createStoreFromDbal'], $definition->getFactory());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(9, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('my_connection', (string) $definition->getArgument(0));
        $this->assertSame('db', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertSame(PostgresMetric::L1, $definition->getArgument(3));
        $this->assertSame('english', $definition->getArgument(4));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias(StoreInterface::class.' $db'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'postgres' => [
                        'db' => [
                            'dbal_connection' => 'my_connection',
                            'table_name' => 'foo',
                            'vector_field' => 'foo',
                            'metric' => PostgresMetric::L1->value,
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.postgres.db');
        $this->assertSame(PostgresStore::class, $definition->getClass());
        $this->assertSame([PostgresStoreFactory::class, 'createStoreFromDbal'], $definition->getFactory());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(9, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('my_connection', (string) $definition->getArgument(0));
        $this->assertSame('foo', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertSame(PostgresMetric::L1, $definition->getArgument(3));
        $this->assertSame('english', $definition->getArgument(4));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias(StoreInterface::class.' $db'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        // Custom lang
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'postgres' => [
                        'db' => [
                            'dbal_connection' => 'my_connection',
                            'table_name' => 'foo',
                            'vector_field' => 'foo',
                            'metric' => PostgresMetric::L1->value,
                            'lang' => 'french',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.postgres.db');
        $this->assertSame(PostgresStore::class, $definition->getClass());
        $this->assertSame([PostgresStoreFactory::class, 'createStoreFromDbal'], $definition->getFactory());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(9, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('my_connection', (string) $definition->getArgument(0));
        $this->assertSame('foo', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertSame(PostgresMetric::L1, $definition->getArgument(3));
        $this->assertSame('french', $definition->getArgument(4));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias(StoreInterface::class.' $db'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testPostgresStoreWithVectorColumnConfigurationCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'postgres' => [
                        'db' => [
                            'dbal_connection' => 'my_connection',
                            'metric' => PostgresMetric::Cosine->value,
                            'dimensions' => 1024,
                            'vector_type' => 'halfvec',
                            'index_method' => 'ivfflat',
                            'index_opclass' => 'halfvec_cosine_ops',
                        ],
                        'db_without_vector_column_configuration' => [
                            'dbal_connection' => 'my_connection',
                        ],
                        'db_from_dsn' => [
                            'dsn' => 'pgsql:host=localhost;port=5432;dbname=testdb',
                            'dimensions' => 1024,
                            'vector_type' => 'halfvec',
                            'index_method' => 'ivfflat',
                            'index_opclass' => 'halfvec_cosine_ops',
                        ],
                        'db_from_dsn_without_vector_column_configuration' => [
                            'dsn' => 'pgsql:host=localhost;port=5432;dbname=testdb',
                        ],
                    ],
                ],
            ],
        ]);

        foreach (['db', 'db_from_dsn'] as $name) {
            $definition = $container->getDefinition('ai.store.postgres.'.$name);
            $this->assertSame(1024, $definition->getArgument(5));
            $this->assertSame('halfvec', $definition->getArgument(6));
            $this->assertSame('ivfflat', $definition->getArgument(7));
            $this->assertSame('halfvec_cosine_ops', $definition->getArgument(8));
        }

        foreach (['db_without_vector_column_configuration', 'db_from_dsn_without_vector_column_configuration'] as $name) {
            $definition = $container->getDefinition('ai.store.postgres.'.$name);
            $this->assertSame(1536, $definition->getArgument(5));
            $this->assertSame('vector', $definition->getArgument(6));
            $this->assertSame('hnsw', $definition->getArgument(7));
            $this->assertNull($definition->getArgument(8));
        }
    }

    public function testQdrantStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'qdrant' => [
                        'my_qdrant_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'api_key' => 'test',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.qdrant.my_qdrant_store'));

        $definition = $container->getDefinition('ai.store.qdrant.my_qdrant_store');
        $this->assertSame([QdrantStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(QdrantStore::class, $definition->getClass());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(7, $definition->getArguments());
        $this->assertSame('my_qdrant_store', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:8000', $definition->getArgument(1));
        $this->assertSame('test', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('http_client', (string) $definition->getArgument(3));
        $this->assertSame(1536, $definition->getArgument(4));
        $this->assertSame('Cosine', $definition->getArgument(5));
        $this->assertFalse($definition->getArgument(6));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_qdrant_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myQdrantStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'qdrant' => [
                        'my_qdrant_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'api_key' => 'test',
                            'collection_name' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.qdrant.my_qdrant_store'));

        $definition = $container->getDefinition('ai.store.qdrant.my_qdrant_store');
        $this->assertSame([QdrantStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(QdrantStore::class, $definition->getClass());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(7, $definition->getArguments());
        $this->assertSame('foo', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:8000', $definition->getArgument(1));
        $this->assertSame('test', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('http_client', (string) $definition->getArgument(3));
        $this->assertSame(1536, $definition->getArgument(4));
        $this->assertSame('Cosine', $definition->getArgument(5));
        $this->assertFalse($definition->getArgument(6));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_qdrant_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myQdrantStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'qdrant' => [
                        'my_qdrant_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'api_key' => 'test',
                            'collection_name' => 'foo',
                            'async' => true,
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.qdrant.my_qdrant_store'));

        $definition = $container->getDefinition('ai.store.qdrant.my_qdrant_store');
        $this->assertSame([QdrantStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(QdrantStore::class, $definition->getClass());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(7, $definition->getArguments());
        $this->assertSame('foo', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:8000', $definition->getArgument(1));
        $this->assertSame('test', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('http_client', (string) $definition->getArgument(3));
        $this->assertSame(1536, $definition->getArgument(4));
        $this->assertSame('Cosine', $definition->getArgument(5));
        $this->assertTrue($definition->getArgument(6));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_qdrant_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myQdrantStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'qdrant' => [
                        'my_qdrant_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'api_key' => 'test',
                            'collection_name' => 'foo',
                            'async' => true,
                            'http_client' => 'http_client',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.qdrant.my_qdrant_store'));

        $definition = $container->getDefinition('ai.store.qdrant.my_qdrant_store');
        $this->assertSame([QdrantStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(QdrantStore::class, $definition->getClass());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(7, $definition->getArguments());
        $this->assertSame('foo', $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:8000', $definition->getArgument(1));
        $this->assertSame('test', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('http_client', (string) $definition->getArgument(3));
        $this->assertSame(1536, $definition->getArgument(4));
        $this->assertSame('Cosine', $definition->getArgument(5));
        $this->assertTrue($definition->getArgument(6));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_qdrant_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myQdrantStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'qdrant' => [
                        'my_qdrant_store' => [
                            'collection_name' => 'foo',
                            'http_client' => 'scoped_http_client',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.qdrant.my_qdrant_store'));

        $definition = $container->getDefinition('ai.store.qdrant.my_qdrant_store');
        $this->assertSame([QdrantStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(QdrantStore::class, $definition->getClass());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(7, $definition->getArguments());
        $this->assertSame('foo', $definition->getArgument(0));
        $this->assertNull($definition->getArgument(1));
        $this->assertNull($definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('scoped_http_client', (string) $definition->getArgument(3));
        $this->assertSame(1536, $definition->getArgument(4));
        $this->assertSame('Cosine', $definition->getArgument(5));
        $this->assertFalse($definition->getArgument(6));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_qdrant_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myQdrantStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testRedisStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'redis' => [
                        'my_redis_store' => [
                            'connection_parameters' => [
                                'host' => '1.2.3.4',
                                'port' => 6379,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.redis.my_redis_store'));

        $definition = $container->getDefinition('ai.store.redis.my_redis_store');
        $this->assertSame(RedisStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(5, $definition->getArguments());
        $this->assertInstanceOf(Definition::class, $definition->getArgument(0));
        $this->assertSame(\Redis::class, $definition->getArgument(0)->getClass());
        $this->assertSame('my_redis_store', $definition->getArgument(1));
        $this->assertSame('vector:', $definition->getArgument(2));
        $this->assertSame(RedisMetric::Cosine, $definition->getArgument(3));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_redis_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myRedisStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testS3VectorsStoreWithIndexConfigurationCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    's3vectors' => [
                        'my_s3vectors_store' => [
                            'vector_bucket_name' => 'my-bucket',
                            'dimensions' => 1536,
                            'metric' => 'euclidean',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.s3vectors.my_s3vectors_store');
        $this->assertSame(1536, $definition->getArgument(5));
        $this->assertSame('euclidean', $definition->getArgument(6));
    }

    public function testS3VectorsStoreRejectsUnknownDistance()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value "cosin" is not allowed for path "ai.store.s3vectors.my_s3vectors_store.metric".');

        $this->buildContainer([
            'ai' => [
                'store' => [
                    's3vectors' => [
                        'my_s3vectors_store' => [
                            'vector_bucket_name' => 'my-bucket',
                            'metric' => 'cosin',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testS3VectorsStoreCanBeConfiguredWithClientConfigurationAndFilter()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    's3vectors' => [
                        'my_s3vectors_store' => [
                            'vector_bucket_name' => 'my-bucket',
                            'configuration' => [
                                'region' => 'eu-central-1',
                                'accessKeyId' => 'key',
                            ],
                            'filter' => [
                                'category' => 'documentation',
                                'tags' => ['symfony', 'ai'],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.s3vectors.my_s3vectors_store');
        $this->assertSame(S3VectorsStore::class, $definition->getClass());

        $client = $definition->getArgument(0);
        $this->assertInstanceOf(Definition::class, $client);
        $this->assertSame(S3VectorsClient::class, $client->getClass());
        $this->assertSame([['region' => 'eu-central-1', 'accessKeyId' => 'key']], $client->getArguments());

        $this->assertSame('my-bucket', $definition->getArgument(1));
        $this->assertSame('my_s3vectors_store', $definition->getArgument(2));
        $this->assertSame(['category' => 'documentation', 'tags' => ['symfony', 'ai']], $definition->getArgument(3));
        $this->assertSame(3, $definition->getArgument(4));
    }

    public function testRedisStoreWithCustomIndexCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'redis' => [
                        'my_redis_store' => [
                            'connection_parameters' => [
                                'host' => '1.2.3.4',
                                'port' => 6379,
                            ],
                            'index_name' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.redis.my_redis_store'));

        $definition = $container->getDefinition('ai.store.redis.my_redis_store');
        $this->assertSame(RedisStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(5, $definition->getArguments());
        $this->assertInstanceOf(Definition::class, $definition->getArgument(0));
        $this->assertSame(\Redis::class, $definition->getArgument(0)->getClass());
        $this->assertSame('foo', $definition->getArgument(1));
        $this->assertSame('vector:', $definition->getArgument(2));
        $this->assertSame(RedisMetric::Cosine, $definition->getArgument(3));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_redis_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myRedisStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testRedisStoreWithCustomClientCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'redis' => [
                        'my_redis_store' => [
                            'client' => 'foo',
                            'index_name' => 'my_vector_index',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.redis.my_redis_store'));

        $definition = $container->getDefinition('ai.store.redis.my_redis_store');
        $this->assertSame(RedisStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(5, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('foo', (string) $definition->getArgument(0));
        $this->assertSame('my_vector_index', $definition->getArgument(1));
        $this->assertSame('vector:', $definition->getArgument(2));
        $this->assertSame(RedisMetric::Cosine, $definition->getArgument(3));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_redis_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myRedisStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testRedisStoreWithCustomKeyPrefixCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'redis' => [
                        'my_redis_store' => [
                            'client' => 'foo',
                            'index_name' => 'my_vector_index',
                            'key_prefix' => 'foo:',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.redis.my_redis_store'));

        $definition = $container->getDefinition('ai.store.redis.my_redis_store');
        $this->assertSame(RedisStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(5, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('foo', (string) $definition->getArgument(0));
        $this->assertSame('my_vector_index', $definition->getArgument(1));
        $this->assertSame('foo:', $definition->getArgument(2));
        $this->assertSame(RedisMetric::Cosine, $definition->getArgument(3));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_redis_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myRedisStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testRedisStoreWithCustomDistanceCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'redis' => [
                        'my_redis_store' => [
                            'client' => 'foo',
                            'index_name' => 'my_vector_index',
                            'metric' => RedisMetric::L2->value,
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.redis.my_redis_store'));

        $definition = $container->getDefinition('ai.store.redis.my_redis_store');
        $this->assertSame(RedisStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(5, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('foo', (string) $definition->getArgument(0));
        $this->assertSame('my_vector_index', $definition->getArgument(1));
        $this->assertSame('vector:', $definition->getArgument(2));
        $this->assertSame(RedisMetric::L2, $definition->getArgument(3));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_redis_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myRedisStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testRedisStoreWithDimensionsCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'redis' => [
                        'my_redis_store' => [
                            'client' => 'foo',
                            'index_name' => 'my_vector_index',
                            'dimensions' => 768,
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertSame(768, $container->getDefinition('ai.store.redis.my_redis_store')->getArgument(4));
    }

    public function testSqliteStoreCanBeConfigured()
    {
        // Store with DSN uses StoreFactory
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'sqlite' => [
                        'my_sqlite_store' => [
                            'dsn' => 'sqlite:/tmp/test.db',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.sqlite.my_sqlite_store'));
        $this->assertFalse($container->hasDefinition('ai.store.distance_calculator.my_sqlite_store'));

        $definition = $container->getDefinition('ai.store.sqlite.my_sqlite_store');
        $this->assertSame(SqliteStore::class, $definition->getClass());
        $this->assertSame([SqliteStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_sqlite_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $mySqliteStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        // Store with DBAL connection uses fromDbal factory
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'sqlite' => [
                        'my_sqlite_store' => [
                            'connection' => 'default',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.sqlite.my_sqlite_store'));
        $this->assertTrue($container->hasDefinition('ai.store.distance_calculator.my_sqlite_store'));

        $definition = $container->getDefinition('ai.store.sqlite.my_sqlite_store');
        $this->assertSame(SqliteStore::class, $definition->getClass());
        $this->assertSame([SqliteStore::class, 'fromDbal'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());
        $this->assertTrue($definition->hasTag('ai.store'));

        // Store with custom strategy via DSN
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'sqlite' => [
                        'my_sqlite_store' => [
                            'dsn' => 'sqlite:/tmp/test.db',
                            'strategy' => 'euclidean',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.sqlite.my_sqlite_store');
        $arguments = $definition->getArguments();
        $this->assertEquals(DistanceStrategy::EUCLIDEAN_DISTANCE, $arguments[2]);

        // Store with custom table name
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'sqlite' => [
                        'my_sqlite_store' => [
                            'dsn' => 'sqlite:/tmp/test.db',
                            'table_name' => 'custom_vectors',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.sqlite.my_sqlite_store');
        $arguments = $definition->getArguments();
        $this->assertSame('custom_vectors', $arguments[1]);
    }

    public function testSqliteVecStoreCanBeConfigured()
    {
        // VecStore with DSN uses VecStoreFactory
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'sqlite' => [
                        'my_sqlite_vec_store' => [
                            'dsn' => 'sqlite:/tmp/test.db',
                            'vec' => true,
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.sqlite.my_sqlite_vec_store'));
        $this->assertFalse($container->hasDefinition('ai.store.distance_calculator.my_sqlite_vec_store'));

        $definition = $container->getDefinition('ai.store.sqlite.my_sqlite_vec_store');
        $this->assertSame(SqliteVecStore::class, $definition->getClass());
        $this->assertSame([SqliteStoreFactory::class, 'createVecStore'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());
        $this->assertTrue($definition->hasTag('ai.store'));

        $arguments = $definition->getArguments();
        $this->assertSame('sqlite:/tmp/test.db', $arguments[0]);
        $this->assertEquals(SqliteMetric::Cosine, $arguments[2]);
        $this->assertSame(1536, $arguments[3]);

        // VecStore with DBAL connection uses fromDbal factory
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'sqlite' => [
                        'my_sqlite_vec_store' => [
                            'connection' => 'default',
                            'vec' => true,
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.sqlite.my_sqlite_vec_store'));
        $this->assertFalse($container->hasDefinition('ai.store.distance_calculator.my_sqlite_vec_store'));

        $definition = $container->getDefinition('ai.store.sqlite.my_sqlite_vec_store');
        $this->assertSame(SqliteVecStore::class, $definition->getClass());
        $this->assertSame([SqliteVecStore::class, 'fromDbal'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());
        $this->assertTrue($definition->hasTag('ai.store'));

        // VecStore with custom distance
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'sqlite' => [
                        'my_sqlite_vec_store' => [
                            'dsn' => 'sqlite:/tmp/test.db',
                            'vec' => true,
                            'metric' => 'L2',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.sqlite.my_sqlite_vec_store');
        $arguments = $definition->getArguments();
        $this->assertEquals(SqliteMetric::L2, $arguments[2]);

        // VecStore with custom vector dimension
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'sqlite' => [
                        'my_sqlite_vec_store' => [
                            'dsn' => 'sqlite:/tmp/test.db',
                            'vec' => true,
                            'dimensions' => 768,
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.sqlite.my_sqlite_vec_store');
        $arguments = $definition->getArguments();
        $this->assertSame(768, $arguments[3]);
    }

    public function testSupabaseStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'supabase' => [
                        'my_supabase_store' => [
                            'url' => 'https://test.supabase.co',
                            'api_key' => 'supabase_test_key',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.supabase.my_supabase_store'));

        $definition = $container->getDefinition('ai.store.supabase.my_supabase_store');
        $this->assertSame([SupabaseStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(SupabaseStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(7, $definition->getArguments());
        $this->assertSame('https://test.supabase.co', $definition->getArgument(0));
        $this->assertSame('supabase_test_key', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertSame('my_supabase_store', $definition->getArgument(3));
        $this->assertSame('embedding', $definition->getArgument(4));
        $this->assertSame(1536, $definition->getArgument(5));
        $this->assertSame('match_documents', $definition->getArgument(6));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => StoreInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_supabase_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $mySupabaseStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testSupabaseStoreWithCustomTableCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'supabase' => [
                        'my_supabase_store' => [
                            'url' => 'https://test.supabase.co',
                            'api_key' => 'supabase_test_key',
                            'table' => 'my_supabase_table',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.supabase.my_supabase_store'));

        $definition = $container->getDefinition('ai.store.supabase.my_supabase_store');
        $this->assertSame([SupabaseStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(SupabaseStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(7, $definition->getArguments());
        $this->assertSame('https://test.supabase.co', $definition->getArgument(0));
        $this->assertSame('supabase_test_key', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertSame('my_supabase_table', $definition->getArgument(3));
        $this->assertSame('embedding', $definition->getArgument(4));
        $this->assertSame(1536, $definition->getArgument(5));
        $this->assertSame('match_documents', $definition->getArgument(6));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => StoreInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_supabase_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $mySupabaseStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testSupabaseStoreWithCustomHttpClientCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'supabase' => [
                        'my_supabase_store' => [
                            'http_client' => 'foo',
                            'url' => 'https://test.supabase.co',
                            'api_key' => 'supabase_test_key',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.supabase.my_supabase_store'));

        $definition = $container->getDefinition('ai.store.supabase.my_supabase_store');
        $this->assertSame([SupabaseStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(SupabaseStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(7, $definition->getArguments());
        $this->assertSame('https://test.supabase.co', $definition->getArgument(0));
        $this->assertSame('supabase_test_key', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('foo', (string) $definition->getArgument(2));
        $this->assertSame('my_supabase_store', $definition->getArgument(3));
        $this->assertSame('embedding', $definition->getArgument(4));
        $this->assertSame(1536, $definition->getArgument(5));
        $this->assertSame('match_documents', $definition->getArgument(6));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => StoreInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_supabase_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $mySupabaseStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testSupabaseStoreWithScopedHttpClientOnlyCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'supabase' => [
                        'my_supabase_store' => [
                            'http_client' => 'my.scoped_http_client',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.supabase.my_supabase_store');
        $this->assertSame([SupabaseStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(SupabaseStore::class, $definition->getClass());

        $this->assertNull($definition->getArgument(0));
        $this->assertNull($definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('my.scoped_http_client', (string) $definition->getArgument(2));
    }

    public function testSupabaseStoreWithCustomFunctionCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'supabase' => [
                        'my_supabase_store' => [
                            'url' => 'https://test.supabase.co',
                            'api_key' => 'supabase_test_key',
                            'function_name' => 'my_custom_function',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.supabase.my_supabase_store'));

        $definition = $container->getDefinition('ai.store.supabase.my_supabase_store');
        $this->assertSame([SupabaseStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(SupabaseStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(7, $definition->getArguments());
        $this->assertSame('https://test.supabase.co', $definition->getArgument(0));
        $this->assertSame('supabase_test_key', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertSame('my_supabase_store', $definition->getArgument(3));
        $this->assertSame('embedding', $definition->getArgument(4));
        $this->assertSame(1536, $definition->getArgument(5));
        $this->assertSame('my_custom_function', $definition->getArgument(6));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => StoreInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_supabase_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $mySupabaseStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testSurrealDbStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'surrealdb' => [
                        'my_surrealdb_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'username' => 'test',
                            'password' => 'test',
                            'namespace' => 'foo',
                            'database' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.surrealdb.my_surrealdb_store'));

        $definition = $container->getDefinition('ai.store.surrealdb.my_surrealdb_store');
        $this->assertSame([SurrealDbStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(SurrealDbStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(10, $definition->getArguments());
        $this->assertSame('foo', $definition->getArgument(0));
        $this->assertSame('bar', $definition->getArgument(1));
        $this->assertSame('test', $definition->getArgument(2));
        $this->assertSame('test', $definition->getArgument(3));
        $this->assertSame('http://127.0.0.1:8000', $definition->getArgument(4));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(5));
        $this->assertSame('http_client', (string) $definition->getArgument(5));
        $this->assertSame('my_surrealdb_store', $definition->getArgument(6));
        $this->assertSame('_vectors', $definition->getArgument(7));
        $this->assertSame('cosine', $definition->getArgument(8));
        $this->assertSame(1536, $definition->getArgument(9));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_surrealdb_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $mySurrealdbStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testSurrealDbStoreWithCustomTableCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'surrealdb' => [
                        'my_surrealdb_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'username' => 'test',
                            'password' => 'test',
                            'namespace' => 'foo',
                            'database' => 'bar',
                            'table' => 'custom',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.surrealdb.my_surrealdb_store'));

        $definition = $container->getDefinition('ai.store.surrealdb.my_surrealdb_store');
        $this->assertSame([SurrealDbStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(SurrealDbStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(10, $definition->getArguments());
        $this->assertSame('foo', $definition->getArgument(0));
        $this->assertSame('bar', $definition->getArgument(1));
        $this->assertSame('test', $definition->getArgument(2));
        $this->assertSame('test', $definition->getArgument(3));
        $this->assertSame('http://127.0.0.1:8000', $definition->getArgument(4));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(5));
        $this->assertSame('http_client', (string) $definition->getArgument(5));
        $this->assertSame('custom', $definition->getArgument(6));
        $this->assertSame('_vectors', $definition->getArgument(7));
        $this->assertSame('cosine', $definition->getArgument(8));
        $this->assertSame(1536, $definition->getArgument(9));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_surrealdb_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $mySurrealdbStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testSurrealDbStoreWithNamespacedUserCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'surrealdb' => [
                        'my_surrealdb_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'username' => 'test',
                            'password' => 'test',
                            'namespace' => 'foo',
                            'database' => 'bar',
                            'table' => 'bar',
                            'vector_field' => '_vectors',
                            'metric' => 'cosine',
                            'dimensions' => 768,
                            'namespaced_user' => true,
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.surrealdb.my_surrealdb_store'));

        $definition = $container->getDefinition('ai.store.surrealdb.my_surrealdb_store');
        $this->assertSame([SurrealDbStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(SurrealDbStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(11, $definition->getArguments());
        $this->assertSame('foo', $definition->getArgument(0));
        $this->assertSame('bar', $definition->getArgument(1));
        $this->assertSame('test', $definition->getArgument(2));
        $this->assertSame('test', $definition->getArgument(3));
        $this->assertSame('http://127.0.0.1:8000', $definition->getArgument(4));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(5));
        $this->assertSame('http_client', (string) $definition->getArgument(5));
        $this->assertSame('bar', $definition->getArgument(6));
        $this->assertSame('_vectors', $definition->getArgument(7));
        $this->assertSame('cosine', $definition->getArgument(8));
        $this->assertSame(768, $definition->getArgument(9));
        $this->assertTrue($definition->getArgument(10));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_surrealdb_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $mySurrealdbStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testSurrealDbStoreWithCustomHttpClientCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'surrealdb' => [
                        'my_surrealdb_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'username' => 'test',
                            'password' => 'test',
                            'namespace' => 'foo',
                            'database' => 'bar',
                            'http_client' => 'my.scoped_http_client',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.store.surrealdb.my_surrealdb_store');
        $this->assertSame([SurrealDbStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(SurrealDbStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(10, $definition->getArguments());
        $this->assertSame('foo', $definition->getArgument(0));
        $this->assertSame('bar', $definition->getArgument(1));
        $this->assertSame('test', $definition->getArgument(2));
        $this->assertSame('test', $definition->getArgument(3));
        $this->assertSame('http://127.0.0.1:8000', $definition->getArgument(4));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(5));
        $this->assertSame('my.scoped_http_client', (string) $definition->getArgument(5));
        $this->assertSame('my_surrealdb_store', $definition->getArgument(6));
        $this->assertSame('_vectors', $definition->getArgument(7));
        $this->assertSame('cosine', $definition->getArgument(8));
        $this->assertSame(1536, $definition->getArgument(9));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_surrealdb_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $mySurrealdbStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testTypesenseStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'typesense' => [
                        'my_typesense_store' => [
                            'endpoint' => 'http://localhost:8108',
                            'api_key' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.typesense.my_typesense_store'));

        $definition = $container->getDefinition('ai.store.typesense.my_typesense_store');
        $this->assertSame([TypesenseStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(TypesenseStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());
        $this->assertSame('my_typesense_store', $definition->getArgument(0));
        $this->assertSame('http://localhost:8108', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('http_client', (string) $definition->getArgument(3));
        $this->assertSame('_vectors', $definition->getArgument(4));
        $this->assertSame(1536, $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_typesense_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myTypesenseStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testTypesenseStoreWithCustomCollectionCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'typesense' => [
                        'my_typesense_store' => [
                            'endpoint' => 'http://localhost:8108',
                            'api_key' => 'foo',
                            'collection' => 'my_collection',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.typesense.my_typesense_store'));

        $definition = $container->getDefinition('ai.store.typesense.my_typesense_store');
        $this->assertSame([TypesenseStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(TypesenseStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());
        $this->assertSame('my_collection', $definition->getArgument(0));
        $this->assertSame('http://localhost:8108', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('http_client', (string) $definition->getArgument(3));
        $this->assertSame('_vectors', $definition->getArgument(4));
        $this->assertSame(1536, $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_typesense_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myTypesenseStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testTypesenseStoreWithCustomHttpClientCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'typesense' => [
                        'my_typesense_store' => [
                            'endpoint' => 'http://localhost:8108',
                            'api_key' => 'foo',
                            'http_client' => 'my.scoped_http_client',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.typesense.my_typesense_store'));

        $definition = $container->getDefinition('ai.store.typesense.my_typesense_store');
        $this->assertSame([TypesenseStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(TypesenseStore::class, $definition->getClass());

        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());
        $this->assertSame('my_typesense_store', $definition->getArgument(0));
        $this->assertSame('http://localhost:8108', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('my.scoped_http_client', (string) $definition->getArgument(3));
        $this->assertSame('_vectors', $definition->getArgument(4));
        $this->assertSame(1536, $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_typesense_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myTypesenseStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testWeaviateStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'weaviate' => [
                        'my_weaviate_store' => [
                            'endpoint' => 'http://localhost:8080',
                            'api_key' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.weaviate.my_weaviate_store'));

        $definition = $container->getDefinition('ai.store.weaviate.my_weaviate_store');
        $this->assertSame(WeaviateStore::class, $definition->getClass());
        $this->assertSame([WeaviateStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(4, $definition->getArguments());
        $this->assertSame('my_weaviate_store', $definition->getArgument(0));
        $this->assertSame('http://localhost:8080', $definition->getArgument(1));
        $this->assertSame('bar', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('http_client', (string) $definition->getArgument(3));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_weaviate_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myWeaviateStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'weaviate' => [
                        'my_weaviate_store' => [
                            'endpoint' => 'http://localhost:8080',
                            'api_key' => 'bar',
                            'collection' => 'my_weaviate_collection',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.weaviate.my_weaviate_store'));

        $definition = $container->getDefinition('ai.store.weaviate.my_weaviate_store');
        $this->assertSame([WeaviateStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(WeaviateStore::class, $definition->getClass());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(4, $definition->getArguments());
        $this->assertSame('my_weaviate_collection', $definition->getArgument(0));
        $this->assertSame('http://localhost:8080', $definition->getArgument(1));
        $this->assertSame('bar', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('http_client', (string) $definition->getArgument(3));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_weaviate_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myWeaviateStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));

        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'weaviate' => [
                        'my_weaviate_store' => [
                            'endpoint' => 'http://localhost:8080',
                            'api_key' => 'bar',
                            'collection' => 'my_weaviate_collection',
                            'http_client' => 'scoped_http_client',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.weaviate.my_weaviate_store'));

        $definition = $container->getDefinition('ai.store.weaviate.my_weaviate_store');
        $this->assertSame([WeaviateStoreFactory::class, 'create'], $definition->getFactory());
        $this->assertSame(WeaviateStore::class, $definition->getClass());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(4, $definition->getArguments());
        $this->assertSame('my_weaviate_collection', $definition->getArgument(0));
        $this->assertSame('http://localhost:8080', $definition->getArgument(1));
        $this->assertSame('bar', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('scoped_http_client', (string) $definition->getArgument(3));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('.'.StoreInterface::class.' $my_weaviate_store'));
        $this->assertTrue($container->hasAlias(StoreInterface::class.' $myWeaviateStore'));
        $this->assertTrue($container->hasAlias(StoreInterface::class));
    }

    public function testVektorStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'vektor' => [
                        'main' => [],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.vektor.main'));

        $definition = $container->getDefinition('ai.store.vektor.main');
        $this->assertSame(VektorStore::class, $definition->getClass());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(3, $definition->getArguments());
        $this->assertSame('%kernel.project_dir%/var/share', $definition->getArgument(0));
        $this->assertSame(1536, $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('filesystem', (string) $definition->getArgument(2));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('Symfony\AI\Store\StoreInterface $main'));
        $this->assertTrue($container->hasAlias('Symfony\AI\Store\StoreInterface'));

        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'vektor' => [
                        'main' => [
                            'storage_path' => '%kernel.project_dir%/var/share/vektor',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.vektor.main'));

        $definition = $container->getDefinition('ai.store.vektor.main');
        $this->assertSame(VektorStore::class, $definition->getClass());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(3, $definition->getArguments());
        $this->assertSame('%kernel.project_dir%/var/share/vektor', $definition->getArgument(0));
        $this->assertSame(1536, $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('filesystem', (string) $definition->getArgument(2));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('Symfony\AI\Store\StoreInterface $main'));
        $this->assertTrue($container->hasAlias('Symfony\AI\Store\StoreInterface'));

        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'vektor' => [
                        'main' => [
                            'dimensions' => 764,
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.vektor.main'));

        $definition = $container->getDefinition('ai.store.vektor.main');
        $this->assertSame(VektorStore::class, $definition->getClass());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(3, $definition->getArguments());
        $this->assertSame('%kernel.project_dir%/var/share', $definition->getArgument(0));
        $this->assertSame(764, $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('filesystem', (string) $definition->getArgument(2));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => StoreInterface::class],
            ['interface' => ManagedStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.store'));

        $this->assertTrue($container->hasAlias('Symfony\AI\Store\StoreInterface $main'));
        $this->assertTrue($container->hasAlias('Symfony\AI\Store\StoreInterface'));
    }

    public function testConfigurationWithUseAttributeAsKeyWorksWithoutNormalizeKeys()
    {
        // Test that configurations using useAttributeAsKey work correctly
        // after removing redundant normalizeKeys(false) calls
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'azure' => [
                        'Test_Instance-123' => [ // Mixed case and special chars in key
                            'api_key' => 'test_key',
                            'base_url' => 'https://test.openai.azure.com/',
                            'deployment' => 'gpt-35-turbo',
                            'api_version' => '2024-02-15-preview',
                        ],
                    ],
                ],
                'agent' => [
                    'My-Agent_Name.v2' => [ // Mixed case and special chars in key
                        'model' => 'gpt-4',
                    ],
                ],
                'store' => [
                    'mongodb' => [
                        'Production_DB-v3' => [ // Mixed case and special chars in key
                            'database' => 'test_db',
                            'collection' => 'test_collection',
                            'index_name' => 'test_index',
                            'vector_field' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);

        // Verify that the services are created with the exact key names
        $this->assertTrue($container->hasDefinition('ai.platform.azure.Test_Instance-123'));
        $this->assertTrue($container->hasDefinition('ai.agent.My-Agent_Name.v2'));
        $this->assertTrue($container->hasDefinition('ai.store.mongodb.Production_DB-v3'));
    }

    public function testDecartPlatformCanBeCreatedWithCustomEndpoint()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'decart' => [
                        'api_key' => 'foo',
                        'host' => 'https://api.decart.ai/v2',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.decart'));
        $this->assertTrue($container->hasDefinition('ai.platform.model_catalog.decart'));

        $definition = $container->findDefinition('ai.platform.decart');

        $this->assertTrue($definition->isLazy());
        $this->assertSame([
            DecartFactory::class,
            'createPlatform',
        ], $definition->getFactory());
        $this->assertCount(7, $definition->getArguments());
        $this->assertSame('foo', $definition->getArgument(0));
        $this->assertSame('https://api.decart.ai/v2', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('ai.platform.model_catalog.decart', (string) $definition->getArgument(3));
        $this->assertNull($definition->getArgument(4));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(5));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => PlatformInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.platform'));
        $this->assertSame([['name' => 'decart.default'], ['name' => 'decart']], $definition->getTag('ai.platform'));

        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $decart'));
        $this->assertTrue($container->hasAlias(PlatformInterface::class));
    }

    public function testMiniMaxPlatformCanBeCreatedWithCustomEndpoint()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'minimax' => [
                        'api_key' => 'minimax_key_full',
                        'endpoint' => 'https://api.minimax.io/v2',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.minimax'));
        $this->assertTrue($container->hasDefinition('ai.platform.model_catalog.minimax'));

        $definition = $container->findDefinition('ai.platform.minimax');

        $this->assertTrue($definition->isLazy());
        $this->assertSame([
            MiniMaxFactory::class,
            'createPlatform',
        ], $definition->getFactory());
        $this->assertCount(7, $definition->getArguments());
        $this->assertSame('minimax_key_full', $definition->getArgument(0));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(1));
        $this->assertSame('http_client', (string) $definition->getArgument(1));
        $this->assertSame('https://api.minimax.io/v2', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('ai.platform.model_catalog.minimax', (string) $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('ai.platform.contract.minimax', (string) $definition->getArgument(4));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(5));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(5));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => PlatformInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.platform'));
        $this->assertSame([['name' => 'minimax.default'], ['name' => 'minimax']], $definition->getTag('ai.platform'));

        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $minimax'));
        $this->assertTrue($container->hasAlias(PlatformInterface::class));
    }

    public function testVeniceRegistersItsJobClient()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'venice' => [
                        'api_key' => 'venice_key',
                        'endpoint' => 'https://api.venice.ai/api/v2/',
                    ],
                ],
            ],
        ]);

        $definition = $container->findDefinition('ai.platform.job_client.venice');

        $this->assertSame([VeniceFactory::class, 'createJobClient'], $definition->getFactory());
        $this->assertSame('venice_key', $definition->getArgument(0));
        $this->assertSame('https://api.venice.ai/api/v2/', $definition->getArgument(1));
        $this->assertSame([['key' => 'venice.default'], ['key' => 'venice']], $definition->getTag('ai.platform.job_client'));

        $this->assertTrue($container->hasAlias(JobClientInterface::class.' $venice'));
    }

    public function testHiggsfieldRegistersItsJobClient()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'higgsfield' => [
                        'api_key' => 'higgsfield_key',
                        'api_secret' => 'higgsfield_secret',
                    ],
                ],
            ],
        ]);

        $definition = $container->findDefinition('ai.platform.job_client.higgsfield');

        $this->assertSame([HiggsfieldFactory::class, 'createJobClient'], $definition->getFactory());
        $this->assertSame('higgsfield_key', $definition->getArgument(0));
        $this->assertSame('higgsfield_secret', $definition->getArgument(1));
        $this->assertSame([['key' => 'higgsfield.default'], ['key' => 'higgsfield']], $definition->getTag('ai.platform.job_client'));

        $this->assertTrue($container->hasAlias(JobClientInterface::class.' $higgsfield'));
    }

    /**
     * A worker resolving a stored handle holds the handle, not the invocation that produced it, so
     * the job client is reachable on its own and tagged with the provider name the handle carries.
     */
    public function testMiniMaxRegistersItsJobClient()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'minimax' => [
                        'api_key' => 'minimax_key_full',
                        'endpoint' => 'https://api.minimax.io/v2',
                    ],
                ],
            ],
        ]);

        $definition = $container->findDefinition('ai.platform.job_client.minimax');

        $this->assertSame([MiniMaxFactory::class, 'createJobClient'], $definition->getFactory());
        $this->assertSame('minimax_key_full', $definition->getArgument(0));
        $this->assertSame('https://api.minimax.io/v2', $definition->getArgument(2));
        $this->assertSame([['key' => 'minimax.default'], ['key' => 'minimax']], $definition->getTag('ai.platform.job_client'));

        $this->assertTrue($container->hasAlias(JobClientInterface::class.' $minimax'));
    }

    /**
     * A batch is resolved long after the request that submitted it, so the client is reachable on its own.
     */
    public function testOpenAiRegistersItsJobClient()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'api_key' => 'sk-openai_key_full',
                        'region' => 'EU',
                    ],
                ],
            ],
        ]);

        $definition = $container->findDefinition('ai.platform.job_client.openai');

        $this->assertSame([OpenAiFactory::class, 'createJobClient'], $definition->getFactory());
        $this->assertSame('sk-openai_key_full', $definition->getArgument(0));
        $this->assertSame('EU', $definition->getArgument(2));
        $this->assertCount(3, $definition->getArguments());
        $this->assertSame([['key' => 'openai.default'], ['key' => 'openai']], $definition->getTag('ai.platform.job_client'));

        $this->assertTrue($container->hasAlias(JobClientInterface::class.' $openai'));
    }

    public function testPlatformCanBeConfiguredWithNamedInstances()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'gemini' => [
                        'default' => [
                            'api_key' => 'gemini_key',
                        ],
                        'secondary' => [
                            'api_key' => 'gemini_secondary_key',
                            'http_client' => 'app.http_client',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertSame('ai.platform.gemini.default', (string) $container->getAlias('ai.platform.gemini'));

        $definition = $container->getDefinition('ai.platform.gemini.default');
        $this->assertSame('gemini_key', $definition->getArgument(0));
        $this->assertSame([['name' => 'gemini.default'], ['name' => 'gemini']], $definition->getTag('ai.platform'));

        $definition = $container->getDefinition('ai.platform.gemini.secondary');
        $this->assertSame('gemini_secondary_key', $definition->getArgument(0));
        $this->assertEquals(new Reference('app.http_client', ContainerInterface::NULL_ON_INVALID_REFERENCE), $definition->getArgument(1));
        $this->assertSame([['name' => 'gemini.secondary']], $definition->getTag('ai.platform'));

        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $gemini'));
        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $geminiDefault'));
        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $geminiSecondary'));
    }

    public function testDefaultInstanceOfNamedPlatformIsAliasedToThePlatformType()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'azure' => [
                        'default' => [
                            'api_key' => 'azure_key',
                            'base_url' => 'myazure.openai.azure.com/',
                            'deployment' => 'gpt-4o',
                            'api_version' => '2024-02-15-preview',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.platform.azure.default'));
        $this->assertSame('ai.platform.azure.default', (string) $container->getAlias('ai.platform.azure'));
        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $azure'));
        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $azureDefault'));
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('providePlatformConfigs')]
    public function testProviderIsNamedAfterThePlatformInstance(string $type, array $config)
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    $type => ['default' => $config, 'second' => $config],
                ],
            ],
        ]);

        foreach (['default' => $type, 'second' => $type.'.second'] as $instance => $expectedName) {
            $definition = $container->getDefinition('ai.platform.'.$type.'.'.$instance);
            $factory = $definition->getFactory();

            $names = [];
            foreach ((new \ReflectionMethod($factory[0], $factory[1]))->getParameters() as $parameter) {
                if ('name' === $parameter->getName()) {
                    $names[] = $definition->getArgument($parameter->getPosition());
                }
            }

            $this->assertSame([$expectedName], $names);
            $this->assertCount(1, array_keys($definition->getArguments(), $expectedName, true));

            $jobClientId = 'ai.platform.job_client.'.$type.'.'.$instance;
            if ($container->hasDefinition($jobClientId)) {
                $this->assertContains(['key' => $expectedName], $container->getDefinition($jobClientId)->getTag('ai.platform.job_client'));
            }
        }
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function providePlatformConfigs(): iterable
    {
        yield 'albert' => ['albert', ['api_key' => 'key', 'base_url' => 'https://albert.example.com']];
        yield 'amazeeai' => ['amazeeai', ['api_key' => 'key', 'base_url' => 'https://amazeeai.example.com']];
        yield 'azure' => ['azure', ['api_key' => 'key', 'base_url' => 'azure.example.com', 'deployment' => 'gpt', 'api_version' => '2024-02-15-preview']];
        yield 'bedrock invoke model' => ['bedrock', []];
        yield 'bedrock mantle' => ['bedrock', ['api' => 'completions', 'api_key' => 'key']];
        yield 'cartesia' => ['cartesia', ['api_key' => 'key', 'version' => '2025-04-16']];
        yield 'dockermodelrunner' => ['dockermodelrunner', []];
        yield 'generic' => ['generic', ['base_url' => 'https://generic.example.com']];
        yield 'higgsfield' => ['higgsfield', ['api_key' => 'key', 'api_secret' => 'secret']];
        yield 'lmstudio' => ['lmstudio', []];
        yield 'mock' => ['mock', ['responses' => 'app.mock_responses']];
        yield 'ollama' => ['ollama', []];
        yield 'openresponses' => ['openresponses', ['base_url' => 'https://responses.example.com']];
        yield 'transformersphp' => ['transformersphp', []];

        foreach (['anthropic', 'cerebras', 'cohere', 'decart', 'deepgram', 'deepseek', 'edenai', 'elevenlabs', 'fireworks', 'gemini', 'huggingface', 'minimax', 'mistral', 'openai', 'openrouter', 'ovh', 'perplexity', 'scaleway', 'together', 'typesafe', 'venice', 'vertexai', 'voyage'] as $type) {
            yield $type => [$type, ['api_key' => 'sk-key']];
        }
    }

    public function testFailoverKeepsTheProviderNamesOfItsPlatforms()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'default' => ['api_key' => 'sk-default'],
                        'eu' => ['api_key' => 'sk-eu', 'region' => 'EU'],
                    ],
                    'failover' => [
                        'main' => [
                            'platforms' => ['ai.platform.openai', 'ai.platform.openai.eu'],
                        ],
                    ],
                ],
            ],
        ]);

        $providers = $container->getDefinition('ai.platform.failover.main')->getArgument(0);

        $this->assertSame('openai', $providers[0]->getArgument(6));
        $this->assertSame('openai.eu', $providers[1]->getArgument(6));
    }

    public function testNamedEdenAiJobClientUsesTheNameOfItsPlatform()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'edenai' => [
                        'eu' => ['api_key' => 'edenai-test-key'],
                    ],
                ],
            ],
        ]);

        $this->assertSame('edenai.eu', $container->getDefinition('ai.platform.job_client.edenai.eu')->getArgument(3));
    }

    public function testPlatformWithoutRequiredOptionsCanBeConfiguredWithNull()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'ollama' => null,
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.ollama'));
    }

    public function testNamedPlatformInstanceRegistersItsJobClient()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'eu' => [
                            'api_key' => 'sk-openai_key_full',
                            'region' => 'EU',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.platform.openai.eu'));

        $definition = $container->getDefinition('ai.platform.job_client.openai.eu');
        $this->assertSame('sk-openai_key_full', $definition->getArgument(0));
        $this->assertSame([['key' => 'openai.eu']], $definition->getTag('ai.platform.job_client'));

        $this->assertTrue($container->hasAlias(JobClientInterface::class.' $openaiEu'));
    }

    public function testGeminiRegistersItsJobClient()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'gemini' => [
                        'default' => [
                            'api_key' => 'gemini_key_full',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.platform.job_client.gemini.default');

        $this->assertSame([GeminiFactory::class, 'createJobClient'], $definition->getFactory());
        $this->assertSame('gemini_key_full', $definition->getArgument(0));
        $this->assertCount(2, $definition->getArguments());
        $this->assertSame([['key' => 'gemini.default'], ['key' => 'gemini']], $definition->getTag('ai.platform.job_client'));

        $this->assertTrue($container->hasAlias(JobClientInterface::class.' $gemini'));
    }

    public function testNamedGeminiInstanceRegistersItsJobClient()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'gemini' => [
                        'eu' => [
                            'api_key' => 'gemini_eu_key',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.platform.job_client.gemini.eu');
        $this->assertSame('gemini_eu_key', $definition->getArgument(0));
        $this->assertSame([['key' => 'gemini.eu']], $definition->getTag('ai.platform.job_client'));

        $this->assertTrue($container->hasAlias(JobClientInterface::class.' $geminiEu'));
    }

    public function testBedrockMantlePlatformUsesCompletionsRouteByDefault()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'bedrock' => [
                        'default' => [
                            'api' => 'completions',
                            'api_key' => 'bedrock_api_key',
                            'region' => 'eu-central-1',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.platform.bedrock.default'));

        $definition = $container->getDefinition('ai.platform.bedrock.default');

        $this->assertTrue($definition->isLazy());
        $this->assertSame([
            BedrockMantleFactory::class,
            'createPlatform',
        ], $definition->getFactory());
        $this->assertCount(12, $definition->getArguments());
        $this->assertSame('bedrock_api_key', $definition->getArgument(0));
        $this->assertSame('eu-central-1', $definition->getArgument(1));
        $this->assertSame('completions', $definition->getArgument(2));
        $this->assertNull($definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('http_client', (string) $definition->getArgument(4));
        $this->assertSame('ai.platform.model_catalog.bedrock.completions', (string) $definition->getArgument(5));
        $this->assertNull($definition->getArgument(6));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(7));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(7));
        $this->assertNull($definition->getArgument(8));
        $this->assertNull($definition->getArgument(9));
        $this->assertSame([['name' => 'bedrock.default'], ['name' => 'bedrock']], $definition->getTag('ai.platform'));
    }

    public function testBedrockMantlePlatformCanTargetResponsesRouteWithSigV4()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'bedrock' => [
                        'gemma' => [
                            'api' => 'responses',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.platform.bedrock.gemma'));

        $definition = $container->getDefinition('ai.platform.bedrock.gemma');

        $this->assertSame([
            BedrockMantleFactory::class,
            'createPlatform',
        ], $definition->getFactory());

        // Without an API key the bridge falls back to AWS SigV4 signing.
        $this->assertNull($definition->getArgument(0));
        $this->assertSame('us-west-2', $definition->getArgument(1));
        $this->assertSame('responses', $definition->getArgument(2));
        $this->assertSame([['name' => 'bedrock.gemma']], $definition->getTag('ai.platform'));
    }

    public function testBedrockMantlePlatformCanTargetAnthropicMessagesRoute()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'bedrock' => [
                        'claude' => [
                            'api' => 'messages',
                            'api_key' => 'bedrock_api_key',
                            'region' => 'us-east-1',
                            'cache_retention' => 'long',
                            'workspace' => 'proj_example',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.platform.bedrock.claude'));

        $definition = $container->getDefinition('ai.platform.bedrock.claude');

        $this->assertSame([
            BedrockMantleFactory::class,
            'createPlatform',
        ], $definition->getFactory());
        $this->assertCount(12, $definition->getArguments());
        $this->assertSame('bedrock_api_key', $definition->getArgument(0));
        $this->assertSame('us-east-1', $definition->getArgument(1));
        $this->assertSame('messages', $definition->getArgument(2));
        $this->assertSame('long', $definition->getArgument(8));
        $this->assertSame('proj_example', $definition->getArgument(9));
        $this->assertSame([['name' => 'bedrock.claude']], $definition->getTag('ai.platform'));
    }

    public function testBedrockMantleCanReferenceAnExplicitModelCatalog()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'bedrock' => [
                        'claude' => [
                            'api' => 'messages',
                            'api_key' => 'bedrock_api_key',
                            'model_catalog' => 'ai.platform.model_catalog.bedrock.messages',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.platform.bedrock.claude');

        $this->assertInstanceOf(Reference::class, $definition->getArgument(5));
        $this->assertSame('ai.platform.model_catalog.bedrock.messages', (string) $definition->getArgument(5));
    }

    public function testBedrockMantleRejectsMessagesOnlyOptionsOnOtherRoutes()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "cache_retention" and "workspace" options are only supported with "api: messages".');

        $this->buildContainer([
            'ai' => [
                'platform' => [
                    'bedrock' => [
                        'default' => [
                            'api' => 'completions',
                            'api_key' => 'bedrock_api_key',
                            'workspace' => 'proj_example',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testBedrockRejectsMixingInvokeModelAndMantleOptions()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('belong to different inference engines and cannot be combined');

        $this->buildContainer([
            'ai' => [
                'platform' => [
                    'bedrock' => [
                        'default' => [
                            'bedrock_runtime_client' => 'async_aws.client.bedrock_runtime',
                            'api_key' => 'bedrock_api_key',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testBedrockDefaultsToTheInvokeModelEngine()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'bedrock' => ['default' => []],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.platform.bedrock.default');

        $this->assertSame([BedrockFactory::class, 'createPlatform'], $definition->getFactory());
        $this->assertCount(5, $definition->getArguments());
        $this->assertSame('ai.platform.model_catalog.bedrock', (string) $definition->getArgument(1));
    }

    public function testOllamaNumCtxCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'ollama' => [
                        'endpoint' => 'http://127.0.0.1:11434',
                        'num_ctx' => 8192,
                    ],
                ],
            ],
        ]);

        $this->assertSame(8192, $container->findDefinition('ai.platform.ollama')->getArgument(8));
    }

    public function testOllamaCanBeConfigured()
    {
        // Main use case (local Ollama)
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'ollama' => [
                        'endpoint' => 'http://127.0.0.1:11434',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.ollama'));

        $definition = $container->findDefinition('ai.platform.ollama');
        $this->assertSame([OllamaFactory::class, 'createPlatform'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(9, $definition->getArguments());
        $this->assertNull($definition->getArgument(8));
        $this->assertSame([OllamaFactory::class, 'createModelCatalog'], $definition->getArgument(7)->getFactory());
        $this->assertSame('http://127.0.0.1:11434', $definition->getArgument(0));
        $this->assertNull($definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('ai.platform.contract.ollama', (string) $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(4));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => PlatformInterface::class]], $definition->getTag('proxy'));

        // Ollama.com usage (with API key)
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'ollama' => [
                        'endpoint' => 'https://ollama.com',
                        'api_key' => 'foo',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.ollama'));

        $definition = $container->findDefinition('ai.platform.ollama');
        $this->assertSame([OllamaFactory::class, 'createPlatform'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(9, $definition->getArguments());
        $this->assertSame('https://ollama.com', $definition->getArgument(0));
        $this->assertSame('foo', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('ai.platform.contract.ollama', (string) $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(4));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => PlatformInterface::class]], $definition->getTag('proxy'));

        // Custom HTTPClient
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'ollama' => [
                        'http_client' => 'foo',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.ollama'));

        $definition = $container->findDefinition('ai.platform.ollama');
        $this->assertSame([OllamaFactory::class, 'createPlatform'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(9, $definition->getArguments());
        $this->assertNull($definition->getArgument(0));
        $this->assertNull($definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('foo', (string) $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('ai.platform.contract.ollama', (string) $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(4));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => PlatformInterface::class]], $definition->getTag('proxy'));
    }

    #[TestDox('Agent definition arguments match the Agent constructor signature')]
    public function testAgentDefinitionHasNoSurplusArguments()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'tools' => true,
                    ],
                ],
            ],
        ]);

        $arguments = $container->getDefinition('ai.agent.test_agent')->getArguments();

        $this->assertTrue(array_is_list($arguments));
        $this->assertCount((new \ReflectionMethod(Agent::class, '__construct'))->getNumberOfParameters(), $arguments);
        $this->assertSame('test_agent', $arguments[4]);
    }

    /**
     * Tests that processor tags use the full agent ID (ai.agent.my_agent) instead of just the agent name (my_agent).
     * This regression test prevents issues where processors would not be correctly associated with their agents.
     */
    #[TestDox('Processor tags use the full agent ID instead of just the agent name')]
    public function testProcessorTagsUseFullAgentId()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'tools' => [
                            ['service' => 'some_tool', 'description' => 'Test tool'],
                        ],
                        'prompt' => 'You are a test assistant.',
                    ],
                ],
            ],
        ]);

        $agentId = 'ai.agent.test_agent';

        // The toolbox is passed to the agent itself instead of being registered as a processor
        $agentDefinition = $container->getDefinition($agentId);
        $this->assertSame('ai.toolbox.test_agent', (string) $agentDefinition->getArgument(5));

        // Test system prompt processor tags
        $systemPromptDefinition = $container->getDefinition('ai.agent.test_agent.system_prompt_processor');
        $systemPromptTags = $systemPromptDefinition->getTag('ai.agent.input_processor');
        $this->assertNotEmpty($systemPromptTags, 'System prompt processor should have input processor tags');
        $this->assertSame($agentId, $systemPromptTags[0]['agent'], 'System prompt processor tag should use full agent ID');
    }

    #[TestDox('Processors work correctly with multiple agents')]
    public function testMultipleAgentsWithProcessors()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'first_agent' => [
                        'model' => 'gpt-4',
                        'tools' => [
                            ['service' => 'tool_one', 'description' => 'Tool for first agent'],
                        ],
                        'prompt' => 'First agent prompt',
                    ],
                    'second_agent' => [
                        'model' => 'claude-3-opus-20240229',
                        'tools' => [
                            ['service' => 'tool_two', 'description' => 'Tool for second agent'],
                        ],
                        'prompt' => 'Second agent prompt',
                    ],
                ],
            ],
        ]);

        // Check that each agent has its own properly tagged processors
        $firstAgentId = 'ai.agent.first_agent';
        $secondAgentId = 'ai.agent.second_agent';

        // Each agent receives its own toolbox
        $this->assertSame('ai.toolbox.first_agent', (string) $container->getDefinition($firstAgentId)->getArgument(5));
        $this->assertSame('ai.toolbox.second_agent', (string) $container->getDefinition($secondAgentId)->getArgument(5));

        // First agent system prompt processor
        $firstSystemPrompt = $container->getDefinition('ai.agent.first_agent.system_prompt_processor');
        $firstSystemTags = $firstSystemPrompt->getTag('ai.agent.input_processor');
        $this->assertSame($firstAgentId, $firstSystemTags[0]['agent']);
        $this->assertCount(3, array_filter($firstSystemPrompt->getArguments()));

        // Second agent system prompt processor
        $secondSystemPrompt = $container->getDefinition('ai.agent.second_agent.system_prompt_processor');
        $secondSystemTags = $secondSystemPrompt->getTag('ai.agent.input_processor');
        $this->assertSame($secondAgentId, $secondSystemTags[0]['agent']);
        $this->assertCount(3, array_filter($secondSystemPrompt->getArguments()));
    }

    public function testToolResultConverterIsPassedToAgent()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'tools' => true,
                    ],
                ],
            ],
        ]);

        $agentDefinition = $container->getDefinition('ai.agent.test_agent');

        $this->assertEquals(new Reference('ai.tool_result_converter'), $agentDefinition->getArgument(10));
    }

    public function testMaxToolCallsDefaultsToFifty()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'tools' => true,
                    ],
                ],
            ],
        ]);

        $agentDefinition = $container->getDefinition('ai.agent.test_agent');

        $this->assertSame(50, $agentDefinition->getArgument(7));
    }

    /**
     * @return iterable<string, array{int|null}>
     */
    public static function provideMaxToolCalls(): iterable
    {
        yield 'custom limit' => [25];
        yield 'unbounded' => [null];
    }

    #[DataProvider('provideMaxToolCalls')]
    public function testMaxToolCallsCanBeConfigured(?int $maxToolCalls)
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'tools' => true,
                        'max_tool_calls' => $maxToolCalls,
                    ],
                ],
            ],
        ]);

        $agentDefinition = $container->getDefinition('ai.agent.test_agent');

        $this->assertSame($maxToolCalls, $agentDefinition->getArgument(7));
    }

    public function testToolCallsNeedNoApprovalByDefault()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'tools' => true,
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.agent.test_agent.suspend_tool_calls_listener'));
    }

    public function testRequiredApprovalNeedsTools()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The agent "test_agent" requires the approval of tool calls, but has no tools.');

        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'require_approval' => true,
                    ],
                ],
            ],
        ]);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function provideInvalidRequiredApprovals(): iterable
    {
        yield 'string' => ['delete_file', 'Expected "array", but got "string"'];
        yield 'null' => [null, 'The "require_approval" option must not be empty'];
        yield 'empty list' => [[], 'The "require_approval" option must not be empty'];
        yield 'empty tool name' => [[''], 'cannot contain an empty value'];
        yield 'unknown option' => [['tool' => 'delete_file'], 'Unrecognized option "tool"'];
        yield 'unknown effect' => [['effects' => ['dangerous']], 'The value "dangerous" is not allowed'];
        yield 'service with effects' => [['service' => 'app.policy', 'effects' => ['destructive']], 'cannot be combined'];
        yield 'tool required and excepted' => [['tools' => ['delete_file'], 'except' => ['delete_file']], 'cannot be listed in both'];
    }

    public function testToolEffectsNeedNameAndDescription()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "effects" option is only supported together with "name" and "description".');

        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'tools' => [['service' => 'my_tool', 'effects' => ['read_only']]],
                    ],
                ],
            ],
        ]);
    }

    #[DataProvider('provideInvalidRequiredApprovals')]
    public function testInvalidRequiredApproval(mixed $requireApproval, string $message)
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'tools' => true,
                        'require_approval' => $requireApproval,
                    ],
                ],
            ],
        ]);
    }

    #[TestDox('Processors work correctly when using the default toolbox')]
    public function testToolboxWithoutExplicitToolsDefined()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'agent_with_tools' => [
                        'model' => 'gpt-4',
                        'tools' => true,
                    ],
                ],
            ],
        ]);

        $agentId = 'ai.agent.agent_with_tools';

        // When using the default toolbox, it is passed to the agent as the toolbox argument
        $this->assertTrue($container->hasDefinition('ai.toolbox.agent_with_tools'));
        $this->assertSame('ai.toolbox.agent_with_tools', (string) $container->getDefinition($agentId)->getArgument(5));
    }

    #[TestDox('Tool execution strategy defaults to the sequential executor provided by the agent itself')]
    public function testToolExecutionStrategyDefaultsToSequential()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => true,
                    ],
                ],
            ],
        ]);

        // Without an execution strategy the agent does not receive a tool executor and falls back
        // to its built-in SequentialToolExecutor, so no dedicated executor service is registered.
        $this->assertFalse($container->hasDefinition('ai.tool_executor.my_agent'));
        $this->assertNull($container->getDefinition('ai.agent.my_agent')->getArgument(6));
    }

    #[TestDox('Tool execution strategy "sequential" keeps the agent default without a dedicated executor')]
    public function testToolExecutionStrategyCanBeSetToSequentialExplicitly()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => [
                            'enabled' => true,
                            'execution_strategy' => 'sequential',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.tool_executor.my_agent'));
        $this->assertNull($container->getDefinition('ai.agent.my_agent')->getArgument(6));
    }

    #[TestDox('Tool execution strategy "fiber" wires a FiberToolExecutor')]
    public function testToolExecutionStrategyCanBeSetToFiber()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => [
                            'enabled' => true,
                            'execution_strategy' => 'fiber',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.tool_executor.my_agent'));
        $executorDefinition = $container->getDefinition('ai.tool_executor.my_agent');
        $this->assertSame(FiberToolExecutor::class, $executorDefinition->getClass());
        $this->assertSame([], $executorDefinition->getArguments());
        $this->assertSame('ai.toolbox.my_agent', (string) $container->getDefinition('ai.agent.my_agent')->getArgument(5));

        $strategyArg = $container->getDefinition('ai.agent.my_agent')->getArgument(6);
        $this->assertInstanceOf(Reference::class, $strategyArg);
        $this->assertSame('ai.tool_executor.my_agent', (string) $strategyArg);
    }

    #[TestDox('Tool execution strategy "amp" wires an AmpToolExecutor')]
    public function testToolExecutionStrategyCanBeSetToAmp()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => [
                            'enabled' => true,
                            'execution_strategy' => 'amp',
                        ],
                    ],
                ],
            ],
        ]);

        $executorDefinition = $container->getDefinition('ai.tool_executor.my_agent');
        $this->assertSame(AmpToolExecutor::class, $executorDefinition->getClass());
        $this->assertSame([], $executorDefinition->getArguments());
        $this->assertSame('ai.tool_executor.my_agent', (string) $container->getDefinition('ai.agent.my_agent')->getArgument(6));
    }

    #[TestDox('Tool execution strategy accepts a custom service ID')]
    public function testToolExecutionStrategyCanBeSetToCustomServiceId()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => [
                            'enabled' => true,
                            'execution_strategy' => 'app.my_custom_executor',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.tool_executor.my_agent'));
        $strategyArg = $container->getDefinition('ai.agent.my_agent')->getArgument(6);
        $this->assertInstanceOf(Reference::class, $strategyArg);
        $this->assertSame('app.my_custom_executor', (string) $strategyArg);
    }

    #[TestDox('Tool execution strategy alone enables the toolbox with all tagged tools')]
    public function testToolExecutionStrategyWithoutEnabledFlagEnablesTools()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => [
                            'execution_strategy' => 'fiber',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.toolbox.my_agent'));
        $this->assertTrue($container->hasDefinition('ai.tool_executor.my_agent'));
        $this->assertSame('ai.tool_executor.my_agent', (string) $container->getDefinition('ai.agent.my_agent')->getArgument(6));
    }

    #[TestDox('Tool execution strategy does not override an explicitly disabled toolbox')]
    public function testToolExecutionStrategyRespectsExplicitlyDisabledTools()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => [
                            'enabled' => false,
                            'execution_strategy' => 'fiber',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.toolbox.my_agent'));
        $this->assertFalse($container->hasDefinition('ai.tool_executor.my_agent'));
    }

    public function testToolSchemaFactoryDecoratesThePlatformSchemaFactory()
    {
        $container = $this->buildContainer(['ai' => []]);

        $this->assertSame('ai.toolbox.json_schema_factory', (string) $container->getDefinition('ai.tool_factory')->getArgument(0));
        $this->assertSame(\Symfony\AI\Agent\Toolbox\MapToolArgumentsSchemaFactory::class, $container->getDefinition('ai.toolbox.json_schema_factory')->getClass());
        $this->assertSame('ai.platform.json_schema_factory', (string) $container->getDefinition('ai.toolbox.json_schema_factory')->getArgument(0));
    }

    public function testServiceToolSchemaHidesTheInjectedToolCall()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => [
                            ['service' => 'app.call_id_tool', 'name' => 'lookup', 'description' => 'Look up a record'],
                        ],
                    ],
                ],
            ],
        ]);
        $tool = new class {
            public function __invoke(string $query, ToolCall $toolCall): string
            {
                return $query.':'.$toolCall->getId();
            }
        };
        $container->set('app.call_id_tool', $tool);
        $container->setAlias('logger', LoggerInterface::class);
        $container->register('property_info', PropertyInfoExtractor::class);
        $container->register('property_info.reflection_extractor', ReflectionExtractor::class);
        $container->register('serializer.mapping.class_metadata_factory', ClassMetadataFactory::class)
            ->setArguments([new Definition(AttributeLoader::class)]);
        $container->getDefinition('ai.toolbox.my_agent')->setPublic(true);
        $container->compile();
        $toolbox = $container->get('ai.toolbox.my_agent');
        $this->assertInstanceOf(ToolboxInterface::class, $toolbox);
        $schema = $toolbox->getTools()[0]->getParameters();

        $this->assertSame(['query'], array_keys($schema['properties']));
        $this->assertSame(['query'], $schema['required']);
        $result = $toolbox->execute(new ToolCall('real_id', 'lookup', ['query' => 'record', 'toolCall' => 'spoofed']));
        $this->assertSame('record:real_id', $result->getResult());
    }

    public function testServiceToolSchemaHidesTheInjectedSourceCollection()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => [
                            ['service' => 'app.sources_tool', 'name' => 'lookup', 'description' => 'Look up a record'],
                        ],
                    ],
                ],
            ],
        ]);
        $tool = new class {
            public function __invoke(string $query, SourceCollection $sources): string
            {
                $sources->add(new Source($query, 'https://example.com/'.$query, 'content'));

                return 'found:'.$query;
            }
        };
        $container->set('app.sources_tool', $tool);
        $container->setAlias('logger', LoggerInterface::class);
        $container->register('property_info', PropertyInfoExtractor::class);
        $container->register('property_info.reflection_extractor', ReflectionExtractor::class);
        $container->register('serializer.mapping.class_metadata_factory', ClassMetadataFactory::class)
            ->setArguments([new Definition(AttributeLoader::class)]);
        $container->getDefinition('ai.toolbox.my_agent')->setPublic(true);
        $container->compile();
        $toolbox = $container->get('ai.toolbox.my_agent');
        $this->assertInstanceOf(ToolboxInterface::class, $toolbox);
        $schema = $toolbox->getTools()[0]->getParameters();

        $this->assertSame(['query'], array_keys($schema['properties']));
        $this->assertSame(['query'], $schema['required']);
        $result = $toolbox->execute(new ToolCall('real_id', 'lookup', ['query' => 'record', 'sources' => 'spoofed']));
        $this->assertSame('found:record', $result->getResult());
        $this->assertCount(1, $result->getSources());
        $this->assertSame('https://example.com/record', $result->getSources()->all()[0]->getReference());
    }

    public function testAgentWithoutToolsConfigDoesNotRegisterToolbox()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.toolbox.my_agent'));
        $this->assertFalse($container->hasDefinition('ai.toolbox.my_agent.memory_factory'));
        $this->assertFalse($container->hasDefinition('ai.toolbox.my_agent.chain_factory'));
        $this->assertFalse($container->hasDefinition('ai.fault_tolerant_toolbox.my_agent'));
    }

    public function testToolsNullDoesNotRegisterToolbox()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => null,
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.toolbox.my_agent'));
    }

    public function testToolsFalseDoesNotRegisterToolbox()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => false,
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.toolbox.my_agent'));
    }

    public function testToolsEmptyListDoesNotRegisterToolbox()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => [],
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.toolbox.my_agent'));
    }

    public function testToolsTrueRegistersToolboxWithAllTaggedTools()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => true,
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.toolbox.my_agent'));
        $this->assertSame('ai.toolbox.my_agent', (string) $container->getDefinition('ai.agent.my_agent')->getArgument(5));

        $toolboxDefinition = $container->getDefinition('ai.toolbox.my_agent');
        $this->assertInstanceOf(ChildDefinition::class, $toolboxDefinition);
        $this->assertSame('ai.toolbox.abstract', $toolboxDefinition->getParent());
        $this->assertArrayNotHasKey('index_0', $toolboxDefinition->getArguments(), 'Tools argument should not be replaced, so the tagged iterator of the abstract definition applies');
    }

    public function testToolsEnabledArrayFormRegistersToolbox()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => ['enabled' => true],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.toolbox.my_agent'));

        $toolboxDefinition = $container->getDefinition('ai.toolbox.my_agent');
        $this->assertArrayNotHasKey('index_0', $toolboxDefinition->getArguments(), 'Tools argument should not be replaced, so the tagged iterator of the abstract definition applies');
    }

    public function testToolsExplicitListRegistersOnlyConfiguredTools()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => ['some_service'],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.toolbox.my_agent'));

        $toolboxDefinition = $container->getDefinition('ai.toolbox.my_agent');
        $this->assertEquals([new Reference('some_service')], $toolboxDefinition->getArgument(0));
    }

    public function testIncludeToolsWithoutToolsThrowsException()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Agent "my_agent" has "prompt.include_tools" enabled, but no tools are configured.');

        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'prompt' => [
                            'text' => 'You are a helpful assistant.',
                            'include_tools' => true,
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testElevenLabsPlatformCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'elevenlabs' => [
                        'api_key' => 'foo',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.elevenlabs'));

        $definition = $container->findDefinition('ai.platform.elevenlabs');
        $this->assertSame([ElevenLabsFactory::class, 'createPlatform'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(8, $definition->getArguments());
        $this->assertSame([ElevenLabsFactory::class, 'createModelCatalog'], $definition->getArgument(7)->getFactory());
        $this->assertSame('https://api.elevenlabs.io/v1/', $definition->getArgument(0));
        $this->assertSame('foo', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('ai.platform.contract.elevenlabs', (string) $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(4));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => PlatformInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.platform'));
        $this->assertSame([['name' => 'elevenlabs.default'], ['name' => 'elevenlabs']], $definition->getTag('ai.platform'));

        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $elevenlabs'));
        $this->assertTrue($container->hasAlias(PlatformInterface::class));

        // Custom endpoint (v2, etc) + API key
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'elevenlabs' => [
                        'endpoint' => 'https://api.elevenlabs.io/v2/',
                        'api_key' => 'foo',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.elevenlabs'));

        $definition = $container->findDefinition('ai.platform.elevenlabs');
        $this->assertSame([ElevenLabsFactory::class, 'createPlatform'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(8, $definition->getArguments());
        $this->assertSame('https://api.elevenlabs.io/v2/', $definition->getArgument(0));
        $this->assertSame('foo', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('ai.platform.contract.elevenlabs', (string) $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(4));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => PlatformInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.platform'));
        $this->assertSame([['name' => 'elevenlabs.default'], ['name' => 'elevenlabs']], $definition->getTag('ai.platform'));

        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $elevenlabs'));
        $this->assertTrue($container->hasAlias(PlatformInterface::class));

        // Custom http client + API key
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'elevenlabs' => [
                        'api_key' => 'foo',
                        'http_client' => 'foo',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.elevenlabs'));

        $definition = $container->findDefinition('ai.platform.elevenlabs');
        $this->assertSame([ElevenLabsFactory::class, 'createPlatform'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(8, $definition->getArguments());
        $this->assertSame('https://api.elevenlabs.io/v1/', $definition->getArgument(0));
        $this->assertSame('foo', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('foo', (string) $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('ai.platform.contract.elevenlabs', (string) $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(4));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => PlatformInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.platform'));
        $this->assertSame([['name' => 'elevenlabs.default'], ['name' => 'elevenlabs']], $definition->getTag('ai.platform'));

        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $elevenlabs'));
        $this->assertTrue($container->hasAlias(PlatformInterface::class));

        // Scoped http client (already configured with API key)
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'elevenlabs' => [
                        'http_client' => 'custom_scoped',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.elevenlabs'));

        $definition = $container->findDefinition('ai.platform.elevenlabs');
        $this->assertSame([ElevenLabsFactory::class, 'createPlatform'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(8, $definition->getArguments());
        $this->assertSame('https://api.elevenlabs.io/v1/', $definition->getArgument(0));
        $this->assertNull($definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('custom_scoped', (string) $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('ai.platform.contract.elevenlabs', (string) $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(4));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => PlatformInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.platform'));
        $this->assertSame([['name' => 'elevenlabs.default'], ['name' => 'elevenlabs']], $definition->getTag('ai.platform'));

        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $elevenlabs'));
        $this->assertTrue($container->hasAlias(PlatformInterface::class));
    }

    public function testDeepgramPlatformCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'deepgram' => [
                        'api_key' => 'foo',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.deepgram'));

        $definition = $container->findDefinition('ai.platform.deepgram');
        $this->assertSame([DeepgramFactory::class, 'createPlatform'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(8, $definition->getArguments());
        $this->assertSame([DeepgramFactory::class, 'createModelCatalog'], $definition->getArgument(7)->getFactory());
        $this->assertSame('https://api.deepgram.com/v1/', $definition->getArgument(0));
        $this->assertSame('foo', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('ai.platform.contract.deepgram', (string) $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(4));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => PlatformInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.platform.speech'));
        $this->assertSame([['name' => 'deepgram.default']], $definition->getTag('ai.platform.speech'));
        $this->assertTrue($definition->hasTag('ai.platform'));
        $this->assertSame([['name' => 'deepgram.default'], ['name' => 'deepgram']], $definition->getTag('ai.platform'));

        // Custom endpoint
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'deepgram' => [
                        'api_key' => 'foo',
                        'endpoint' => 'https://eu.api.deepgram.com/v1/',
                    ],
                ],
            ],
        ]);

        $definition = $container->findDefinition('ai.platform.deepgram');
        $this->assertSame('https://eu.api.deepgram.com/v1/', $definition->getArgument(0));
        $this->assertSame('foo', $definition->getArgument(1));

        // Scoped http client (already configured with API key)
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'deepgram' => [
                        'http_client' => 'custom_scoped',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.deepgram'));

        $definition = $container->findDefinition('ai.platform.deepgram');
        $this->assertSame([DeepgramFactory::class, 'createPlatform'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(8, $definition->getArguments());
        $this->assertSame('https://api.deepgram.com/v1/', $definition->getArgument(0));
        $this->assertNull($definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('custom_scoped', (string) $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('ai.platform.contract.deepgram', (string) $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(4));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => PlatformInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.platform.speech'));
        $this->assertSame([['name' => 'deepgram.default']], $definition->getTag('ai.platform.speech'));
        $this->assertTrue($definition->hasTag('ai.platform'));
        $this->assertSame([['name' => 'deepgram.default'], ['name' => 'deepgram']], $definition->getTag('ai.platform'));
    }

    public function testFailoverPlatformCanBeCreated()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'failover' => [
                        'main' => [
                            'platforms' => [
                                'ai.platform.ollama',
                                'ai.platform.openai',
                            ],
                            'models' => [
                                'gpt-6-astra' => ['qwen3', 'gpt-6-luna'],
                                'gpt-6-luna' => 'qwen3',
                            ],
                            'rate_limiter' => 'limiter.failover_platform',
                        ],
                    ],
                    'ollama' => [
                        'endpoint' => 'http://127.0.0.1:11434',
                    ],
                    'openai' => [
                        'api_key' => 'sk-openai_key_full',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.platform.failover.main'));

        $definition = $container->getDefinition('ai.platform.failover.main');

        $this->assertNull($definition->getFactory());
        $this->assertTrue($definition->isLazy());
        $this->assertSame(Platform::class, $definition->getClass());
        $this->assertCount(3, $definition->getArguments());

        $providers = $definition->getArgument(0);
        $this->assertCount(2, $providers);
        $this->assertSame([OllamaFactory::class, 'createProvider'], $providers[0]->getFactory());
        $this->assertSame([OpenAiFactory::class, 'createProvider'], $providers[1]->getFactory());
        $this->assertEquals($container->getDefinition('ai.platform.openai.default')->getArguments(), $providers[1]->getArguments());

        $router = $definition->getArgument(1);
        $this->assertSame(FailoverModelRouter::class, $router->getClass());
        $this->assertSame(['gpt-6-astra' => ['qwen3', 'gpt-6-luna'], 'gpt-6-luna' => ['qwen3']], $router->getArgument(0));
        $this->assertSame('limiter.failover_platform', (string) $router->getArgument(1));
        $this->assertSame(LoggerInterface::class, (string) $router->getArgument(2));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(2));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => PlatformInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.platform'));
        $this->assertSame([['name' => 'main']], $definition->getTag('ai.platform'));

        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $main'));
    }

    public function testOpenAiPlatformWithDefaultRegion()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'api_key' => 'sk-test-key',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.openai'));

        $definition = $container->findDefinition('ai.platform.openai');
        $arguments = $definition->getArguments();

        $this->assertCount(7, $arguments);
        $this->assertSame('sk-test-key', $arguments[0]);
        $this->assertNull($arguments[4]); // region should be null by default
    }

    #[TestWith(['EU'])]
    #[TestWith(['US'])]
    #[TestWith([null])]
    public function testOpenAiPlatformWithRegion(?string $region)
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'api_key' => 'sk-test-key',
                        'region' => $region,
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.openai'));

        $definition = $container->findDefinition('ai.platform.openai');
        $arguments = $definition->getArguments();

        $this->assertCount(7, $arguments);
        $this->assertSame('sk-test-key', $arguments[0]);
        $this->assertSame($region, $arguments[4]);
    }

    public function testOpenAiPlatformWithInvalidRegion()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The region must be either "EU" (https://eu.api.openai.com), "US" (https://us.api.openai.com) or null (https://api.openai.com)');

        $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'api_key' => 'sk-test-key',
                        'region' => 'INVALID',
                    ],
                ],
            ],
        ]);
    }

    public function testPerplexityPlatformConfiguration()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'perplexity' => [
                        'api_key' => 'pplx-test-key',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.perplexity'));

        $definition = $container->findDefinition('ai.platform.perplexity');
        $arguments = $definition->getArguments();

        $this->assertCount(6, $arguments);
        $this->assertSame('pplx-test-key', $arguments[0]);
        $this->assertInstanceOf(Reference::class, $arguments[1]);
        $this->assertSame('http_client', (string) $arguments[1]);
        $this->assertInstanceOf(Reference::class, $arguments[2]);
        $this->assertSame('ai.platform.model_catalog.perplexity', (string) $arguments[2]);
        $this->assertInstanceOf(Reference::class, $arguments[3]);
        $this->assertSame('ai.platform.contract.perplexity', (string) $arguments[3]);
    }

    public function testEdenAiPlatformConfiguration()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'edenai' => [
                        'api_key' => 'edenai-test-key',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.edenai'));

        $definition = $container->findDefinition('ai.platform.edenai');

        $this->assertTrue($definition->isLazy());
        $this->assertSame([
            EdenAiFactory::class,
            'createPlatform',
        ], $definition->getFactory());

        $arguments = $definition->getArguments();

        $this->assertCount(6, $arguments);
        $this->assertSame('edenai-test-key', $arguments[0]);
        $this->assertInstanceOf(Reference::class, $arguments[1]);
        $this->assertSame('http_client', (string) $arguments[1]);
        $this->assertInstanceOf(Reference::class, $arguments[2]);
        $this->assertSame('ai.platform.model_catalog.edenai', (string) $arguments[2]);
        $this->assertNull($arguments[3]);
        $this->assertInstanceOf(Reference::class, $arguments[4]);
        $this->assertSame('event_dispatcher', (string) $arguments[4]);

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([['interface' => PlatformInterface::class]], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.platform'));
        $this->assertSame([['name' => 'edenai.default'], ['name' => 'edenai']], $definition->getTag('ai.platform'));
    }

    public function testEdenAiPlatformRegistersItsJobClient()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'edenai' => [
                        'api_key' => 'edenai-test-key',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.job_client.edenai'));

        $definition = $container->findDefinition('ai.platform.job_client.edenai');

        $this->assertSame(EdenAiJobClient::class, $definition->getClass());
        $this->assertSame([EdenAiFactory::class, 'createJobClient'], $definition->getFactory());
        $this->assertSame([['key' => 'edenai.default'], ['key' => 'edenai']], $definition->getTag('ai.platform.job_client'));

        $arguments = $definition->getArguments();

        $this->assertSame('edenai-test-key', $arguments[0]);
        $this->assertSame('http_client', (string) $arguments[1]);
        $this->assertSame('https://api.edenai.run', $arguments[2]);
        $this->assertSame('edenai', $arguments[3]);
    }

    public function testDeepSeekPlatformConfiguration()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'deepseek' => [
                        'api_key' => 'sk-deepseek-test-key',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.deepseek'));

        $definition = $container->findDefinition('ai.platform.deepseek');
        $arguments = $definition->getArguments();

        $this->assertCount(6, $arguments);
        $this->assertSame('sk-deepseek-test-key', $arguments[0]);
        $this->assertInstanceOf(Reference::class, $arguments[1]);
        $this->assertSame('http_client', (string) $arguments[1]);
        $this->assertInstanceOf(Reference::class, $arguments[2]);
        $this->assertSame('ai.platform.model_catalog.deepseek', (string) $arguments[2]);
        $this->assertNull($arguments[3]);
        $this->assertInstanceOf(Reference::class, $arguments[4]);
        $this->assertSame('event_dispatcher', (string) $arguments[4]);
    }

    #[TestDox('DeepSeek platform uses custom http_client when configured')]
    public function testDeepSeekPlatformUsesCustomHttpClient()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'deepseek' => [
                        'api_key' => 'sk-deepseek-test-key',
                        'http_client' => 'my_custom_http_client',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.deepseek'));

        $definition = $container->findDefinition('ai.platform.deepseek');
        $arguments = $definition->getArguments();

        $this->assertInstanceOf(Reference::class, $arguments[1]);
        $this->assertSame('my_custom_http_client', (string) $arguments[1]);
    }

    public function testFireworksPlatformConfiguration()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'fireworks' => [
                        'api_key' => 'fw-test-key',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.fireworks'));

        $definition = $container->findDefinition('ai.platform.fireworks');
        $arguments = $definition->getArguments();

        $this->assertCount(7, $arguments);
        $this->assertSame([FireworksFactory::class, 'createModelCatalog'], $definition->getArgument(6)->getFactory());
        $this->assertSame('fw-test-key', $arguments[0]);
        $this->assertInstanceOf(Reference::class, $arguments[1]);
        $this->assertSame('http_client', (string) $arguments[1]);
        $this->assertNull($arguments[2]);
        $this->assertInstanceOf(Reference::class, $arguments[3]);
        $this->assertSame('event_dispatcher', (string) $arguments[3]);
    }

    #[TestDox('Fireworks platform uses custom http_client when configured')]
    public function testFireworksPlatformUsesCustomHttpClient()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'fireworks' => [
                        'api_key' => 'fw-test-key',
                        'http_client' => 'my_custom_http_client',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.fireworks'));

        $definition = $container->findDefinition('ai.platform.fireworks');
        $arguments = $definition->getArguments();

        $this->assertInstanceOf(Reference::class, $arguments[1]);
        $this->assertSame('my_custom_http_client', (string) $arguments[1]);
    }

    public function testHiggsfieldPlatformConfiguration()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'higgsfield' => [
                        'api_key' => 'higgsfield-test-key',
                        'api_secret' => 'higgsfield-test-secret',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.higgsfield'));

        $definition = $container->findDefinition('ai.platform.higgsfield');
        $arguments = $definition->getArguments();

        $this->assertCount(8, $arguments);
        $this->assertSame('higgsfield-test-key', $arguments[0]);
        $this->assertSame('higgsfield-test-secret', $arguments[1]);
        $this->assertNull($arguments[2]);
        $this->assertInstanceOf(Reference::class, $arguments[3]);
        $this->assertSame('http_client', (string) $arguments[3]);
        $this->assertSame([HiggsfieldFactory::class, 'createModelCatalog'], $arguments[4]->getFactory());
        $this->assertInstanceOf(Reference::class, $arguments[5]);
        $this->assertSame('ai.platform.contract.higgsfield', (string) $arguments[5]);
        $this->assertInstanceOf(Reference::class, $arguments[6]);
        $this->assertSame('event_dispatcher', (string) $arguments[6]);
    }

    public function testHuggingFacePlatformUsesTheStaticModelCatalogByDefault()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'huggingface' => [
                        'api_key' => 'hf-test-key',
                    ],
                ],
            ],
        ]);

        $arguments = $container->findDefinition('ai.platform.huggingface')->getArguments();

        $this->assertSame('hf-test-key', $arguments[0]);
        $this->assertNull($arguments[1]);
        $this->assertInstanceOf(Reference::class, $arguments[3]);
        $this->assertSame('ai.platform.model_catalog.huggingface', (string) $arguments[3]);
    }

    public function testHuggingFacePlatformResolvesModelsThroughTheHubApiWhenConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'huggingface' => [
                        'api_key' => 'hf-test-key',
                        'provider' => 'nscale',
                        'model_catalog' => ['api' => true],
                    ],
                ],
            ],
        ]);

        $arguments = $container->findDefinition('ai.platform.huggingface')->getArguments();
        $this->assertSame('nscale', $arguments[1]);

        $catalog = $arguments[3];
        $this->assertInstanceOf(Definition::class, $catalog);
        $this->assertSame([HuggingFaceFactory::class, 'createModelCatalog'], $catalog->getFactory());
        $this->assertSame(['hf-test-key', 'nscale', 'http_client'], \array_map(
            static fn (mixed $argument): mixed => $argument instanceof Reference ? (string) $argument : $argument,
            $catalog->getArguments(),
        ));
    }

    #[TestDox('Higgsfield platform uses a custom model catalog service when configured')]
    public function testHiggsfieldPlatformUsesCustomModelCatalog()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'higgsfield' => [
                        'api_key' => 'higgsfield-test-key',
                        'api_secret' => 'higgsfield-test-secret',
                        'model_catalog' => 'my_custom_model_catalog',
                    ],
                ],
            ],
        ]);

        $arguments = $container->findDefinition('ai.platform.higgsfield')->getArguments();

        $this->assertInstanceOf(Reference::class, $arguments[4]);
        $this->assertSame('my_custom_model_catalog', (string) $arguments[4]);
    }

    #[TestDox('Higgsfield platform uses custom base_url and http_client when configured')]
    public function testHiggsfieldPlatformUsesCustomBaseUrlAndHttpClient()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'higgsfield' => [
                        'api_key' => 'higgsfield-test-key',
                        'api_secret' => 'higgsfield-test-secret',
                        'base_url' => 'https://example.test',
                        'http_client' => 'my_custom_http_client',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.higgsfield'));

        $definition = $container->findDefinition('ai.platform.higgsfield');
        $arguments = $definition->getArguments();

        $this->assertSame('https://example.test', $arguments[2]);
        $this->assertInstanceOf(Reference::class, $arguments[3]);
        $this->assertSame('my_custom_http_client', (string) $arguments[3]);
    }

    public function testMistralPlatformUsesDefaultBaseUrl()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'mistral' => [
                        'api_key' => 'mistral-test-key',
                    ],
                ],
            ],
        ]);

        $arguments = $container->findDefinition('ai.platform.mistral')->getArguments();

        $this->assertSame('https://api.mistral.ai', $arguments[7]);
    }

    public function testMistralPlatformUsesCustomBaseUrl()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'mistral' => [
                        'api_key' => 'mistral-test-key',
                        'base_url' => 'https://api.eu.mistral.ai',
                    ],
                ],
            ],
        ]);

        $arguments = $container->findDefinition('ai.platform.mistral')->getArguments();

        $this->assertSame('https://api.eu.mistral.ai', $arguments[7]);
    }

    public function testMistralRegistersItsJobClient()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'mistral' => [
                        'api_key' => 'mistral-test-key',
                        'base_url' => 'https://api.eu.mistral.ai',
                    ],
                ],
            ],
        ]);

        $definition = $container->findDefinition('ai.platform.job_client.mistral');

        $this->assertSame([MistralFactory::class, 'createJobClient'], $definition->getFactory());
        $this->assertSame('mistral-test-key', $definition->getArgument(0));
        $this->assertSame('https://api.eu.mistral.ai', $definition->getArgument(2));
        $this->assertCount(3, $definition->getArguments());
        $this->assertSame([['key' => 'mistral.default'], ['key' => 'mistral']], $definition->getTag('ai.platform.job_client'));

        $this->assertTrue($container->hasAlias(JobClientInterface::class.' $mistral'));
    }

    public function testEveryNamedMistralInstanceRegistersItsOwnJobClient()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'mistral' => [
                        'default' => [
                            'api_key' => 'mistral-default-key',
                        ],
                        'eu' => [
                            'api_key' => 'mistral-eu-key',
                            'base_url' => 'https://api.eu.mistral.ai',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertSame('ai.platform.job_client.mistral.default', (string) $container->getAlias('ai.platform.job_client.mistral'));

        $definition = $container->getDefinition('ai.platform.job_client.mistral.default');
        $this->assertSame('mistral-default-key', $definition->getArgument(0));
        $this->assertSame('https://api.mistral.ai', $definition->getArgument(2));
        $this->assertSame([['key' => 'mistral.default'], ['key' => 'mistral']], $definition->getTag('ai.platform.job_client'));

        $definition = $container->getDefinition('ai.platform.job_client.mistral.eu');
        $this->assertSame('mistral-eu-key', $definition->getArgument(0));
        $this->assertSame('https://api.eu.mistral.ai', $definition->getArgument(2));
        $this->assertSame([['key' => 'mistral.eu']], $definition->getTag('ai.platform.job_client'));

        $this->assertTrue($container->hasAlias(JobClientInterface::class.' $mistral'));
        $this->assertTrue($container->hasAlias(JobClientInterface::class.' $mistralDefault'));
        $this->assertTrue($container->hasAlias(JobClientInterface::class.' $mistralEu'));
    }

    public function testFlatPlatformConfigurationWithOnlyAnUnknownOptionIsReportedAsUnrecognized()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Unrecognized option "host_url" under "ai.platform.ollama.default"');

        $this->buildContainer([
            'ai' => [
                'platform' => [
                    'ollama' => [
                        'host_url' => 'http://127.0.0.1:11434',
                    ],
                ],
            ],
        ]);
    }

    public function testTogetherPlatformConfiguration()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'together' => [
                        'api_key' => 'together-test-key',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.together'));

        $definition = $container->findDefinition('ai.platform.together');
        $arguments = $definition->getArguments();

        $this->assertCount(8, $arguments);
        $this->assertSame([TogetherFactory::class, 'createModelCatalog'], $definition->getArgument(7)->getFactory());
        $this->assertNull($arguments[0]);
        $this->assertSame('together-test-key', $arguments[1]);
        $this->assertInstanceOf(Reference::class, $arguments[2]);
        $this->assertSame('http_client', (string) $arguments[2]);
        $this->assertInstanceOf(Reference::class, $arguments[3]);
        $this->assertSame('ai.platform.contract.together', (string) $arguments[3]);
        $this->assertInstanceOf(Reference::class, $arguments[4]);
        $this->assertSame('event_dispatcher', (string) $arguments[4]);
    }

    #[TestDox('Together platform uses custom endpoint and http_client when configured')]
    public function testTogetherPlatformUsesCustomEndpointAndHttpClient()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'together' => [
                        'api_key' => 'together-test-key',
                        'endpoint' => 'https://example.test',
                        'http_client' => 'my_custom_http_client',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.together'));

        $definition = $container->findDefinition('ai.platform.together');
        $arguments = $definition->getArguments();

        $this->assertSame('https://example.test', $arguments[0]);
        $this->assertSame('together-test-key', $arguments[1]);
        $this->assertInstanceOf(Reference::class, $arguments[2]);
        $this->assertSame('my_custom_http_client', (string) $arguments[2]);
    }

    public function testTransformersPhpConfiguration()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'transformersphp' => [],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.transformersphp'));

        $definition = $container->findDefinition('ai.platform.transformersphp');
        $arguments = $definition->getArguments();

        $this->assertCount(3, $arguments);
        $this->assertInstanceOf(Reference::class, $arguments[0]);
        $this->assertSame('ai.platform.model_catalog.transformersphp', (string) $arguments[0]);
        $this->assertInstanceOf(Reference::class, $arguments[1]);
        $this->assertSame('event_dispatcher', (string) $arguments[1]);
    }

    #[TestDox('System prompt with array structure works correctly')]
    public function testSystemPromptWithArrayStructure()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'prompt' => [
                            'text' => 'You are a helpful assistant.',
                            'enable_translation' => true,
                            'translation_domain' => 'prompts',
                        ],
                        'tools' => [
                            ['service' => 'some_tool', 'description' => 'Test tool'],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.agent.prompt.test_agent'));
        $definition = $container->getDefinition('ai.agent.prompt.test_agent');
        $arguments = $definition->getArguments();
        $this->assertEquals('You are a helpful assistant.', $arguments[0]);
        $this->assertEquals([], $arguments[1]);
        $this->assertEquals('prompts', $arguments[2]);

        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.system_prompt_processor'));
        $definition = $container->getDefinition('ai.agent.test_agent.system_prompt_processor');
        $arguments = $definition->getArguments();

        $this->assertEquals(new Reference('ai.agent.prompt.test_agent'), $arguments[0]);
        $this->assertNull($arguments[1]); // include_tools is false, so null reference
    }

    #[TestDox('System prompt with include_tools enabled works correctly')]
    public function testSystemPromptWithIncludeToolsEnabled()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'prompt' => [
                            'text' => 'You are a helpful assistant.',
                            'include_tools' => true,
                        ],
                        'tools' => [
                            ['service' => 'some_tool', 'description' => 'Test tool'],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.system_prompt_processor'));
        $definition = $container->getDefinition('ai.agent.test_agent.system_prompt_processor');
        $arguments = $definition->getArguments();

        $this->assertSame('You are a helpful assistant.', $arguments[0]);
        $this->assertInstanceOf(Reference::class, $arguments[1]);
        $this->assertSame('ai.toolbox.test_agent', (string) $arguments[1]);
    }

    #[TestDox('System prompt with only text key defaults include_tools to false')]
    public function testSystemPromptWithOnlyTextKey()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'prompt' => [
                            'text' => 'You are a helpful assistant.',
                        ],
                        'tools' => [
                            ['service' => 'some_tool', 'description' => 'Test tool'],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.system_prompt_processor'));
        $definition = $container->getDefinition('ai.agent.test_agent.system_prompt_processor');
        $arguments = $definition->getArguments();

        $this->assertSame('You are a helpful assistant.', $arguments[0]);
        $this->assertNull($arguments[1]); // include_tools defaults to false
    }

    public function testSystemPromptFileIsConfiguredAsTemplate()
    {
        $promptFile = tempnam(sys_get_temp_dir(), 'prompt_');
        file_put_contents($promptFile, 'Hello {name}!');

        try {
            $container = $this->buildContainer([
                'ai' => [
                    'agent' => [
                        'test_agent' => [
                            'model' => 'gpt-4',
                            'prompt' => ['file' => $promptFile],
                        ],
                    ],
                ],
            ]);

            $definition = $container->getDefinition('ai.agent.test_agent.system_prompt_processor');
            $prompt = $definition->getArgument(0);

            $this->assertEquals(new Reference('ai.agent.prompt.test_agent'), $prompt);

            $promptDefinition = $container->getDefinition('ai.agent.prompt.test_agent');
            $this->assertSame(Template::class, $promptDefinition->getClass());
            $this->assertSame([FilePromptTemplateFactory::class, 'create'], $promptDefinition->getFactory());
            $this->assertSame($promptFile, $promptDefinition->getArgument(0));

            file_put_contents($promptFile, 'Updated {name}!');
            $template = $promptDefinition->getFactory()[0]::create($promptDefinition->getArgument(0));
            $this->assertInstanceOf(Template::class, $template);
            $this->assertSame('Updated {name}!', $template->getTemplate());
        } finally {
            unlink($promptFile);
        }
    }

    #[TestDox('Agent without system prompt does not create processor')]
    public function testAgentWithoutSystemPrompt()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.agent.test_agent.system_prompt_processor'));
    }

    #[TestDox('Valid system prompt creates processor correctly')]
    public function testValidSystemPromptCreatesProcessor()
    {
        // This test verifies that valid system prompts work correctly with new structure
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'prompt' => [
                            'text' => 'Valid prompt',
                            'include_tools' => true,
                        ],
                        'tools' => [
                            ['service' => 'some_tool', 'description' => 'Test tool'],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.system_prompt_processor'));
        $definition = $container->getDefinition('ai.agent.test_agent.system_prompt_processor');
        $arguments = $definition->getArguments();

        $this->assertSame('Valid prompt', $arguments[0]);
        $this->assertInstanceOf(Reference::class, $arguments[1]);
        $this->assertSame('ai.toolbox.test_agent', (string) $arguments[1]);
    }

    #[TestDox('Empty text in array structure throws configuration exception')]
    public function testEmptyTextInArrayThrowsException()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "text" cannot be empty.');

        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'prompt' => [
                            'text' => '',
                        ],
                    ],
                ],
            ],
        ]);
    }

    #[TestDox('System prompt array without text or file throws configuration exception')]
    public function testSystemPromptArrayWithoutTextKeyThrowsException()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Either "text" or "file" must be configured for prompt.');

        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'prompt' => [],
                    ],
                ],
            ],
        ]);
    }

    #[TestDox('System prompt with only include_tools throws configuration exception')]
    public function testSystemPromptWithOnlyIncludeToolsThrowsException()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Either "text" or "file" must be configured for prompt.');

        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'prompt' => [
                            'include_tools' => true,
                        ],
                    ],
                ],
            ],
        ]);
    }

    #[TestDox('System prompt with string format works correctly')]
    public function testSystemPromptWithStringFormat()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'prompt' => 'You are a helpful assistant.',
                        'tools' => [
                            ['service' => 'some_tool', 'description' => 'Test tool'],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.system_prompt_processor'));
        $definition = $container->getDefinition('ai.agent.test_agent.system_prompt_processor');
        $arguments = $definition->getArguments();

        $this->assertSame('You are a helpful assistant.', $arguments[0]);
        $this->assertNull($arguments[1]); // include_tools not enabled with string format
    }

    #[TestDox('Memory provider configuration creates memory input processor')]
    public function testMemoryProviderConfiguration()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'memory' => 'Static memory for testing',
                        'prompt' => [
                            'text' => 'You are a helpful assistant.',
                        ],
                    ],
                ],
            ],
        ]);

        // Should create StaticMemoryProvider for non-existing service name
        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.memory_input_processor'));
        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.static_memory_provider'));

        $definition = $container->getDefinition('ai.agent.test_agent.memory_input_processor');
        $arguments = $definition->getArguments();

        // Check that the memory processor references the static memory provider
        $this->assertInstanceOf(Reference::class, $arguments[0][0]);
        $this->assertSame('ai.agent.test_agent.static_memory_provider', (string) $arguments[0][0]);

        // Check that the processor has the correct tags with proper priority
        $tags = $definition->getTag('ai.agent.input_processor');
        $this->assertNotEmpty($tags);
        $this->assertSame('ai.agent.test_agent', $tags[0]['agent']);
        $this->assertSame(-40, $tags[0]['priority']);

        $this->assertStaticMemoryProviderLoadsFact($container, 'ai.agent.test_agent.static_memory_provider', 'Static memory for testing');
    }

    #[TestDox('Agent without memory configuration does not create memory processor')]
    public function testAgentWithoutMemoryConfiguration()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'prompt' => [
                            'text' => 'You are a helpful assistant.',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.agent.test_agent.memory_input_processor'));
    }

    #[TestDox('Memory with null value does not create memory processor')]
    public function testMemoryWithNullValueDoesNotCreateProcessor()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'memory' => null,
                        'prompt' => [
                            'text' => 'You are a helpful assistant.',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.agent.test_agent.memory_input_processor'));
    }

    #[TestDox('Memory configuration works with system prompt and tools')]
    public function testMemoryWithSystemPromptAndTools()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'memory' => 'conversation_memory_service',
                        'prompt' => [
                            'text' => 'You are a helpful assistant.',
                            'include_tools' => true,
                        ],
                        'tools' => [
                            ['service' => 'test_tool', 'description' => 'Test tool'],
                        ],
                    ],
                ],
            ],
        ]);

        // Check that all processors are created
        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.memory_input_processor'));
        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.system_prompt_processor'));
        $this->assertSame('ai.toolbox.test_agent', (string) $container->getDefinition('ai.agent.test_agent')->getArgument(5));

        // Verify memory processor configuration (static memory since service doesn't exist)
        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.static_memory_provider'));
        $memoryDefinition = $container->getDefinition('ai.agent.test_agent.memory_input_processor');
        $memoryArguments = $memoryDefinition->getArguments();
        $this->assertInstanceOf(Reference::class, $memoryArguments[0][0]);
        $this->assertSame('ai.agent.test_agent.static_memory_provider', (string) $memoryArguments[0][0]);
        $this->assertStaticMemoryProviderLoadsFact($container, 'ai.agent.test_agent.static_memory_provider', 'conversation_memory_service');

        // Verify memory processor has highest priority (runs first)
        $memoryTags = $memoryDefinition->getTag('ai.agent.input_processor');
        $this->assertSame(-40, $memoryTags[0]['priority']);

        // Verify system prompt processor has correct priority (runs after memory)
        $systemPromptDefinition = $container->getDefinition('ai.agent.test_agent.system_prompt_processor');
        $systemPromptTags = $systemPromptDefinition->getTag('ai.agent.input_processor');
        $this->assertSame(-30, $systemPromptTags[0]['priority']);
    }

    #[TestDox('Memory configuration works with string prompt format')]
    public function testMemoryWithStringPromptFormat()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'prompt' => 'You are a helpful assistant.',
                        // memory cannot be configured with string format
                    ],
                ],
            ],
        ]);

        // Memory processor should not be created with string prompt format
        $this->assertFalse($container->hasDefinition('ai.agent.test_agent.memory_input_processor'));

        // But system prompt processor should still be created
        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.system_prompt_processor'));
    }

    #[TestDox('Multiple agents can have different memory configurations')]
    public function testMultipleAgentsWithDifferentMemoryConfigurations()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'agent_with_memory' => [
                        'model' => 'gpt-4',
                        'memory' => 'first_memory_service',
                        'prompt' => [
                            'text' => 'Agent with memory.',
                        ],
                    ],
                    'agent_without_memory' => [
                        'model' => 'claude-3-opus-20240229',
                        'prompt' => [
                            'text' => 'Agent without memory.',
                        ],
                    ],
                    'agent_with_different_memory' => [
                        'model' => 'gpt-4',
                        'memory' => 'second_memory_service',
                        'prompt' => [
                            'text' => 'Agent with different memory.',
                        ],
                    ],
                ],
            ],
        ]);

        // First agent should have memory processor (static since service doesn't exist)
        $this->assertTrue($container->hasDefinition('ai.agent.agent_with_memory.memory_input_processor'));
        $this->assertTrue($container->hasDefinition('ai.agent.agent_with_memory.static_memory_provider'));
        $firstMemoryDef = $container->getDefinition('ai.agent.agent_with_memory.memory_input_processor');
        $firstMemoryArgs = $firstMemoryDef->getArguments();
        $this->assertSame('ai.agent.agent_with_memory.static_memory_provider', (string) $firstMemoryArgs[0][0]);

        // Second agent should not have memory processor
        $this->assertFalse($container->hasDefinition('ai.agent.agent_without_memory.memory_input_processor'));

        // Third agent should have memory processor (static since service doesn't exist)
        $this->assertTrue($container->hasDefinition('ai.agent.agent_with_different_memory.memory_input_processor'));
        $this->assertTrue($container->hasDefinition('ai.agent.agent_with_different_memory.static_memory_provider'));
        $thirdMemoryDef = $container->getDefinition('ai.agent.agent_with_different_memory.memory_input_processor');
        $thirdMemoryArgs = $thirdMemoryDef->getArguments();
        $this->assertSame('ai.agent.agent_with_different_memory.static_memory_provider', (string) $thirdMemoryArgs[0][0]);

        // Verify that each memory processor is tagged for the correct agent
        $firstTags = $firstMemoryDef->getTag('ai.agent.input_processor');
        $this->assertSame('ai.agent.agent_with_memory', $firstTags[0]['agent']);

        $thirdTags = $thirdMemoryDef->getTag('ai.agent.input_processor');
        $this->assertSame('ai.agent.agent_with_different_memory', $thirdTags[0]['agent']);

        $this->assertStaticMemoryProviderLoadsFact($container, 'ai.agent.agent_with_memory.static_memory_provider', 'first_memory_service');
        $this->assertStaticMemoryProviderLoadsFact($container, 'ai.agent.agent_with_different_memory.static_memory_provider', 'second_memory_service');
    }

    #[TestDox('Memory processor uses MemoryInputProcessor class')]
    public function testMemoryProcessorUsesCorrectClass()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'memory' => 'my_memory_service',
                        'prompt' => [
                            'text' => 'You are a helpful assistant.',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.agent.test_agent.memory_input_processor');
        $this->assertSame(MemoryInputProcessor::class, $definition->getClass());
    }

    #[TestDox('Memory configuration is included in full config example')]
    public function testMemoryInFullConfigurationExample()
    {
        $container = $this->buildContainer($this->getFullConfig());

        // The full config should include memory in some agent
        // Let's check if we need to update the full config to include memory
        $this->assertTrue($container->hasDefinition('ai.agent.my_chat_agent'));

        // For now, let's verify that if memory were added to full config, it would work
        // This test documents the expectation that full config could include memory
        $this->assertInstanceOf(ContainerBuilder::class, $container);
    }

    #[TestDox('Empty string memory configuration throws validation exception')]
    public function testEmptyStringMemoryConfigurationThrowsException()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Memory cannot be empty.');

        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'memory' => '',
                        'prompt' => [
                            'text' => 'Test prompt',
                        ],
                    ],
                ],
            ],
        ]);
    }

    #[TestDox('Memory array configuration without service key throws validation exception')]
    public function testMemoryArrayConfigurationWithoutServiceKeyThrowsException()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Memory array configuration must contain a "service" key.');

        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'memory' => ['invalid' => 'value'],
                        'prompt' => [
                            'text' => 'Test prompt',
                        ],
                    ],
                ],
            ],
        ]);
    }

    #[TestDox('Memory array configuration with empty service throws validation exception')]
    public function testMemoryArrayConfigurationWithEmptyServiceThrowsException()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Memory service cannot be empty.');

        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'memory' => ['service' => ''],
                        'prompt' => [
                            'text' => 'Test prompt',
                        ],
                    ],
                ],
            ],
        ]);
    }

    #[TestDox('Memory service configuration works correctly')]
    public function testMemoryServiceConfigurationWorksCorrectly()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'memory' => ['service' => 'my_custom_memory_service'],
                        'prompt' => [
                            'text' => 'Test prompt',
                        ],
                    ],
                ],
            ],
        ]);

        // Should use the service directly, not create a StaticMemoryProvider
        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.memory_input_processor'));
        $this->assertFalse($container->hasDefinition('ai.agent.test_agent.static_memory_provider'));

        $memoryProcessor = $container->getDefinition('ai.agent.test_agent.memory_input_processor');
        $arguments = $memoryProcessor->getArguments();
        $this->assertInstanceOf(Reference::class, $arguments[0][0]);
        $this->assertSame('my_custom_memory_service', (string) $arguments[0][0]);
    }

    #[TestDox('Memory configuration preserves correct processor priority ordering')]
    public function testMemoryProcessorPriorityOrdering()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'memory' => 'test_memory',
                        'prompt' => [
                            'text' => 'Test prompt',
                        ],
                    ],
                ],
            ],
        ]);

        $memoryDef = $container->getDefinition('ai.agent.test_agent.memory_input_processor');
        $systemDef = $container->getDefinition('ai.agent.test_agent.system_prompt_processor');

        // Memory processor should have higher priority (more negative number)
        $memoryTags = $memoryDef->getTag('ai.agent.input_processor');
        $systemTags = $systemDef->getTag('ai.agent.input_processor');

        $this->assertSame(-40, $memoryTags[0]['priority']);
        $this->assertSame(-30, $systemTags[0]['priority']);
        $this->assertLessThan($systemTags[0]['priority'], $memoryTags[0]['priority']);
    }

    #[TestDox('Memory processor uses correct MemoryInputProcessor class and service reference')]
    public function testMemoryProcessorIntegration()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'memory' => 'my_memory_service',
                        'prompt' => [
                            'text' => 'You are a helpful assistant.',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.memory_input_processor'));
        $definition = $container->getDefinition('ai.agent.test_agent.memory_input_processor');

        // Check correct class
        $this->assertSame(MemoryInputProcessor::class, $definition->getClass());

        // Check service reference argument (static memory since service doesn't exist)
        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.static_memory_provider'));
        $arguments = $definition->getArguments();
        $this->assertCount(1, $arguments);
        $this->assertInstanceOf(Reference::class, $arguments[0][0]);
        $this->assertSame('ai.agent.test_agent.static_memory_provider', (string) $arguments[0][0]);

        // Check proper tagging
        $tags = $definition->getTag('ai.agent.input_processor');
        $this->assertNotEmpty($tags);
        $this->assertSame('ai.agent.test_agent', $tags[0]['agent']);
        $this->assertSame(-40, $tags[0]['priority']);
    }

    #[TestDox('Memory with existing service uses service reference directly')]
    public function testMemoryWithExistingServiceUsesServiceReference()
    {
        // First create a service that exists
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', 'test');

        // Register a memory service
        $container->register('existing_memory_service', MemoryInputProcessor::class);

        $extension = (new AiBundle())->getContainerExtension();
        $extension->load([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'memory' => ['service' => 'existing_memory_service'], // New array syntax for service
                        'prompt' => [
                            'text' => 'You are a helpful assistant.',
                        ],
                    ],
                ],
            ],
        ], $container);

        // Should use the existing service directly, not create a StaticMemoryProvider
        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.memory_input_processor'));
        $this->assertFalse($container->hasDefinition('ai.agent.test_agent.static_memory_provider'));

        $memoryProcessor = $container->getDefinition('ai.agent.test_agent.memory_input_processor');
        $arguments = $memoryProcessor->getArguments();
        $this->assertInstanceOf(Reference::class, $arguments[0][0]);
        $this->assertSame('existing_memory_service', (string) $arguments[0][0]);
    }

    #[TestDox('Memory with non-existing service creates StaticMemoryProvider')]
    public function testMemoryWithNonExistingServiceCreatesStaticMemoryProvider()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'memory' => 'This is static memory content', // This is not a service
                        'prompt' => [
                            'text' => 'You are a helpful assistant.',
                        ],
                    ],
                ],
            ],
        ]);

        // Should create a StaticMemoryProvider
        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.memory_input_processor'));
        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.static_memory_provider'));

        // Check StaticMemoryProvider configuration
        $staticProvider = $container->getDefinition('ai.agent.test_agent.static_memory_provider');
        $this->assertSame(StaticMemoryProvider::class, $staticProvider->getClass());
        $staticProviderArgs = $staticProvider->getArguments();
        $this->assertSame(['This is static memory content'], $staticProviderArgs[0]);
        $this->assertStaticMemoryProviderLoadsFact($container, 'ai.agent.test_agent.static_memory_provider', 'This is static memory content');

        // Check that memory processor uses the StaticMemoryProvider
        $memoryProcessor = $container->getDefinition('ai.agent.test_agent.memory_input_processor');
        $memoryProcessorArgs = $memoryProcessor->getArguments();
        $this->assertInstanceOf(Reference::class, $memoryProcessorArgs[0][0]);
        $this->assertSame('ai.agent.test_agent.static_memory_provider', (string) $memoryProcessorArgs[0][0]);
    }

    #[TestDox('Memory with service alias uses alias correctly')]
    public function testMemoryWithServiceAliasUsesAlias()
    {
        // Create a container with a service alias
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', 'test');

        // Register a service with an alias
        $container->register('actual_memory_service', MemoryInputProcessor::class);
        $container->setAlias('memory_alias', 'actual_memory_service');

        $extension = (new AiBundle())->getContainerExtension();
        $extension->load([
            'ai' => [
                'agent' => [
                    'test_agent' => [
                        'model' => 'gpt-4',
                        'memory' => ['service' => 'memory_alias'], // Use new array syntax for service alias
                        'prompt' => [
                            'text' => 'You are a helpful assistant.',
                        ],
                    ],
                ],
            ],
        ], $container);

        // Should use the alias directly, not create a StaticMemoryProvider
        $this->assertTrue($container->hasDefinition('ai.agent.test_agent.memory_input_processor'));
        $this->assertFalse($container->hasDefinition('ai.agent.test_agent.static_memory_provider'));

        $memoryProcessor = $container->getDefinition('ai.agent.test_agent.memory_input_processor');
        $arguments = $memoryProcessor->getArguments();
        $this->assertInstanceOf(Reference::class, $arguments[0][0]);
        $this->assertSame('memory_alias', (string) $arguments[0][0]);
    }

    #[TestDox('Different agents can use different memory types')]
    public function testDifferentAgentsCanUseDifferentMemoryTypes()
    {
        // Create a container with one existing service
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', 'test');

        $container->register('dynamic_memory_service', MemoryInputProcessor::class);

        $extension = (new AiBundle())->getContainerExtension();
        $extension->load([
            'ai' => [
                'agent' => [
                    'agent_with_service' => [
                        'model' => 'gpt-4',
                        'memory' => ['service' => 'dynamic_memory_service'], // Use new array syntax for service
                        'prompt' => [
                            'text' => 'Agent with service.',
                        ],
                    ],
                    'agent_with_static' => [
                        'model' => 'claude-3-opus-20240229',
                        'memory' => 'Static memory context for this agent', // Static content
                        'prompt' => [
                            'text' => 'Agent with static memory.',
                        ],
                    ],
                ],
            ],
        ], $container);

        // First agent uses service reference
        $this->assertTrue($container->hasDefinition('ai.agent.agent_with_service.memory_input_processor'));
        $this->assertFalse($container->hasDefinition('ai.agent.agent_with_service.static_memory_provider'));

        $serviceMemoryProcessor = $container->getDefinition('ai.agent.agent_with_service.memory_input_processor');
        $serviceArgs = $serviceMemoryProcessor->getArguments();
        $this->assertInstanceOf(Reference::class, $serviceArgs[0][0]);
        $this->assertSame('dynamic_memory_service', (string) $serviceArgs[0][0]);

        // Second agent uses StaticMemoryProvider
        $this->assertTrue($container->hasDefinition('ai.agent.agent_with_static.memory_input_processor'));
        $this->assertTrue($container->hasDefinition('ai.agent.agent_with_static.static_memory_provider'));

        $staticProvider = $container->getDefinition('ai.agent.agent_with_static.static_memory_provider');
        $this->assertSame(StaticMemoryProvider::class, $staticProvider->getClass());
        $staticProviderArgs = $staticProvider->getArguments();
        $this->assertSame(['Static memory context for this agent'], $staticProviderArgs[0]);
        $this->assertStaticMemoryProviderLoadsFact($container, 'ai.agent.agent_with_static.static_memory_provider', 'Static memory context for this agent');
    }

    #[TestDox('Model configuration with query parameters in model name works correctly')]
    public function testModelConfigurationWithQueryParameters()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test' => [
                        'model' => 'gpt-4o-mini?temperature=0.5&max_tokens=2000',
                    ],
                ],
            ],
        ]);

        $agentDefinition = $container->getDefinition('ai.agent.test');
        $this->assertSame('gpt-4o-mini?temperature=0.5&max_tokens=2000', $agentDefinition->getArgument(1));
    }

    #[TestDox('Model configuration with separate options array works correctly')]
    public function testModelConfigurationWithSeparateOptions()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test' => [
                        'model' => [
                            'name' => 'gpt-4o-mini',
                            'options' => [
                                'temperature' => 0.7,
                                'max_tokens' => 1500,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $agentDefinition = $container->getDefinition('ai.agent.test');
        $this->assertSame('gpt-4o-mini', $agentDefinition->getArgument(1));
        $this->assertModelOptionsPlatform($agentDefinition->getArgument(0), PlatformInterface::class, 'gpt-4o-mini', ['temperature' => 0.7, 'max_tokens' => 1500]);
    }

    #[TestDox('Model configuration with separate options array keeps the type of the options')]
    public function testModelConfigurationWithSeparateOptionsKeepsTypes()
    {
        $options = [
            'user' => '007',
            'flag' => 'true',
            'ratio' => '50%',
            'metadata' => ['order' => '42'],
            'seed' => 42,
        ];
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test' => [
                        'model' => ['name' => 'gpt-4o-mini', 'options' => $options],
                    ],
                ],
                'vectorizer' => [
                    'test' => [
                        'model' => ['name' => 'text-embedding-3-small', 'options' => $options],
                    ],
                ],
            ],
        ]);

        $expected = $options;
        $expected['ratio'] = '50%%';

        foreach (['ai.agent.test' => 'gpt-4o-mini', 'ai.vectorizer.test' => 'text-embedding-3-small'] as $id => $model) {
            $definition = $container->getDefinition($id);
            $this->assertSame($model, $definition->getArgument(1));

            $this->assertModelOptionsPlatform($definition->getArgument(0), PlatformInterface::class, $model, $expected);
        }
    }

    #[TestDox('Model configuration keeps periods in option names given in the model name')]
    public function testModelConfigurationKeepsPeriodsInQueryParameters()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test' => [
                        'model' => 'gpt-5?reasoning.effort=medium',
                    ],
                ],
            ],
        ]);

        $agentDefinition = $container->getDefinition('ai.agent.test');
        $this->assertSame('gpt-5?reasoning.effort=medium', $agentDefinition->getArgument(1));
    }

    #[TestDox('Model configuration keeps periods in option names given in the options array')]
    public function testModelConfigurationKeepsPeriodsInSeparateOptions()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test' => [
                        'model' => [
                            'name' => 'gpt-5',
                            'options' => [
                                'reasoning.effort' => 'medium',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $agentDefinition = $container->getDefinition('ai.agent.test');
        $this->assertSame('gpt-5', $agentDefinition->getArgument(1));
        $this->assertModelOptionsPlatform($agentDefinition->getArgument(0), PlatformInterface::class, 'gpt-5', ['reasoning.effort' => 'medium']);
    }

    #[TestDox('Model configuration throws exception when using both query parameters and options array')]
    public function testModelConfigurationConflictThrowsException()
    {
        // Should throw exception when both query parameters and options array are provided
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Cannot use both query parameters in model name and options array');

        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test' => [
                        'model' => [
                            'name' => 'gpt-4o-mini?temperature=0.5&max_tokens=1000',
                            'options' => [
                                'temperature' => 0.7,
                                'stream' => true,
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }

    #[TestDox('Model configuration query parameters are passed as strings')]
    public function testModelConfigurationTypeConversion()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test' => [
                        'model' => 'gpt-4o-mini?temperature=0.5&max_tokens=2000&stream=true&presence_penalty=0',
                    ],
                ],
            ],
        ]);

        $agentDefinition = $container->getDefinition('ai.agent.test');
        // Query parameters are maintained as strings when parsed from URL
        $this->assertSame('gpt-4o-mini?temperature=0.5&max_tokens=2000&stream=true&presence_penalty=0', $agentDefinition->getArgument(1));
    }

    #[TestDox('Vectorizer model configuration with query parameters works correctly')]
    public function testVectorizerModelConfigurationWithQueryParameters()
    {
        $container = $this->buildContainer([
            'ai' => [
                'vectorizer' => [
                    'test' => [
                        'model' => 'text-embedding-3-small?dimensions=512',
                    ],
                ],
            ],
        ]);

        $vectorizerDefinition = $container->getDefinition('ai.vectorizer.test');
        $this->assertSame('text-embedding-3-small?dimensions=512', $vectorizerDefinition->getArgument(1));
    }

    #[TestDox('Vectorizer model configuration throws exception when using both query parameters and options array')]
    public function testVectorizerModelConfigurationConflictThrowsException()
    {
        // Should throw exception when both query parameters and options array are provided
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Cannot use both query parameters in model name and options array');

        $container = $this->buildContainer([
            'ai' => [
                'vectorizer' => [
                    'test' => [
                        'model' => [
                            'name' => 'text-embedding-3-small?dimensions=512',
                            'options' => [
                                'dimensions' => 1536,
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testVectorizerConfiguration()
    {
        $container = $this->buildContainer([
            'ai' => [
                'vectorizer' => [
                    'my_vectorizer' => [
                        'platform' => 'my_platform_service_id',
                        'model' => [
                            'name' => 'text-embedding-3-small',
                            'options' => ['dimension' => 512],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.vectorizer.my_vectorizer'));

        $vectorizerDefinition = $container->getDefinition('ai.vectorizer.my_vectorizer');

        $this->assertTrue($vectorizerDefinition->isLazy());
        $this->assertSame(Vectorizer::class, $vectorizerDefinition->getClass());
        $this->assertTrue($vectorizerDefinition->hasTag('ai.vectorizer'));

        $this->assertSame('text-embedding-3-small', $vectorizerDefinition->getArgument(1));
        $this->assertModelOptionsPlatform($vectorizerDefinition->getArgument(0), 'my_platform_service_id', 'text-embedding-3-small', ['dimension' => 512]);

        $this->assertTrue($vectorizerDefinition->hasTag('ai.vectorizer'));
        $this->assertSame([
            ['name' => 'my_vectorizer'],
        ], $vectorizerDefinition->getTag('ai.vectorizer'));
        $this->assertTrue($vectorizerDefinition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => VectorizerInterface::class],
        ], $vectorizerDefinition->getTag('proxy'));

        $this->assertTrue($container->hasAlias('Symfony\AI\Store\Document\VectorizerInterface $myVectorizer'));
    }

    public function testVectorizerWithLoggerInjection()
    {
        $container = $this->buildContainer([
            'ai' => [
                'vectorizer' => [
                    'my_vectorizer' => [
                        'platform' => 'my_platform_service_id',
                        'model' => 'text-embedding-3-small',
                    ],
                ],
            ],
        ]);

        $vectorizerDefinition = $container->getDefinition('ai.vectorizer.my_vectorizer');
        $arguments = $vectorizerDefinition->getArguments();

        $this->assertCount(3, $arguments, 'Vectorizer should have 3 arguments: platform, model, and logger');

        // First argument should be platform reference
        $this->assertInstanceOf(Reference::class, $arguments[0]);
        $this->assertSame('my_platform_service_id', (string) $arguments[0]);

        // Second argument should be model string
        $this->assertIsString($arguments[1]);
        $this->assertSame('text-embedding-3-small', $arguments[1]);

        // Third argument should be logger reference with IGNORE_ON_INVALID_REFERENCE
        $this->assertInstanceOf(Reference::class, $arguments[2]);
        $this->assertSame('logger', (string) $arguments[2]);
        $this->assertSame(ContainerInterface::IGNORE_ON_INVALID_REFERENCE, $arguments[2]->getInvalidBehavior());
    }

    public function testInjectionVectorizerAliasIsRegistered()
    {
        $container = $this->buildContainer([
            'ai' => [
                'vectorizer' => [
                    'test' => [
                        'model' => 'text-embedding-3-small?dimensions=512',
                    ],
                    'another' => [
                        'model' => 'text-embedding-3-small?dimensions=512',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasAlias(VectorizerInterface::class.' $test'));
        $this->assertTrue($container->hasAlias(VectorizerInterface::class.' $another'));
    }

    public function testDoctrineStoreWithVectorizerEmbedsAndIndexesTheEntity()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'doctrine' => [
                        'movies' => [
                            'entity' => 'App\\Entity\\Movie',
                            'vectorizer' => 'ai.vectorizer.my_vectorizer',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasAlias(StoreInterface::class.' $movies'));
        $this->assertFalse($container->hasAlias(StoreInterface::class.' $doctrineMovies'));

        $embedder = $container->getDefinition('ai.store.doctrine.movies.embedder');
        $this->assertSame(EntityEmbedder::class, $embedder->getClass());
        $this->assertSame('ai.vectorizer.my_vectorizer', (string) $embedder->getArgument(0));

        $listener = $container->getDefinition('ai.store.doctrine.movies.embedding_listener');
        $this->assertSame(EmbeddingListener::class, $listener->getClass());
        $this->assertSame('ai.store.doctrine.movies.embedder', (string) $listener->getArgument(0));
        $this->assertSame('App\\Entity\\Movie', $listener->getArgument(1));
        $this->assertSame([['event' => 'onFlush']], $listener->getTag('doctrine.event_listener'));

        $entityIndexer = $container->getDefinition('ai.store.doctrine.movies.entity_indexer');
        $this->assertSame(EntityIndexer::class, $entityIndexer->getClass());
        $this->assertSame('doctrine.orm.entity_manager', (string) $entityIndexer->getArgument(0));

        $indexer = $container->getDefinition('ai.indexer.movies');
        $this->assertSame(ConfiguredSourceIndexer::class, $indexer->getClass());
        $this->assertSame('ai.store.doctrine.movies.entity_indexer', (string) $indexer->getArgument(0));
        $this->assertSame('App\\Entity\\Movie', $indexer->getArgument(1));
        $this->assertSame([['name' => 'movies']], $indexer->getTag('ai.indexer'));
    }

    public function testDoctrineStoreIndexerIsTheDefaultIndexerWhenItIsTheOnlyOne()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'doctrine' => [
                        'movies' => [
                            'entity' => 'App\\Entity\\Movie',
                            'vectorizer' => 'ai.vectorizer.my_vectorizer',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertSame('ai.indexer.movies', (string) $container->getAlias(IndexerInterface::class));
    }

    public function testDoctrineStoreIndexerIsNoDefaultNextToAConfiguredIndexer()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'doctrine' => [
                        'movies' => [
                            'entity' => 'App\\Entity\\Movie',
                            'vectorizer' => 'ai.vectorizer.my_vectorizer',
                        ],
                    ],
                ],
                'indexer' => [
                    'documents' => [
                        'loader' => InMemoryLoader::class,
                        'vectorizer' => 'ai.vectorizer.my_vectorizer',
                        'store' => 'ai.store.doctrine.movies',
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasAlias(IndexerInterface::class));
    }

    public function testDoctrineStoreWithoutVectorizerLeavesTheEmbeddingToTheApplication()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'doctrine' => [
                        'movies' => ['entity' => 'App\\Entity\\Movie'],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.doctrine.movies'));
        $this->assertFalse($container->hasDefinition('ai.store.doctrine.movies.embedding_listener'));
        $this->assertFalse($container->hasDefinition('ai.indexer.movies'));
    }

    public function testDoctrineStoreVectorizerCanBeTurnedOffAgain()
    {
        $container = $this->buildContainer([
            'ai' => ['store' => ['doctrine' => ['movies' => ['entity' => 'App\\Entity\\Movie', 'vectorizer' => 'ai.vectorizer.my_vectorizer']]]],
            'when@test' => ['store' => ['doctrine' => ['movies' => ['entity' => 'App\\Entity\\Movie', 'vectorizer' => null]]]],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.doctrine.movies'));
        $this->assertFalse($container->hasDefinition('ai.store.doctrine.movies.embedder'));
        $this->assertFalse($container->hasDefinition('ai.store.doctrine.movies.embedding_listener'));
        $this->assertFalse($container->hasDefinition('ai.indexer.movies'));
    }

    public function testDoctrineStoreTakesAnEmptyVectorizerAsNull()
    {
        $container = $this->buildContainer([
            'ai' => ['store' => ['doctrine' => ['movies' => ['entity' => 'App\\Entity\\Movie', 'vectorizer' => '', 'mirror_to' => '']]]],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.doctrine.movies'));
        $this->assertFalse($container->hasDefinition('ai.store.doctrine.movies.embedding_listener'));
        $this->assertFalse($container->hasDefinition('ai.store.doctrine.movies.mirror_listener'));
    }

    public function testDoctrineStoreMirrorStillNeedsAVectorizerWhenItIsTurnedOff()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The Doctrine store "products" needs a "vectorizer" to mirror its entity into "ai.store.memory.catalog".');

        $this->buildContainer([
            'ai' => ['store' => ['doctrine' => ['products' => ['entity' => 'App\\Entity\\Product', 'vectorizer' => 'ai.vectorizer.my_vectorizer', 'mirror_to' => 'ai.store.memory.catalog']]]],
            'when@test' => ['store' => ['doctrine' => ['products' => ['entity' => 'App\\Entity\\Product', 'vectorizer' => null]]]],
        ]);
    }

    public function testDoctrineStoreMirrorCanBeTurnedOffAgain()
    {
        $container = $this->buildContainer([
            'ai' => ['store' => ['doctrine' => ['products' => ['entity' => 'App\\Entity\\Product', 'vectorizer' => 'ai.vectorizer.my_vectorizer', 'mirror_to' => 'ai.store.memory.catalog']]]],
            'when@test' => ['store' => ['doctrine' => ['products' => ['entity' => 'App\\Entity\\Product', 'mirror_to' => null]]]],
        ]);

        $this->assertTrue($container->hasDefinition('ai.store.doctrine.products'));
        $this->assertFalse($container->hasDefinition('ai.store.doctrine.products.mirror_listener'));
        $this->assertTrue($container->hasDefinition('ai.store.doctrine.products.embedding_listener'));
    }

    public function testDoctrineStoreMirrorsTheEntityIntoAnotherStore()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'doctrine' => [
                        'products' => [
                            'entity' => 'App\\Entity\\Product',
                            'vectorizer' => 'ai.vectorizer.my_vectorizer',
                            'mirror_to' => 'ai.store.memory.catalog',
                        ],
                    ],
                    'memory' => [
                        'catalog' => [],
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.store.doctrine.products'));
        $this->assertFalse($container->hasDefinition('ai.store.doctrine.products.embedding_listener'));

        $listener = $container->getDefinition('ai.store.doctrine.products.mirror_listener');
        $this->assertSame(MirrorListener::class, $listener->getClass());
        $this->assertSame('ai.store.doctrine.products.embedder', (string) $listener->getArgument(0));
        $this->assertSame('ai.store.memory.catalog', (string) $listener->getArgument(1));
        $this->assertSame('App\\Entity\\Product', $listener->getArgument(2));
        $this->assertSame([['event' => 'onFlush'], ['event' => 'postFlush']], $listener->getTag('doctrine.event_listener'));

        $entityIndexer = $container->getDefinition('ai.store.doctrine.products.entity_indexer');
        $this->assertSame('ai.store.doctrine.products.mirror_listener', (string) $entityIndexer->getArgument(3));
        $this->assertTrue($container->hasDefinition('ai.indexer.products'));

        $retriever = $container->getDefinition('ai.retriever.products');
        $this->assertSame(EntityRetriever::class, $retriever->getClass());
        $this->assertSame('doctrine.orm.entity_manager', (string) $retriever->getArgument(1));
        $this->assertSame([['name' => 'products']], $retriever->getTag('ai.retriever'));

        $innerRetriever = $container->getDefinition('ai.store.doctrine.products.retriever');
        $this->assertSame('ai.store.memory.catalog', (string) $innerRetriever->getArgument(0));
        $this->assertSame('ai.vectorizer.my_vectorizer', (string) $innerRetriever->getArgument(1));
    }

    public function testDoctrineStoreMirrorNeedsAVectorizer()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The Doctrine store "products" needs a "vectorizer"');

        $this->buildContainer([
            'ai' => [
                'store' => [
                    'doctrine' => [
                        'products' => [
                            'entity' => 'App\\Entity\\Product',
                            'mirror_to' => 'ai.store.memory.catalog',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testRetrieverMustNotShareTheNameOfAMirroringDoctrineStore()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Retriever "products" is already defined by the doctrine store of the same name');

        $this->buildContainer([
            'ai' => [
                'store' => [
                    'doctrine' => [
                        'products' => [
                            'entity' => 'App\\Entity\\Product',
                            'vectorizer' => 'ai.vectorizer.my_vectorizer',
                            'mirror_to' => 'ai.store.memory.catalog',
                        ],
                    ],
                ],
                'retriever' => [
                    'products' => [
                        'store' => 'ai.store.memory.catalog',
                        'vectorizer' => 'ai.vectorizer.my_vectorizer',
                    ],
                ],
            ],
        ]);
    }

    public function testIndexerMustNotShareTheNameOfADoctrineStore()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Indexer "movies" is already defined by the doctrine store of the same name');

        $this->buildContainer([
            'ai' => [
                'store' => [
                    'doctrine' => [
                        'movies' => [
                            'entity' => 'App\\Entity\\Movie',
                            'vectorizer' => 'ai.vectorizer.my_vectorizer',
                        ],
                    ],
                ],
                'indexer' => [
                    'movies' => [
                        'loader' => InMemoryLoader::class,
                        'vectorizer' => 'ai.vectorizer.my_vectorizer',
                        'store' => 'ai.store.doctrine.movies',
                    ],
                ],
            ],
        ]);
    }

    public function testDoctrineStoreRegistersTheVectorTypeWithDoctrine()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', 'test');
        $container->registerExtension(new class extends Extension {
            public function load(array $configs, ContainerBuilder $container): void
            {
            }

            public function getAlias(): string
            {
                return 'doctrine';
            }
        });
        $extension = (new AiBundle())->getContainerExtension();
        $this->assertInstanceOf(PrependExtensionInterface::class, $extension);
        $container->registerExtension($extension);
        $container->loadFromExtension('ai', ['store' => ['doctrine' => ['movies' => ['entity' => 'App\\Entity\\Movie']]]]);

        $extension->prepend($container);

        $this->assertSame([['dbal' => ['types' => ['vector' => VectorType::class]]]], $container->getExtensionConfig('doctrine'));
    }

    public function testIndexerWithConfiguredVectorizer()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'vectorizer' => [
                    'my_vectorizer' => [
                        'platform' => 'my_platform_service_id',
                        'model' => 'text-embedding-3-small',
                    ],
                ],
                'indexer' => [
                    'my_indexer' => [
                        'loader' => InMemoryLoader::class,
                        'vectorizer' => 'ai.vectorizer.my_vectorizer',
                        'store' => 'ai.store.memory.my_store',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer'));
        $this->assertTrue($container->hasDefinition('ai.vectorizer.my_vectorizer'));
        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer.processor'));

        // Check SourceIndexer: [0]=loader, [1]=processor
        $indexerDefinition = $container->getDefinition('ai.indexer.my_indexer');
        $arguments = $indexerDefinition->getArguments();

        $this->assertInstanceOf(Reference::class, $arguments[0]);
        $this->assertSame(InMemoryLoader::class, (string) $arguments[0]);

        $this->assertInstanceOf(Reference::class, $arguments[1]);
        $this->assertSame('ai.indexer.my_indexer.processor', (string) $arguments[1]);

        // Check DocumentProcessor: [0]=vectorizer, [1]=store, [2]=filters, [3]=transformers, [4]=logger
        $processorDefinition = $container->getDefinition('ai.indexer.my_indexer.processor');
        $processorArgs = $processorDefinition->getArguments();

        $this->assertInstanceOf(Reference::class, $processorArgs[0]);
        $this->assertSame('ai.vectorizer.my_vectorizer', (string) $processorArgs[0]);

        // Should not create model-specific vectorizer when using configured one
        $this->assertFalse($container->hasDefinition('ai.indexer.my_indexer.vectorizer'));
        $this->assertFalse($container->hasDefinition('ai.indexer.my_indexer.model'));
    }

    public function testIndexerWithStringSource()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'indexer' => [
                    'my_indexer' => [
                        'loader' => InMemoryLoader::class,
                        'source' => 'https://example.com/feed.xml',
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                    ],
                ],
            ],
        ]);

        // With source configured, main service is ConfiguredSourceIndexer
        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer'));
        $configuredIndexerDefinition = $container->getDefinition('ai.indexer.my_indexer');
        $this->assertSame(ConfiguredSourceIndexer::class, $configuredIndexerDefinition->getClass());
        $arguments = $configuredIndexerDefinition->getArguments();

        // ConfiguredSourceIndexer arguments: [0] = inner indexer reference, [1] = source
        $this->assertInstanceOf(Reference::class, $arguments[0]);
        $this->assertSame('ai.indexer.my_indexer.inner', (string) $arguments[0]);
        $this->assertSame('https://example.com/feed.xml', $arguments[1]);
    }

    public function testIndexerWithArraySource()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'indexer' => [
                    'my_indexer' => [
                        'loader' => InMemoryLoader::class,
                        'source' => [
                            '/path/to/file1.txt',
                            '/path/to/file2.txt',
                            'https://example.com/feed.xml',
                        ],
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                    ],
                ],
            ],
        ]);

        // With source configured, main service is ConfiguredSourceIndexer
        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer'));
        $configuredIndexerDefinition = $container->getDefinition('ai.indexer.my_indexer');
        $this->assertSame(ConfiguredSourceIndexer::class, $configuredIndexerDefinition->getClass());
        $arguments = $configuredIndexerDefinition->getArguments();

        // ConfiguredSourceIndexer arguments: [0] = inner indexer reference, [1] = source
        $this->assertIsArray($arguments[1]);
        $this->assertCount(3, $arguments[1]);
        $this->assertSame([
            '/path/to/file1.txt',
            '/path/to/file2.txt',
            'https://example.com/feed.xml',
        ], $arguments[1]);
    }

    public function testIndexerWithNullSource()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'indexer' => [
                    'my_indexer' => [
                        'loader' => InMemoryLoader::class,
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                        // source not configured, should default to null - no ConfiguredSourceIndexer wrapper
                    ],
                ],
            ],
        ]);

        // Without source configured, main service is SourceIndexer directly (no ConfiguredSourceIndexer wrapper)
        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer'));
        $this->assertFalse($container->hasDefinition('ai.indexer.my_indexer.inner'));
        $indexerDefinition = $container->getDefinition('ai.indexer.my_indexer');
        $this->assertSame(SourceIndexer::class, $indexerDefinition->getClass());
    }

    public function testIndexerWithoutLoader()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'indexer' => [
                    'my_indexer' => [
                        // No loader configured - should create DocumentIndexer
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                    ],
                ],
            ],
        ]);

        // Without loader configured, main service is DocumentIndexer for direct document indexing
        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer'));
        $this->assertFalse($container->hasDefinition('ai.indexer.my_indexer.inner'));
        $indexerDefinition = $container->getDefinition('ai.indexer.my_indexer');
        $this->assertSame(DocumentIndexer::class, $indexerDefinition->getClass());

        // Should have processor as only argument
        $arguments = $indexerDefinition->getArguments();
        $this->assertCount(1, $arguments);
        $this->assertInstanceOf(Reference::class, $arguments[0]);
        $this->assertSame('ai.indexer.my_indexer.processor', (string) $arguments[0]);
    }

    public function testIndexerWithSourceButWithoutLoaderThrowsException()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Indexer "my_indexer" has a "source" configured but no "loader". A loader is required to process sources.');

        $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'indexer' => [
                    'my_indexer' => [
                        // Source configured without loader - should throw exception
                        'source' => '/path/to/file.txt',
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                    ],
                ],
            ],
        ]);
    }

    public function testIndexerWithConfiguredTransformers()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'indexer' => [
                    'my_indexer' => [
                        'loader' => InMemoryLoader::class,
                        'transformers' => [
                            TextTrimTransformer::class,
                            'App\CustomTransformer',
                        ],
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer'));
        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer.processor'));

        // Check SourceIndexer: [0]=loader, [1]=processor
        $indexerDefinition = $container->getDefinition('ai.indexer.my_indexer');
        $indexerArgs = $indexerDefinition->getArguments();

        $this->assertInstanceOf(Reference::class, $indexerArgs[0]);
        $this->assertSame(InMemoryLoader::class, (string) $indexerArgs[0]);

        $this->assertInstanceOf(Reference::class, $indexerArgs[1]);
        $this->assertSame('ai.indexer.my_indexer.processor', (string) $indexerArgs[1]);

        // Check DocumentProcessor: [0]=vectorizer, [1]=store, [2]=filters, [3]=transformers, [4]=logger
        $processorDefinition = $container->getDefinition('ai.indexer.my_indexer.processor');
        $processorArgs = $processorDefinition->getArguments();

        $this->assertSame([], $processorArgs[2]); // Empty filters
        $this->assertIsArray($processorArgs[3]);
        $this->assertCount(2, $processorArgs[3]);

        $this->assertInstanceOf(Reference::class, $processorArgs[3][0]);
        $this->assertSame(TextTrimTransformer::class, (string) $processorArgs[3][0]);

        $this->assertInstanceOf(Reference::class, $processorArgs[3][1]);
        $this->assertSame('App\CustomTransformer', (string) $processorArgs[3][1]);
    }

    public function testIndexerWithEmptyTransformers()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'indexer' => [
                    'my_indexer' => [
                        'loader' => InMemoryLoader::class,
                        'transformers' => [],
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer'));
        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer.processor'));

        // Check DocumentProcessor: [0]=vectorizer, [1]=store, [2]=filters, [3]=transformers, [4]=logger
        $processorDefinition = $container->getDefinition('ai.indexer.my_indexer.processor');
        $processorArgs = $processorDefinition->getArguments();

        $this->assertSame([], $processorArgs[2]); // Empty filters
        $this->assertSame([], $processorArgs[3]); // Empty transformers
    }

    public function testIndexerWithoutTransformers()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'indexer' => [
                    'my_indexer' => [
                        'loader' => InMemoryLoader::class,
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                        // transformers not configured, should default to empty array
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer'));
        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer.processor'));

        // Check DocumentProcessor: [0]=vectorizer, [1]=store, [2]=filters, [3]=transformers, [4]=logger
        $processorDefinition = $container->getDefinition('ai.indexer.my_indexer.processor');
        $processorArgs = $processorDefinition->getArguments();

        $this->assertSame([], $processorArgs[2]); // Empty filters
        $this->assertSame([], $processorArgs[3]); // Empty transformers
    }

    public function testIndexerWithSourceAndTransformers()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'indexer' => [
                    'my_indexer' => [
                        'loader' => InMemoryLoader::class,
                        'source' => [
                            '/path/to/file1.txt',
                            '/path/to/file2.txt',
                        ],
                        'transformers' => [
                            TextTrimTransformer::class,
                        ],
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                    ],
                ],
            ],
        ]);

        // With source configured, main service is ConfiguredSourceIndexer
        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer'));
        $configuredIndexerDefinition = $container->getDefinition('ai.indexer.my_indexer');
        $this->assertSame(ConfiguredSourceIndexer::class, $configuredIndexerDefinition->getClass());
        $configuredArguments = $configuredIndexerDefinition->getArguments();

        // Check source on ConfiguredSourceIndexer
        $this->assertIsArray($configuredArguments[1]);
        $this->assertCount(2, $configuredArguments[1]);
        $this->assertSame([
            '/path/to/file1.txt',
            '/path/to/file2.txt',
        ], $configuredArguments[1]);

        // Check inner indexer: [0]=loader, [1]=processor
        $innerIndexerDefinition = $container->getDefinition('ai.indexer.my_indexer.inner');
        $arguments = $innerIndexerDefinition->getArguments();

        $this->assertInstanceOf(Reference::class, $arguments[0]);
        $this->assertSame(InMemoryLoader::class, (string) $arguments[0]);

        $this->assertInstanceOf(Reference::class, $arguments[1]);
        $this->assertSame('ai.indexer.my_indexer.processor', (string) $arguments[1]);

        // Check DocumentProcessor: [0]=vectorizer, [1]=store, [2]=filters, [3]=transformers, [4]=logger
        $processorDefinition = $container->getDefinition('ai.indexer.my_indexer.processor');
        $processorArgs = $processorDefinition->getArguments();

        $this->assertInstanceOf(Reference::class, $processorArgs[0]);
        $this->assertSame('my_vectorizer_service', (string) $processorArgs[0]);

        $this->assertInstanceOf(Reference::class, $processorArgs[1]);
        $this->assertSame('ai.store.memory.my_store', (string) $processorArgs[1]);

        $this->assertSame([], $processorArgs[2]); // Empty filters
        $this->assertIsArray($processorArgs[3]);
        $this->assertCount(1, $processorArgs[3]);
        $this->assertInstanceOf(Reference::class, $processorArgs[3][0]);
        $this->assertSame(TextTrimTransformer::class, (string) $processorArgs[3][0]);
    }

    public function testIndexerWithConfiguredFilters()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'indexer' => [
                    'my_indexer' => [
                        'loader' => InMemoryLoader::class,
                        'filters' => [
                            TextContainsFilter::class,
                            'App\CustomFilter',
                        ],
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer'));
        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer.processor'));

        // Check DocumentProcessor: [0]=vectorizer, [1]=store, [2]=filters, [3]=transformers, [4]=logger
        $processorDefinition = $container->getDefinition('ai.indexer.my_indexer.processor');
        $processorArgs = $processorDefinition->getArguments();

        // Verify filters are in the correct position (index 2)
        $this->assertIsArray($processorArgs[2]);
        $this->assertCount(2, $processorArgs[2]);

        $this->assertInstanceOf(Reference::class, $processorArgs[2][0]);
        $this->assertSame(TextContainsFilter::class, (string) $processorArgs[2][0]);

        $this->assertInstanceOf(Reference::class, $processorArgs[2][1]);
        $this->assertSame('App\CustomFilter', (string) $processorArgs[2][1]);

        // Verify transformers are in the correct position (index 3, after filters)
        $this->assertSame([], $processorArgs[3]); // Empty transformers
    }

    public function testIndexerWithEmptyFilters()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'indexer' => [
                    'my_indexer' => [
                        'loader' => InMemoryLoader::class,
                        'filters' => [],
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer'));
        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer.processor'));

        // Check DocumentProcessor: [0]=vectorizer, [1]=store, [2]=filters, [3]=transformers, [4]=logger
        $processorDefinition = $container->getDefinition('ai.indexer.my_indexer.processor');
        $processorArgs = $processorDefinition->getArguments();

        $this->assertSame([], $processorArgs[2]); // Empty filters
    }

    public function testIndexerWithoutFilters()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'indexer' => [
                    'my_indexer' => [
                        'loader' => InMemoryLoader::class,
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                        // filters not configured, should default to empty array
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer'));
        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer.processor'));

        // Check DocumentProcessor: [0]=vectorizer, [1]=store, [2]=filters, [3]=transformers, [4]=logger
        $processorDefinition = $container->getDefinition('ai.indexer.my_indexer.processor');
        $processorArgs = $processorDefinition->getArguments();

        $this->assertSame([], $processorArgs[2]); // Empty filters
    }

    public function testIndexerWithFiltersAndTransformers()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'indexer' => [
                    'my_indexer' => [
                        'loader' => InMemoryLoader::class,
                        'filters' => [
                            TextContainsFilter::class,
                        ],
                        'transformers' => [
                            TextTrimTransformer::class,
                        ],
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer'));
        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer.processor'));

        // Check DocumentProcessor: [0]=vectorizer, [1]=store, [2]=filters, [3]=transformers, [4]=logger
        $processorDefinition = $container->getDefinition('ai.indexer.my_indexer.processor');
        $processorArgs = $processorDefinition->getArguments();

        // Verify filters are at index 2
        $this->assertIsArray($processorArgs[2]);
        $this->assertCount(1, $processorArgs[2]);
        $this->assertInstanceOf(Reference::class, $processorArgs[2][0]);
        $this->assertSame(TextContainsFilter::class, (string) $processorArgs[2][0]);

        // Verify transformers are at index 3
        $this->assertIsArray($processorArgs[3]);
        $this->assertCount(1, $processorArgs[3]);
        $this->assertInstanceOf(Reference::class, $processorArgs[3][0]);
        $this->assertSame(TextTrimTransformer::class, (string) $processorArgs[3][0]);
    }

    public function testIndexerWithSourceFiltersAndTransformers()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'indexer' => [
                    'my_indexer' => [
                        'loader' => InMemoryLoader::class,
                        'source' => [
                            '/path/to/file1.txt',
                            '/path/to/file2.txt',
                        ],
                        'filters' => [
                            TextContainsFilter::class,
                        ],
                        'transformers' => [
                            TextTrimTransformer::class,
                        ],
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                    ],
                ],
            ],
        ]);

        // With source configured, main service is ConfiguredSourceIndexer
        $this->assertTrue($container->hasDefinition('ai.indexer.my_indexer'));
        $configuredIndexerDefinition = $container->getDefinition('ai.indexer.my_indexer');
        $this->assertSame(ConfiguredSourceIndexer::class, $configuredIndexerDefinition->getClass());
        $configuredArguments = $configuredIndexerDefinition->getArguments();

        // ConfiguredSourceIndexer: [0] = inner indexer reference, [1] = source
        $this->assertInstanceOf(Reference::class, $configuredArguments[0]);
        $this->assertSame('ai.indexer.my_indexer.inner', (string) $configuredArguments[0]);
        $this->assertIsArray($configuredArguments[1]); // source
        $this->assertCount(2, $configuredArguments[1]);
        $this->assertSame(['/path/to/file1.txt', '/path/to/file2.txt'], $configuredArguments[1]);

        // Check inner indexer: [0]=loader, [1]=processor
        $innerIndexerDefinition = $container->getDefinition('ai.indexer.my_indexer.inner');
        $arguments = $innerIndexerDefinition->getArguments();

        $this->assertInstanceOf(Reference::class, $arguments[0]); // loader
        $this->assertSame(InMemoryLoader::class, (string) $arguments[0]);

        $this->assertInstanceOf(Reference::class, $arguments[1]); // processor
        $this->assertSame('ai.indexer.my_indexer.processor', (string) $arguments[1]);

        // Check DocumentProcessor: [0]=vectorizer, [1]=store, [2]=filters, [3]=transformers, [4]=logger
        $processorDefinition = $container->getDefinition('ai.indexer.my_indexer.processor');
        $processorArgs = $processorDefinition->getArguments();

        $this->assertInstanceOf(Reference::class, $processorArgs[0]); // vectorizer
        $this->assertSame('my_vectorizer_service', (string) $processorArgs[0]);

        $this->assertInstanceOf(Reference::class, $processorArgs[1]); // store
        $this->assertSame('ai.store.memory.my_store', (string) $processorArgs[1]);

        $this->assertIsArray($processorArgs[2]); // filters
        $this->assertCount(1, $processorArgs[2]);
        $this->assertInstanceOf(Reference::class, $processorArgs[2][0]);
        $this->assertSame(TextContainsFilter::class, (string) $processorArgs[2][0]);

        $this->assertIsArray($processorArgs[3]); // transformers
        $this->assertCount(1, $processorArgs[3]);
        $this->assertInstanceOf(Reference::class, $processorArgs[3][0]);
        $this->assertSame(TextTrimTransformer::class, (string) $processorArgs[3][0]);

        $this->assertInstanceOf(Reference::class, $processorArgs[4]); // logger
        $this->assertSame('logger', (string) $processorArgs[4]);
    }

    public function testInjectionIndexerAliasIsRegistered()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'indexer' => [
                    'my_indexer' => [
                        'loader' => InMemoryLoader::class,
                        'transformers' => [],
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                    ],
                    'another' => [
                        'loader' => InMemoryLoader::class,
                        'transformers' => [],
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasAlias(IndexerInterface::class.' $myIndexer'));
        $this->assertTrue($container->hasAlias(IndexerInterface::class.' $another'));
    }

    public function testRetrieverWithConfiguredVectorizer()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'vectorizer' => [
                    'my_vectorizer' => [
                        'platform' => 'my_platform_service_id',
                        'model' => 'text-embedding-3-small',
                    ],
                ],
                'retriever' => [
                    'my_retriever' => [
                        'vectorizer' => 'ai.vectorizer.my_vectorizer',
                        'store' => 'ai.store.memory.my_store',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.retriever.my_retriever'));
        $this->assertTrue($container->hasDefinition('ai.vectorizer.my_vectorizer'));

        $retrieverDefinition = $container->getDefinition('ai.retriever.my_retriever');
        $arguments = $retrieverDefinition->getArguments();

        $this->assertInstanceOf(Reference::class, $arguments[0]);
        $this->assertSame('ai.store.memory.my_store', (string) $arguments[0]);

        $this->assertInstanceOf(Reference::class, $arguments[1]);
        $this->assertSame('ai.vectorizer.my_vectorizer', (string) $arguments[1]);

        $this->assertInstanceOf(Reference::class, $arguments[2]); // eventDispatcher
        $this->assertSame('event_dispatcher', (string) $arguments[2]);

        $this->assertInstanceOf(Reference::class, $arguments[3]); // logger
        $this->assertSame('logger', (string) $arguments[3]);
    }

    public function testRetrieverAliasIsRegistered()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'retriever' => [
                    'my_retriever' => [
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                    ],
                    'another' => [
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasAlias(RetrieverInterface::class.' $myRetriever'));
        $this->assertTrue($container->hasAlias(RetrieverInterface::class.' $another'));
    }

    public function testSingleRetrieverCreatesDefaultAlias()
    {
        $container = $this->buildContainer([
            'ai' => [
                'store' => [
                    'memory' => [
                        'my_store' => [],
                    ],
                ],
                'retriever' => [
                    'default' => [
                        'vectorizer' => 'my_vectorizer_service',
                        'store' => 'ai.store.memory.my_store',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.retriever.default'));
        $this->assertTrue($container->hasAlias(RetrieverInterface::class));
    }

    public function testValidMultiAgentConfiguration()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'dispatcher' => [
                        'model' => 'gpt-4o-mini',
                    ],
                    'technical' => [
                        'model' => 'gpt-4',
                    ],
                    'general' => [
                        'model' => 'claude-3-opus-20240229',
                    ],
                ],
                'multi_agent' => [
                    'support' => [
                        'orchestrator' => 'dispatcher',
                        'fallback' => 'general',
                        'handoffs' => [
                            'technical' => ['code', 'debug', 'error'],
                        ],
                    ],
                ],
            ],
        ]);

        // Verify the MultiAgent service is created
        $this->assertTrue($container->hasDefinition('ai.multi_agent.support'));

        $multiAgentDefinition = $container->getDefinition('ai.multi_agent.support');

        // Verify the class is correct
        $this->assertSame(MultiAgent::class, $multiAgentDefinition->getClass());

        // Verify arguments
        $arguments = $multiAgentDefinition->getArguments();
        $this->assertCount(4, $arguments);

        // First argument: orchestrator agent reference
        $this->assertInstanceOf(Reference::class, $arguments[0]);
        $this->assertSame('ai.agent.dispatcher', (string) $arguments[0]);

        // Second argument: handoffs array
        $handoffs = $arguments[1];
        $this->assertIsArray($handoffs);
        $this->assertCount(1, $handoffs);

        // Verify handoff structure
        $handoff = $handoffs[0];
        $this->assertInstanceOf(Definition::class, $handoff);
        $this->assertSame(Handoff::class, $handoff->getClass());
        $handoffArgs = $handoff->getArguments();
        $this->assertCount(2, $handoffArgs);
        $this->assertInstanceOf(Reference::class, $handoffArgs[0]);
        $this->assertSame('ai.agent.technical', (string) $handoffArgs[0]);
        $this->assertSame(['code', 'debug', 'error'], $handoffArgs[1]);

        // Third argument: fallback agent reference
        $this->assertInstanceOf(Reference::class, $arguments[2]);
        $this->assertSame('ai.agent.general', (string) $arguments[2]);

        // Fourth argument: name
        $this->assertSame('support', $arguments[3]);

        // Verify the MultiAgent service has proper tags
        $tags = $multiAgentDefinition->getTags();
        $this->assertArrayHasKey('ai.agent', $tags);
        $this->assertSame([['name' => 'support']], $tags['ai.agent']);

        // Verify alias is created
        $this->assertTrue($container->hasAlias(AgentInterface::class.' $support'));
    }

    public function testMultiAgentWithMultipleHandoffs()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'orchestrator' => [
                        'model' => 'gpt-4o-mini',
                    ],
                    'code_expert' => [
                        'model' => 'gpt-4',
                    ],
                    'billing_expert' => [
                        'model' => 'gpt-4',
                    ],
                    'general_assistant' => [
                        'model' => 'claude-3-opus-20240229',
                    ],
                ],
                'multi_agent' => [
                    'customer_service' => [
                        'orchestrator' => 'orchestrator',
                        'fallback' => 'general_assistant',
                        'handoffs' => [
                            'code_expert' => ['bug', 'code', 'programming', 'technical'],
                            'billing_expert' => ['payment', 'invoice', 'subscription', 'refund'],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.multi_agent.customer_service'));

        $multiAgentDefinition = $container->getDefinition('ai.multi_agent.customer_service');
        $handoffs = $multiAgentDefinition->getArgument(1);

        $this->assertIsArray($handoffs);
        $this->assertCount(2, $handoffs);

        // Both handoffs should be Definition objects
        foreach ($handoffs as $handoff) {
            $this->assertInstanceOf(Definition::class, $handoff);
            $this->assertSame(Handoff::class, $handoff->getClass());
            $handoffArgs = $handoff->getArguments();
            $this->assertCount(2, $handoffArgs);
            $this->assertInstanceOf(Reference::class, $handoffArgs[0]);
            $this->assertIsArray($handoffArgs[1]);
        }

        // Verify first handoff (code_expert)
        $codeHandoff = $handoffs[0];
        $codeHandoffArgs = $codeHandoff->getArguments();
        $this->assertSame('ai.agent.code_expert', (string) $codeHandoffArgs[0]);
        $this->assertSame(['bug', 'code', 'programming', 'technical'], $codeHandoffArgs[1]);

        // Verify second handoff (billing_expert)
        $billingHandoff = $handoffs[1];
        $billingHandoffArgs = $billingHandoff->getArguments();
        $this->assertSame('ai.agent.billing_expert', (string) $billingHandoffArgs[0]);
        $this->assertSame(['payment', 'invoice', 'subscription', 'refund'], $billingHandoffArgs[1]);
    }

    public function testEmptyHandoffsThrowsException()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The path "ai.multi_agent.support.handoffs" should have at least 1 element(s) defined.');

        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'orchestrator' => [
                        'model' => 'gpt-4o-mini',
                    ],
                    'general' => [
                        'model' => 'claude-3-opus-20240229',
                    ],
                ],
                'multi_agent' => [
                    'support' => [
                        'orchestrator' => 'orchestrator',
                        'fallback' => 'general',
                        'handoffs' => [],
                    ],
                ],
            ],
        ]);
    }

    public function testEmptyWhenConditionsThrowsException()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The path "ai.multi_agent.support.handoffs.technical" should have at least 1 element(s) defined.');

        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'orchestrator' => [
                        'model' => 'gpt-4o-mini',
                    ],
                    'technical' => [
                        'model' => 'gpt-4',
                    ],
                    'general' => [
                        'model' => 'claude-3-opus-20240229',
                    ],
                ],
                'multi_agent' => [
                    'support' => [
                        'orchestrator' => 'orchestrator',
                        'fallback' => 'general',
                        'handoffs' => [
                            'technical' => [],
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testMultiAgentReferenceToNonExistingAgentThrowsException()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The agent "non_existing" referenced in multi-agent "support" as orchestrator does not exist');

        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'general' => [
                        'model' => 'claude-3-opus-20240229',
                    ],
                ],
                'multi_agent' => [
                    'support' => [
                        'orchestrator' => 'non_existing',
                        'fallback' => 'general',
                        'handoffs' => [
                            'general' => ['help'],
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testAgentAndMultiAgentNameConflictThrowsException()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Agent names and multi-agent names must be unique. Duplicate name(s) found: "support"');

        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'support' => [
                        'model' => 'gpt-4o-mini',
                    ],
                ],
                'multi_agent' => [
                    'support' => [
                        'orchestrator' => 'dispatcher',
                        'fallback' => 'general',
                        'handoffs' => [
                            'technical' => ['code', 'debug'],
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testMultipleAgentAndMultiAgentNameConflictsThrowsException()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Agent names and multi-agent names must be unique. Duplicate name(s) found: "support, billing"');

        $this->buildContainer([
            'ai' => [
                'agent' => [
                    'support' => [
                        'model' => 'gpt-4o-mini',
                    ],
                    'billing' => [
                        'model' => 'gpt-4o-mini',
                    ],
                ],
                'multi_agent' => [
                    'support' => [
                        'orchestrator' => 'dispatcher',
                        'fallback' => 'general',
                        'handoffs' => [
                            'technical' => ['code', 'debug'],
                        ],
                    ],
                    'billing' => [
                        'orchestrator' => 'dispatcher',
                        'fallback' => 'general',
                        'handoffs' => [
                            'payments' => ['payment', 'invoice'],
                        ],
                    ],
                ],
            ],
        ]);
    }

    #[TestDox('Comprehensive multi-agent configuration with all features works correctly')]
    public function testStoreNameConflictAcrossTypesThrowsException()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The stores "cache.default", "memory.default" have conflicting names, store names must be unique across all store types.');

        $this->buildContainer([
            'ai' => [
                'store' => [
                    'cache' => [
                        'default' => [],
                        'blog' => [],
                    ],
                    'memory' => [
                        'default' => [],
                        'docs' => [],
                    ],
                ],
            ],
        ]);
    }

    public function testMessageStoreNameConflictAcrossTypesThrowsException()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The message stores "cache.chat", "memory.chat", "session.chat" have conflicting names, message store names must be unique across all message store types.');

        $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'cache' => [
                        'chat' => [],
                    ],
                    'memory' => [
                        'chat' => [],
                        'support' => [],
                    ],
                    'session' => [
                        'chat' => [],
                        'support' => [],
                    ],
                ],
            ],
        ]);
    }

    public function testStoreNamesConflictingAsArgumentNameThrowsException()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The stores "cache.blog_store", "memory.blogStore" have conflicting names, store names must be unique across all store types.');

        $this->buildContainer([
            'ai' => [
                'store' => [
                    'cache' => [
                        'blog_store' => [],
                    ],
                    'memory' => [
                        'blogStore' => [],
                    ],
                ],
            ],
        ]);
    }

    public function testStoreNamesConflictingInCaseOfFirstLetterThrowsException()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The stores "cache.Main", "memory.main" have conflicting names, store names must be unique across all store types.');

        $this->buildContainer([
            'ai' => [
                'store' => [
                    'cache' => [
                        'Main' => [],
                    ],
                    'memory' => [
                        'main' => [],
                    ],
                ],
            ],
        ]);
    }

    public function testDoctrineStoreNameConflictThrowsException()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The stores "doctrine.movies", "memory.movies" have conflicting names, store names must be unique across all store types.');

        $this->buildContainer([
            'ai' => [
                'store' => [
                    'doctrine' => [
                        'movies' => [
                            'entity' => 'App\\Entity\\Movie',
                        ],
                    ],
                    'memory' => [
                        'movies' => [],
                    ],
                ],
            ],
        ]);
    }

    public function testDoctrineMessageStoreNameConflictThrowsException()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The message stores "doctrine.dbal.chat", "memory.chat" have conflicting names, message store names must be unique across all message store types.');

        $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'doctrine' => [
                        'dbal' => [
                            'chat' => [
                                'connection' => 'default',
                            ],
                        ],
                    ],
                    'memory' => [
                        'chat' => [],
                    ],
                ],
            ],
        ]);
    }

    public function testDoctrineMessageStoreNamesAreNotConfusedWithDriver()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'doctrine' => [
                        'dbal' => [
                            'chat' => [
                                'connection' => 'default',
                            ],
                        ],
                    ],
                    'memory' => [
                        'dbal' => [],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.message_store.doctrine.dbal.chat'));
        $this->assertTrue($container->hasDefinition('ai.message_store.memory.dbal'));
    }

    public function testFailoverPlatformWorksWithoutModelsAndRateLimiter()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => ['api_key' => 'sk-test'],
                    'failover' => ['main' => ['platforms' => ['ai.platform.openai']]],
                ],
            ],
        ]);

        $router = $container->getDefinition('ai.platform.failover.main')->getArgument(1);
        $this->assertSame([], $router->getArgument(0));
        $this->assertNull($router->getArgument(1));
    }

    #[TestWith(['app.my_platform'])]
    #[TestWith(['ai.platform.cache.cached'])]
    public function testFailoverPlatformRejectsPlatformsWithoutAProvider(string $id)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The platform "ai.platform.failover.main" can only fail over between platforms of a single provider configured under "ai.platform", "%s" given.', $id));

        $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => ['api_key' => 'sk-test'],
                    'cache' => ['cached' => ['platform' => 'ai.platform.openai']],
                    'failover' => ['main' => ['platforms' => [$id]]],
                ],
            ],
        ]);
    }

    public function testFailoverPlatformNameConflictWithPlatformThrowsException()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The platforms "ai.platform.anthropic.default" and "ai.platform.failover.anthropic" have conflicting names, platform names must be unique.');

        $this->buildContainer([
            'ai' => [
                'platform' => [
                    'anthropic' => [
                        'api_key' => 'sk-test',
                    ],
                    'openai' => [
                        'api_key' => 'sk-test',
                    ],
                    'failover' => [
                        'anthropic' => [
                            'platforms' => ['ai.platform.openai', 'ai.platform.anthropic'],
                            'rate_limiter' => 'limiter.failover_platform',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testFailoverPlatformNameConflictingAsArgumentNameThrowsException()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The platforms "ai.platform.azure.main" and "ai.platform.failover.azure_main" have conflicting names, platform names must be unique.');

        $this->buildContainer([
            'ai' => [
                'platform' => [
                    'azure' => [
                        'main' => [
                            'api_key' => 'azure_key',
                            'base_url' => 'myazure.openai.azure.com/',
                            'deployment' => 'gpt-35-turbo',
                            'api_version' => '2024-02-15-preview',
                        ],
                    ],
                    'openai' => [
                        'api_key' => 'sk-openai_key_full',
                    ],
                    'failover' => [
                        'azure_main' => [
                            'platforms' => ['ai.platform.openai', 'ai.platform.azure.main'],
                            'rate_limiter' => 'limiter.failover_platform',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testComprehensiveMultiAgentHappyPath()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    // Orchestrator agent - lightweight dispatcher with tools
                    'orchestrator' => [
                        'model' => 'gpt-4o-mini',
                        'prompt' => [
                            'text' => 'You are a dispatcher that routes requests to specialized agents.',
                            'include_tools' => true,
                        ],
                        'tools' => [
                            ['service' => 'routing_tool', 'description' => 'Routes requests to appropriate agents'],
                        ],
                    ],
                    // Code expert agent with memory and tools
                    'code_expert' => [
                        'model' => 'gpt-4',
                        'prompt' => [
                            'text' => 'You are a senior software engineer specialized in debugging and code optimization.',
                            'include_tools' => true,
                        ],
                        'memory' => 'code_memory_service',
                        'tools' => [
                            ['service' => 'code_analyzer', 'description' => 'Analyzes code for issues'],
                            ['service' => 'test_runner', 'description' => 'Runs unit tests'],
                        ],
                    ],
                    // Documentation expert
                    'docs_expert' => [
                        'model' => 'claude-3-opus-20240229',
                        'prompt' => 'You are a technical documentation specialist.',
                    ],
                    // General support agent with memory
                    'general_support' => [
                        'model' => 'claude-3-sonnet-20240229',
                        'prompt' => [
                            'text' => 'You are a helpful general support assistant.',
                        ],
                        'memory' => 'general_memory_service',
                    ],
                ],
                'multi_agent' => [
                    // Customer support multi-agent system
                    'customer_support' => [
                        'orchestrator' => 'orchestrator',
                        'fallback' => 'general_support',
                        'handoffs' => [
                            'code_expert' => ['bug', 'error', 'code', 'debug', 'performance', 'optimization'],
                            'docs_expert' => ['documentation', 'docs', 'readme', 'api', 'guide', 'tutorial'],
                        ],
                    ],
                    // Development multi-agent system (can reuse agents)
                    'development_assistant' => [
                        'orchestrator' => 'orchestrator',
                        'fallback' => 'code_expert',
                        'handoffs' => [
                            'docs_expert' => ['comment', 'docblock', 'documentation'],
                        ],
                    ],
                ],
            ],
        ]);

        // Verify all agents are created
        $this->assertTrue($container->hasDefinition('ai.agent.orchestrator'));
        $this->assertTrue($container->hasDefinition('ai.agent.code_expert'));
        $this->assertTrue($container->hasDefinition('ai.agent.docs_expert'));
        $this->assertTrue($container->hasDefinition('ai.agent.general_support'));

        // Verify multi-agent services are created
        $this->assertTrue($container->hasDefinition('ai.multi_agent.customer_support'));
        $this->assertTrue($container->hasDefinition('ai.multi_agent.development_assistant'));

        // Test customer_support multi-agent configuration
        $customerSupportDef = $container->getDefinition('ai.multi_agent.customer_support');
        $this->assertSame(MultiAgent::class, $customerSupportDef->getClass());

        $csArguments = $customerSupportDef->getArguments();
        $this->assertCount(4, $csArguments);

        // Orchestrator reference
        $this->assertInstanceOf(Reference::class, $csArguments[0]);
        $this->assertSame('ai.agent.orchestrator', (string) $csArguments[0]);

        // Handoffs
        $csHandoffs = $csArguments[1];
        $this->assertIsArray($csHandoffs);
        $this->assertCount(2, $csHandoffs);

        // Code expert handoff
        $codeHandoff = $csHandoffs[0];
        $this->assertInstanceOf(Definition::class, $codeHandoff);
        $codeHandoffArgs = $codeHandoff->getArguments();
        $this->assertSame('ai.agent.code_expert', (string) $codeHandoffArgs[0]);
        $this->assertSame(['bug', 'error', 'code', 'debug', 'performance', 'optimization'], $codeHandoffArgs[1]);

        // Docs expert handoff
        $docsHandoff = $csHandoffs[1];
        $this->assertInstanceOf(Definition::class, $docsHandoff);
        $docsHandoffArgs = $docsHandoff->getArguments();
        $this->assertSame('ai.agent.docs_expert', (string) $docsHandoffArgs[0]);
        $this->assertSame(['documentation', 'docs', 'readme', 'api', 'guide', 'tutorial'], $docsHandoffArgs[1]);

        // Fallback
        $this->assertInstanceOf(Reference::class, $csArguments[2]);
        $this->assertSame('ai.agent.general_support', (string) $csArguments[2]);

        // Name
        $this->assertSame('customer_support', $csArguments[3]);

        // Verify tags and aliases
        $csTags = $customerSupportDef->getTags();
        $this->assertArrayHasKey('ai.agent', $csTags);
        $this->assertSame([['name' => 'customer_support']], $csTags['ai.agent']);

        $this->assertTrue($container->hasAlias(AgentInterface::class.' $customerSupport'));
        $this->assertTrue($container->hasAlias(AgentInterface::class.' $developmentAssistant'));

        // Test development_assistant multi-agent configuration
        $devAssistantDef = $container->getDefinition('ai.multi_agent.development_assistant');
        $daArguments = $devAssistantDef->getArguments();

        // Verify it uses code_expert as fallback
        $this->assertInstanceOf(Reference::class, $daArguments[2]);
        $this->assertSame('ai.agent.code_expert', (string) $daArguments[2]);

        // Verify it has only docs_expert handoff
        $daHandoffs = $daArguments[1];
        $this->assertCount(1, $daHandoffs);

        // Verify agent components are properly configured

        // Code expert should have memory processor
        $this->assertTrue($container->hasDefinition('ai.agent.code_expert.memory_input_processor'));
        $this->assertTrue($container->hasDefinition('ai.agent.code_expert.static_memory_provider'));

        // Code expert should have tool processor
        $this->assertSame('ai.toolbox.code_expert', (string) $container->getDefinition('ai.agent.code_expert')->getArgument(5));

        // Code expert should have system prompt processor
        $this->assertTrue($container->hasDefinition('ai.agent.code_expert.system_prompt_processor'));

        // Docs expert should have only system prompt processor, no memory
        $this->assertFalse($container->hasDefinition('ai.agent.docs_expert.memory_input_processor'));
        $this->assertTrue($container->hasDefinition('ai.agent.docs_expert.system_prompt_processor'));

        // General support should have memory processor
        $this->assertTrue($container->hasDefinition('ai.agent.general_support.memory_input_processor'));

        // Orchestrator should have tools processor
        $this->assertSame('ai.toolbox.orchestrator', (string) $container->getDefinition('ai.agent.orchestrator')->getArgument(5));
    }

    #[TestDox('Agent model configuration preserves colon notation in model names (e.g., qwen3:0.6b)')]
    #[TestWith(['qwen3:0.6b'])]
    #[TestWith(['deepseek-r1:70b'])]
    #[TestWith(['qwen3-coder:30b'])]
    #[TestWith(['qwen3:0.6b?think=false'])]
    public function testModelConfigurationWithColonNotation(string $model)
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test' => [
                        'model' => [
                            'name' => $model,
                        ],
                    ],
                ],
            ],
        ]);

        $agentDefinition = $container->getDefinition('ai.agent.test');

        $this->assertSame($model, $agentDefinition->getArgument(1));
    }

    #[TestDox('Vectorizer model configuration preserves colon notation in model names (e.g., bge-m3:1024)')]
    #[TestWith(['bge-m3:567m'])]
    #[TestWith(['nomic-embed-text:137m-v1.5-fp16'])]
    #[TestWith(['qwen3-embedding:0.6b?normalize=true'])]
    public function testVectorizerConfigurationWithColonNotation(string $model)
    {
        $container = $this->buildContainer([
            'ai' => [
                'vectorizer' => [
                    'test' => [
                        'model' => [
                            'name' => $model,
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.vectorizer.test');

        $this->assertSame($model, $definition->getArgument(1));
    }

    public function testAgentModelBooleanOptionsArePreserved()
    {
        $container = $this->buildContainer([
            'ai' => [
                'agent' => [
                    'test' => [
                        'model' => [
                            'name' => 'qwen3',
                            'options' => [
                                'stream' => false,
                                'think' => true,
                                'nested' => [
                                    'bool' => false,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $agentDefinition = $container->getDefinition('ai.agent.test');

        $this->assertSame('qwen3', $agentDefinition->getArgument(1));
        $this->assertModelOptionsPlatform($agentDefinition->getArgument(0), PlatformInterface::class, 'qwen3', ['stream' => false, 'think' => true, 'nested' => ['bool' => false]]);
    }

    public function testVectorizerModelBooleanOptionsArePreserved()
    {
        $container = $this->buildContainer([
            'ai' => [
                'vectorizer' => [
                    'test' => [
                        'model' => [
                            'name' => 'text-embedding-3-small',
                            'options' => [
                                'normalize' => false,
                                'cache' => true,
                                'nested' => [
                                    'bool' => false,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $vectorizerDefinition = $container->getDefinition('ai.vectorizer.test');

        $this->assertSame('text-embedding-3-small', $vectorizerDefinition->getArgument(1));
        $this->assertModelOptionsPlatform($vectorizerDefinition->getArgument(0), PlatformInterface::class, 'text-embedding-3-small', ['normalize' => false, 'cache' => true, 'nested' => ['bool' => false]]);
    }

    public function testCachePlatformCanBeUsed()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'ollama' => [
                        'endpoint' => 'http://127.0.0.1:11434',
                    ],
                    'cache' => [
                        'ollama' => [
                            'platform' => 'ai.platform.ollama',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.platform.cache.ollama'));
        $this->assertTrue($container->hasDefinition('ai.platform.cache.result_normalizer'));

        $definition = $container->getDefinition('ai.platform.cache.ollama');

        $this->assertSame(CachePlatform::class, $definition->getClass());
        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());

        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('ai.platform.ollama', (string) $definition->getArgument(0));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(1));
        $this->assertSame(ClockInterface::class, (string) $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('cache.app.taggable', (string) $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('serializer', (string) $definition->getArgument(3));
        $this->assertSame('ollama', $definition->getArgument(4));
        $this->assertNull($definition->getArgument(5));

        $this->assertSame([
            ['interface' => PlatformInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.platform'));
        $this->assertSame([
            ['name' => 'cache.ollama'],
        ], $definition->getTag('ai.platform'));

        $this->assertTrue($container->hasAlias('.Symfony\AI\Platform\PlatformInterface $cache_ollama'));
        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $cacheOllama'));
    }

    public function testCachePlatformCanBeUsedWithoutCustomCacheKey()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'ollama' => [
                        'endpoint' => 'http://127.0.0.1:11434',
                    ],
                    'cache' => [
                        'ollama' => [
                            'platform' => 'ai.platform.ollama',
                            'service' => 'cache.app.taggable',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.platform.cache.ollama'));

        $definition = $container->getDefinition('ai.platform.cache.ollama');

        $this->assertSame(CachePlatform::class, $definition->getClass());
        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());

        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('ai.platform.ollama', (string) $definition->getArgument(0));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(1));
        $this->assertSame(ClockInterface::class, (string) $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('cache.app.taggable', (string) $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('serializer', (string) $definition->getArgument(3));
        $this->assertSame('ollama', $definition->getArgument(4));
        $this->assertNull($definition->getArgument(5));

        $this->assertSame([
            ['interface' => PlatformInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.platform'));
        $this->assertSame([
            ['name' => 'cache.ollama'],
        ], $definition->getTag('ai.platform'));

        $this->assertTrue($container->hasAlias('.Symfony\AI\Platform\PlatformInterface $cache_ollama'));
        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $cacheOllama'));
    }

    public function testCachePlatformCanBeUsedWithCustomTtl()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'ollama' => [
                        'endpoint' => 'http://127.0.0.1:11434',
                    ],
                    'cache' => [
                        'ollama' => [
                            'platform' => 'ai.platform.ollama',
                            'ttl' => 10,
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.platform.cache.ollama'));

        $definition = $container->getDefinition('ai.platform.cache.ollama');

        $this->assertSame(CachePlatform::class, $definition->getClass());
        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());

        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('ai.platform.ollama', (string) $definition->getArgument(0));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(1));
        $this->assertSame(ClockInterface::class, (string) $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('cache.app.taggable', (string) $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('serializer', (string) $definition->getArgument(3));
        $this->assertSame('ollama', $definition->getArgument(4));
        $this->assertSame(10, $definition->getArgument(5));

        $this->assertSame([
            ['interface' => PlatformInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.platform'));
        $this->assertSame([
            ['name' => 'cache.ollama'],
        ], $definition->getTag('ai.platform'));

        $this->assertTrue($container->hasAlias('.Symfony\AI\Platform\PlatformInterface $cache_ollama'));
        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $cacheOllama'));
    }

    public function testCacheMessageStoreCanBeConfiguredWithCustomKey()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'cache' => [
                        'custom' => [
                            'service' => 'cache.app',
                            'key' => 'custom',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.message_store.cache.custom');

        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('cache.app', (string) $definition->getArgument(0));

        $this->assertSame('custom', (string) $definition->getArgument(1));

        $this->assertTrue($definition->hasTag('proxy'));
        $this->assertSame([
            ['interface' => MessageStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.message_store'));
    }

    public function testCacheMessageStoreCanBeConfiguredWithCustomTtl()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'cache' => [
                        'custom' => [
                            'service' => 'cache.app',
                            'ttl' => 3600,
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.message_store.cache.custom');

        $this->assertTrue($definition->isLazy());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('cache.app', (string) $definition->getArgument(0));

        $this->assertSame('custom', (string) $definition->getArgument(1));
        $this->assertSame(3600, (int) $definition->getArgument(2));

        $this->assertSame([
            ['interface' => MessageStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.message_store'));
    }

    public function testCloudflareMessageStoreIsConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'cloudflare' => [
                        'my_cloudflare_message_store' => [
                            'account_id' => 'foo',
                            'api_key' => 'bar',
                            'namespace' => 'random',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.message_store.cloudflare.my_cloudflare_message_store');

        $this->assertTrue($definition->isLazy());
        $this->assertCount(5, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('http_client', (string) $definition->getArgument(0));
        $this->assertSame('random', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertSame('bar', $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('serializer', (string) $definition->getArgument(4));

        $this->assertSame([
            ['interface' => MessageStoreInterface::class],
            ['interface' => ManagedMessageStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.message_store'));
    }

    public function testCloudflareMessageStoreWithCustomEndpointIsConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'cloudflare' => [
                        'my_cloudflare_message_store_with_new_endpoint' => [
                            'account_id' => 'foo',
                            'api_key' => 'bar',
                            'namespace' => 'random',
                            'endpoint_url' => 'https://api.cloudflare.com/client/v6/accounts',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.message_store.cloudflare.my_cloudflare_message_store_with_new_endpoint');

        $this->assertTrue($definition->isLazy());
        $this->assertCount(6, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('http_client', (string) $definition->getArgument(0));
        $this->assertSame('random', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertSame('bar', $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('serializer', (string) $definition->getArgument(4));
        $this->assertSame('https://api.cloudflare.com/client/v6/accounts', $definition->getArgument(5));

        $this->assertSame([
            ['interface' => MessageStoreInterface::class],
            ['interface' => ManagedMessageStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.message_store'));
    }

    public function testDoctrineDbalMessageStoreCanBeConfiguredWithCustomKey()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'doctrine' => [
                        'dbal' => [
                            'default' => [
                                'connection' => 'default',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.message_store.doctrine.dbal.default');

        $this->assertSame('default', (string) $definition->getArgument(0));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(1));
        $this->assertSame('doctrine.dbal.default_connection', (string) $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('serializer', (string) $definition->getArgument(2));

        $this->assertSame([
            ['interface' => MessageStoreInterface::class],
            ['interface' => ManagedMessageStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.message_store'));

        $this->assertSame('ai.message_store.doctrine.dbal.default', (string) $container->getAlias(MessageStoreInterface::class.' $default'));
    }

    public function testDoctrineDbalMessageStoreWithCustomTableNameCanBeConfiguredWithCustomKey()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'doctrine' => [
                        'dbal' => [
                            'default' => [
                                'connection' => 'default',
                                'table_name' => 'foo',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.message_store.doctrine.dbal.default');

        $this->assertSame('foo', (string) $definition->getArgument(0));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(1));
        $this->assertSame('doctrine.dbal.default_connection', (string) $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('serializer', (string) $definition->getArgument(2));

        $this->assertSame([
            ['interface' => MessageStoreInterface::class],
            ['interface' => ManagedMessageStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.message_store'));
    }

    public function testMemoryMessageStoreCanBeConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'memory' => [
                        'custom' => [],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.message_store.memory.custom');

        $this->assertFalse($definition->isLazy());
        $this->assertSame(InMemoryMessageStore::class, $definition->getClass());
        $this->assertSame([], $definition->getArguments());

        $this->assertFalse($definition->hasTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.message_store'));
        $this->assertTrue($definition->hasTag('kernel.reset'));
    }

    public function testMongoDbMessageStoreIsConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'mongodb' => [
                        'custom' => [
                            'collection' => 'foo',
                            'database' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.message_store.mongodb.custom');

        $this->assertTrue($definition->isLazy());
        $this->assertCount(4, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame(MongoDbClient::class, (string) $definition->getArgument(0));
        $this->assertSame('bar', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('serializer', (string) $definition->getArgument(3));

        $this->assertSame([
            ['interface' => MessageStoreInterface::class],
            ['interface' => ManagedMessageStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.message_store'));
        $this->assertTrue($container->hasAlias(MessageStoreInterface::class.' $custom'));
        $this->assertFalse($container->hasAlias(StoreInterface::class.' $custom'));
        $this->assertFalse($container->hasAlias('.'.StoreInterface::class.' $mongodb_custom'));
    }

    public function testMongoDbMessageStoreIsConfiguredWithCustomClient()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'mongodb' => [
                        'custom' => [
                            'client' => 'custom',
                            'collection' => 'foo',
                            'database' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.message_store.mongodb.custom');

        $this->assertTrue($definition->isLazy());
        $this->assertCount(4, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('custom', (string) $definition->getArgument(0));
        $this->assertSame('bar', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('serializer', (string) $definition->getArgument(3));

        $this->assertSame([
            ['interface' => MessageStoreInterface::class],
            ['interface' => ManagedMessageStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.message_store'));
    }

    public function testPogocacheMessageStoreIsConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'pogocache' => [
                        'custom' => [
                            'endpoint' => 'http://127.0.0.1:9401',
                            'password' => 'foo',
                            'key' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.message_store.pogocache.custom');

        $this->assertTrue($definition->isLazy());
        $this->assertCount(5, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('http_client', (string) $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:9401', $definition->getArgument(1));
        $this->assertSame('foo', $definition->getArgument(2));
        $this->assertSame('bar', $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('serializer', (string) $definition->getArgument(4));

        $this->assertSame([
            ['interface' => MessageStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.message_store'));
    }

    public function testRedisMessageStoreIsConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'redis' => [
                        'custom' => [
                            'endpoint' => 'http://127.0.0.1:9401',
                            'index_name' => 'foo',
                            'connection_parameters' => [
                                'foo' => 'bar',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.message_store.redis.custom');

        $this->assertTrue($definition->isLazy());
        $this->assertInstanceOf(Definition::class, $definition->getArgument(0));
        $this->assertSame(\Redis::class, $definition->getArgument(0)->getClass());
        $this->assertSame('foo', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('serializer', (string) $definition->getArgument(2));

        $this->assertSame([
            ['interface' => MessageStoreInterface::class],
            ['interface' => ManagedMessageStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.message_store'));
    }

    public function testRedisMessageStoreIsConfiguredWithCustomClient()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'redis' => [
                        'custom' => [
                            'endpoint' => 'http://127.0.0.1:9401',
                            'index_name' => 'foo',
                            'client' => 'custom.redis',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.message_store.redis.custom');

        $this->assertTrue($definition->isLazy());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('custom.redis', (string) $definition->getArgument(0));
        $this->assertSame('foo', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('serializer', (string) $definition->getArgument(2));

        $this->assertSame([
            ['interface' => MessageStoreInterface::class],
            ['interface' => ManagedMessageStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.message_store'));
    }

    public function testSessionMessageStoreIsConfigured()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'session' => [
                        'custom' => [
                            'identifier' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.message_store.session.custom');

        $this->assertTrue($definition->isLazy());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('request_stack', (string) $definition->getArgument(0));
        $this->assertSame('foo', (string) $definition->getArgument(1));

        $this->assertSame([
            ['interface' => MessageStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.message_store'));
    }

    public function testSurrealDbMessageStoreIsConfiguredWithoutCustomTable()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'surrealdb' => [
                        'custom' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'username' => 'test',
                            'password' => 'test',
                            'namespace' => 'foo',
                            'database' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.message_store.surrealdb.custom');

        $this->assertTrue($definition->isLazy());
        $this->assertCount(8, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('http_client', (string) $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:8000', (string) $definition->getArgument(1));
        $this->assertSame('test', (string) $definition->getArgument(2));
        $this->assertSame('test', (string) $definition->getArgument(3));
        $this->assertSame('foo', (string) $definition->getArgument(4));
        $this->assertSame('bar', (string) $definition->getArgument(5));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(6));
        $this->assertSame('serializer', (string) $definition->getArgument(6));
        $this->assertSame('custom', (string) $definition->getArgument(7));

        $this->assertSame([
            ['interface' => MessageStoreInterface::class],
            ['interface' => ManagedMessageStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.message_store'));
        $this->assertTrue($container->hasAlias(MessageStoreInterface::class.' $custom'));
        $this->assertFalse($container->hasAlias(StoreInterface::class.' $custom'));
        $this->assertFalse($container->hasAlias('.'.StoreInterface::class.' $surrealdb_custom'));
    }

    public function testSurrealDbMessageStoreIsConfiguredWithCustomTable()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'surrealdb' => [
                        'custom' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'username' => 'test',
                            'password' => 'test',
                            'namespace' => 'foo',
                            'database' => 'bar',
                            'table' => 'random',
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.message_store.surrealdb.custom');

        $this->assertTrue($definition->isLazy());
        $this->assertCount(8, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('http_client', (string) $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:8000', (string) $definition->getArgument(1));
        $this->assertSame('test', (string) $definition->getArgument(2));
        $this->assertSame('test', (string) $definition->getArgument(3));
        $this->assertSame('foo', (string) $definition->getArgument(4));
        $this->assertSame('bar', (string) $definition->getArgument(5));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(6));
        $this->assertSame('serializer', (string) $definition->getArgument(6));
        $this->assertSame('random', (string) $definition->getArgument(7));

        $this->assertSame([
            ['interface' => MessageStoreInterface::class],
            ['interface' => ManagedMessageStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.message_store'));
    }

    public function testSurrealDbMessageStoreIsConfiguredWithNamespacedUser()
    {
        $container = $this->buildContainer([
            'ai' => [
                'message_store' => [
                    'surrealdb' => [
                        'custom' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'username' => 'test',
                            'password' => 'test',
                            'namespace' => 'foo',
                            'database' => 'bar',
                            'namespaced_user' => true,
                        ],
                    ],
                ],
            ],
        ]);

        $definition = $container->getDefinition('ai.message_store.surrealdb.custom');

        $this->assertTrue($definition->isLazy());
        $this->assertCount(9, $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0));
        $this->assertSame('http_client', (string) $definition->getArgument(0));
        $this->assertSame('http://127.0.0.1:8000', (string) $definition->getArgument(1));
        $this->assertSame('test', (string) $definition->getArgument(2));
        $this->assertSame('test', (string) $definition->getArgument(3));
        $this->assertSame('foo', (string) $definition->getArgument(4));
        $this->assertSame('bar', (string) $definition->getArgument(5));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(6));
        $this->assertSame('serializer', (string) $definition->getArgument(6));
        $this->assertSame('custom', (string) $definition->getArgument(7));
        $this->assertTrue($definition->getArgument(8));

        $this->assertSame([
            ['interface' => MessageStoreInterface::class],
            ['interface' => ManagedMessageStoreInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.message_store'));
    }

    public function testModelCatalogStringIsShortForService()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'api_key' => 'sk-test',
                        'model_catalog' => 'my_model_catalog',
                    ],
                ],
            ],
        ]);

        $modelCatalog = $container->findDefinition('ai.platform.openai')->getArgument(2);

        $this->assertInstanceOf(Reference::class, $modelCatalog);
        $this->assertSame('my_model_catalog', (string) $modelCatalog);
    }

    public function testModelCatalogUsesBundledCatalogByDefault()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => ['api_key' => 'sk-test'],
                ],
            ],
        ]);

        $this->assertSame('ai.platform.model_catalog.openai', (string) $container->findDefinition('ai.platform.openai')->getArgument(2));
    }

    public function testModelCatalogModelsTakePrecedenceOverBundledCatalog()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'api_key' => 'sk-test',
                        'model_catalog' => [
                            'models' => [
                                'my-custom-model' => [
                                    'class' => Gpt::class,
                                    'capabilities' => ['input-text', 'output-text'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        [$configuredCatalog, $modelCatalog] = $this->getCompositeModelCatalogs($container->findDefinition('ai.platform.openai')->getArgument(2));

        $this->assertSame(InMemoryModelCatalog::class, $configuredCatalog->getClass());
        $this->assertEquals([
            'my-custom-model' => [
                'class' => Gpt::class,
                'capabilities' => [Capability::INPUT_TEXT, Capability::OUTPUT_TEXT],
            ],
        ], $configuredCatalog->getArgument(0));
        $this->assertSame('ai.platform.model_catalog.openai', (string) $modelCatalog);
    }

    public function testModelCatalogModelsDefaultClassToModel()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'vertexai' => [
                        'api_key' => 'test',
                        'model_catalog' => [
                            'models' => [
                                'my-custom-model' => ['capabilities' => ['input-text']],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        [$configuredCatalog, $modelCatalog] = $this->getCompositeModelCatalogs($container->findDefinition('ai.platform.vertexai')->getArgument(4));

        $this->assertSame(Model::class, $configuredCatalog->getArgument(0)['my-custom-model']['class']);
        $this->assertSame('ai.platform.model_catalog.vertexai.gemini', (string) $modelCatalog);
    }

    public function testModelCatalogModelsAreConfiguredPerPlatformInstance()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'azure' => [
                        'with_models' => [
                            'api_key' => 'key',
                            'base_url' => 'my.azure.com',
                            'deployment' => 'gpt',
                            'api_version' => '2024-08-01',
                            'model_catalog' => [
                                'models' => [
                                    'my-custom-model' => ['capabilities' => ['input-text']],
                                ],
                            ],
                        ],
                        'without_models' => [
                            'api_key' => 'key',
                            'base_url' => 'my.azure.com',
                            'deployment' => 'gpt',
                            'api_version' => '2024-08-01',
                        ],
                    ],
                ],
            ],
        ]);

        [, $modelCatalog] = $this->getCompositeModelCatalogs($container->getDefinition('ai.platform.azure.with_models')->getArgument(5));

        $this->assertSame('ai.platform.model_catalog.azure.openai', (string) $modelCatalog);
        $this->assertSame('ai.platform.model_catalog.azure.openai', (string) $container->getDefinition('ai.platform.azure.without_models')->getArgument(5));
    }

    public function testModelCatalogModelsCombineWithCustomService()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'api_key' => 'sk-test',
                        'model_catalog' => [
                            'service' => 'my_model_catalog',
                            'models' => [
                                'my-custom-model' => ['capabilities' => ['input-text']],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        [, $modelCatalog] = $this->getCompositeModelCatalogs($container->findDefinition('ai.platform.openai')->getArgument(2));

        $this->assertSame('my_model_catalog', (string) $modelCatalog);
    }

    public function testModelCatalogModelsCombineWithApiCatalog()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'ollama' => [
                        'endpoint' => 'http://127.0.0.1:11434',
                        'model_catalog' => [
                            'models' => [
                                'my-custom-model' => ['capabilities' => ['input-text']],
                            ],
                        ],
                    ],
                    'edenai' => [
                        'api_key' => 'test',
                        'model_catalog' => [
                            'api' => true,
                            'models' => [
                                'my-custom-model' => ['capabilities' => ['input-text']],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        [, $ollamaCatalog] = $this->getCompositeModelCatalogs($container->findDefinition('ai.platform.ollama')->getArgument(7));
        [, $edenAiCatalog] = $this->getCompositeModelCatalogs($container->findDefinition('ai.platform.edenai')->getArgument(2));

        $this->assertSame([OllamaFactory::class, 'createModelCatalog'], $ollamaCatalog->getFactory());
        $this->assertSame([EdenAiFactory::class, 'createModelCatalog'], $edenAiCatalog->getFactory());
    }

    public function testModelCatalogModelsAreNotCached()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'ollama' => [
                        'model_catalog' => [
                            'cache' => true,
                            'models' => [
                                'my-custom-model' => ['capabilities' => ['input-text']],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        [$configuredCatalog, $modelCatalog] = $this->getCompositeModelCatalogs($container->findDefinition('ai.platform.ollama')->getArgument(7));

        $this->assertSame(InMemoryModelCatalog::class, $configuredCatalog->getClass());
        $this->assertSame(CachedModelCatalog::class, $modelCatalog->getClass());
    }

    #[TestWith(['NonExistentModelClass', 'does not exist'])]
    #[TestWith([\stdClass::class, 'must extend'])]
    public function testModelCatalogModelsRejectInvalidClass(string $class, string $message)
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'api_key' => 'sk-test',
                        'model_catalog' => [
                            'models' => [
                                'my-custom-model' => [
                                    'class' => $class,
                                    'capabilities' => ['input-text'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testModelCatalogServiceCanBeCached()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'api_key' => 'sk-test',
                        'model_catalog' => [
                            'service' => 'my_model_catalog',
                            'cache' => true,
                        ],
                    ],
                ],
            ],
        ]);

        $modelCatalog = $container->findDefinition('ai.platform.openai')->getArgument(2);

        $this->assertInstanceOf(Definition::class, $modelCatalog);
        $this->assertSame(CachedModelCatalog::class, $modelCatalog->getClass());
        $this->assertSame('my_model_catalog', (string) $modelCatalog->getArgument(0));
        $this->assertSame('cache.app', (string) $modelCatalog->getArgument(1));
        $this->assertSame(3600, $modelCatalog->getArgument(2));
        $this->assertSame('ai.platform.openai.default', $modelCatalog->getArgument(3));
    }

    public function testModelCatalogCacheServiceAndTtlAreConfigurable()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'ollama' => [
                        'endpoint' => 'http://127.0.0.1:11434',
                        'model_catalog' => [
                            'cache' => [
                                'service' => 'cache.model_catalog',
                                'ttl' => 60,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $modelCatalog = $container->findDefinition('ai.platform.ollama')->getArgument(7);

        $this->assertSame(CachedModelCatalog::class, $modelCatalog->getClass());
        $this->assertSame([OllamaFactory::class, 'createModelCatalog'], $modelCatalog->getArgument(0)->getFactory());
        $this->assertSame(['http://127.0.0.1:11434', null, 'http_client'], \array_map(
            static fn (mixed $argument): mixed => $argument instanceof Reference ? (string) $argument : $argument,
            $modelCatalog->getArgument(0)->getArguments(),
        ));
        $this->assertSame('cache.model_catalog', (string) $modelCatalog->getArgument(1));
        $this->assertSame(60, $modelCatalog->getArgument(2));
        $this->assertSame('ai.platform.ollama.default', $modelCatalog->getArgument(3));
    }

    public function testModelCatalogApiIsOptIn()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openrouter' => ['api_key' => 'sk-test'],
                    'edenai' => [
                        'api_key' => 'test',
                        'model_catalog' => ['api' => true],
                    ],
                ],
            ],
        ]);

        $this->assertSame('ai.platform.model_catalog.openrouter', (string) $container->findDefinition('ai.platform.openrouter')->getArgument(2));
        $this->assertSame([EdenAiFactory::class, 'createModelCatalog'], $container->findDefinition('ai.platform.edenai')->getArgument(2)->getFactory());
    }

    public function testGeminiModelCatalogCanUseTheApi()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'gemini' => [
                        'bundled' => ['api_key' => 'test'],
                        'remote' => ['api_key' => 'test', 'model_catalog' => ['api' => true]],
                    ],
                ],
            ],
        ]);

        $this->assertSame('ai.platform.model_catalog.gemini', (string) $container->findDefinition('ai.platform.gemini.bundled')->getArgument(2));

        $modelCatalog = $container->findDefinition('ai.platform.gemini.remote')->getArgument(2);

        $this->assertSame([GeminiFactory::class, 'createModelCatalog'], $modelCatalog->getFactory());
        $this->assertSame(['test', 'http_client'], \array_map(
            static fn (mixed $argument): mixed => $argument instanceof Reference ? (string) $argument : $argument,
            $modelCatalog->getArguments(),
        ));
    }

    public function testModelCatalogOfAmazeeAiIsApiBased()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'amazeeai' => [
                        'base_url' => 'https://llm.us104.amazee.ai',
                        'api_key' => 'test',
                    ],
                ],
            ],
        ]);

        $modelCatalog = $container->findDefinition('ai.platform.amazeeai')->getArgument(3);

        $this->assertSame([AmazeeAiFactory::class, 'createModelCatalog'], $modelCatalog->getFactory());
        $this->assertSame(['https://llm.us104.amazee.ai', 'test', 'http_client'], \array_map(
            static fn (mixed $argument): mixed => $argument instanceof Reference ? (string) $argument : $argument,
            $modelCatalog->getArguments(),
        ));
    }

    /**
     * @param array<string, mixed> $platform
     */
    #[DataProvider('provideInvalidModelCatalogConfigurations')]
    public function testModelCatalogRejectsInvalidConfiguration(array $platform, string $message)
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->buildContainer(['ai' => ['platform' => $platform]]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideInvalidModelCatalogConfigurations(): iterable
    {
        yield 'cache on the bundled list' => [
            ['openai' => ['api_key' => 'sk-test', 'model_catalog' => ['cache' => true]]],
            'Caching the model catalog requires a custom "service", the bundled list needs no cache.',
        ];
        yield 'cache on the bundled list of a bridge with an API catalog' => [
            ['openrouter' => ['api_key' => 'sk-test', 'model_catalog' => ['cache' => true]]],
            'Caching the model catalog requires a custom "service" or "api: true", the bundled list needs no cache.',
        ];
        yield 'cache on the catalog of a bridge accepting any model' => [
            ['generic' => ['main' => ['base_url' => 'http://localhost', 'model_catalog' => ['cache' => true]]]],
            'Caching the model catalog requires a custom "service", the bundled list needs no cache.',
        ];
        yield 'service combined with api' => [
            ['edenai' => ['api_key' => 'test', 'model_catalog' => ['service' => 'my_model_catalog', 'api' => true]]],
            'The "service" and "api" options of the model catalog cannot be combined.',
        ];
        yield 'api on a bridge without API catalog' => [
            ['openai' => ['api_key' => 'sk-test', 'model_catalog' => ['api' => true]]],
            'Unrecognized option "api" under "ai.platform.openai.default.model_catalog"',
        ];
    }

    public function testVenicePlatformCanBeConfigured()
    {
        // Default configuration
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'venice' => [
                        'api_key' => 'foo',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.venice'));

        $definition = $container->findDefinition('ai.platform.venice');
        $this->assertSame([VeniceFactory::class, 'createPlatform'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(8, $definition->getArguments());
        $this->assertSame([VeniceFactory::class, 'createModelCatalog'], $definition->getArgument(7)->getFactory());
        $this->assertSame('foo', $definition->getArgument(0));
        $this->assertSame('https://api.venice.ai/api/v1/', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('ai.platform.contract.venice', (string) $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(4));

        $this->assertSame([
            ['interface' => PlatformInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.platform'));

        $this->assertTrue($container->hasAlias(PlatformInterface::class));
        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $venice'));

        // Custom endpoint
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'venice' => [
                        'api_key' => 'foo',
                        'endpoint' => 'https://api.venice.ai/api/v2/',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.venice'));

        $definition = $container->findDefinition('ai.platform.venice');
        $this->assertSame([VeniceFactory::class, 'createPlatform'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(8, $definition->getArguments());
        $this->assertSame('foo', $definition->getArgument(0));
        $this->assertSame('https://api.venice.ai/api/v2/', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('http_client', (string) $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('ai.platform.contract.venice', (string) $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(4));

        $this->assertSame([
            ['interface' => PlatformInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.platform'));

        $this->assertTrue($container->hasAlias(PlatformInterface::class));
        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $venice'));

        // Custom HttpClient
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'venice' => [
                        'api_key' => 'foo',
                        'http_client' => 'foo',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.venice'));

        $definition = $container->findDefinition('ai.platform.venice');
        $this->assertSame([VeniceFactory::class, 'createPlatform'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(8, $definition->getArguments());
        $this->assertSame('foo', $definition->getArgument(0));
        $this->assertSame('https://api.venice.ai/api/v1/', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('foo', (string) $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('ai.platform.contract.venice', (string) $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(4));

        $this->assertSame([
            ['interface' => PlatformInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.platform'));

        $this->assertTrue($container->hasAlias(PlatformInterface::class));
        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $venice'));

        // Scoped HttpClient
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'venice' => [
                        'api_key' => 'foo',
                        'http_client' => 'scoped_http_client',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.venice'));

        $definition = $container->findDefinition('ai.platform.venice');
        $this->assertSame([VeniceFactory::class, 'createPlatform'], $definition->getFactory());
        $this->assertTrue($definition->isLazy());

        $this->assertCount(8, $definition->getArguments());
        $this->assertSame('foo', $definition->getArgument(0));
        $this->assertSame('https://api.venice.ai/api/v1/', $definition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(2));
        $this->assertSame('scoped_http_client', (string) $definition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(3));
        $this->assertSame('ai.platform.contract.venice', (string) $definition->getArgument(3));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(4));
        $this->assertSame('event_dispatcher', (string) $definition->getArgument(4));

        $this->assertSame([
            ['interface' => PlatformInterface::class],
        ], $definition->getTag('proxy'));
        $this->assertTrue($definition->hasTag('ai.platform'));

        $this->assertTrue($container->hasAlias(PlatformInterface::class));
        $this->assertTrue($container->hasAlias(PlatformInterface::class.' $venice'));
    }

    #[TestDox('VertexAI platform uses custom http_client when configured')]
    public function testVertexAiPlatformUsesCustomHttpClient()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'vertexai' => [
                        'location' => 'us-central1',
                        'project_id' => 'my-project',
                        'http_client' => 'my_custom_http_client',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.vertexai'));

        $definition = $container->findDefinition('ai.platform.vertexai');
        $arguments = $definition->getArguments();

        $this->assertSame('us-central1', $arguments[0]);
        $this->assertSame('my-project', $arguments[1]);

        // Argument 2 is the http client definition which uses the configured http_client service
        $httpClientDefinition = $arguments[3];
        $this->assertInstanceOf(Definition::class, $httpClientDefinition);

        $factory = $httpClientDefinition->getFactory();
        $this->assertIsArray($factory);
        $this->assertInstanceOf(Reference::class, $factory[0]);
        $this->assertSame('my_custom_http_client', (string) $factory[0]);
        $this->assertSame('withOptions', $factory[1]);
    }

    #[TestDox('VertexAI platform uses global endpoint with api_key only')]
    public function testVertexAiPlatformUsesGlobalEndpoint()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'vertexai' => [
                        'api_key' => 'my-vertex-api-key',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.vertexai'));

        $definition = $container->findDefinition('ai.platform.vertexai');
        $arguments = $definition->getArguments();

        $this->assertNull($arguments[0]);
        $this->assertNull($arguments[1]);
        $this->assertSame('my-vertex-api-key', $arguments[2]);

        // For global endpoint, http client should be a plain Reference, not a bearer-token-wrapping Definition
        $this->assertInstanceOf(Reference::class, $arguments[3]);
    }

    public function testTemplateRendererServicesAreRegistered()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'anthropic' => [
                        'api_key' => 'test_key',
                    ],
                ],
            ],
        ]);

        // Verify string template renderer is registered
        $this->assertTrue($container->hasDefinition('ai.platform.template_renderer.string'));
        $stringRendererDefinition = $container->getDefinition('ai.platform.template_renderer.string');
        $this->assertSame(StringTemplateRenderer::class, $stringRendererDefinition->getClass());
        $this->assertTrue($stringRendererDefinition->hasTag('ai.platform.template_renderer'));

        // Verify expression template renderer is registered
        $this->assertTrue($container->hasDefinition('ai.platform.template_renderer.expression'));
        $expressionRendererDefinition = $container->getDefinition('ai.platform.template_renderer.expression');
        $this->assertSame(ExpressionLanguageTemplateRenderer::class, $expressionRendererDefinition->getClass());
        $this->assertTrue($expressionRendererDefinition->hasTag('ai.platform.template_renderer'));

        // Verify template renderer registry is registered
        $this->assertTrue($container->hasDefinition('ai.platform.template_renderer_registry'));
        $registryDefinition = $container->getDefinition('ai.platform.template_renderer_registry');
        $this->assertSame(TemplateRendererRegistry::class, $registryDefinition->getClass());

        // Verify template renderer listener is registered as event subscriber
        $this->assertTrue($container->hasDefinition('ai.platform.template_renderer_listener'));
        $listenerDefinition = $container->getDefinition('ai.platform.template_renderer_listener');
        $this->assertSame(TemplateRendererListener::class, $listenerDefinition->getClass());
        $this->assertTrue($listenerDefinition->hasTag('kernel.event_subscriber'));

        // Verify string to message bag listener is registered for the invocation event
        $this->assertTrue($container->hasDefinition('ai.platform.string_to_message_bag_listener'));
        $stringToMessageBagDefinition = $container->getDefinition('ai.platform.string_to_message_bag_listener');
        $this->assertSame(StringToMessageBagListener::class, $stringToMessageBagDefinition->getClass());
        $this->assertTrue($stringToMessageBagDefinition->hasTag('kernel.event_listener'));
        $this->assertSame(
            [['event' => InvocationEvent::class]],
            $stringToMessageBagDefinition->getTag('kernel.event_listener'),
        );
    }

    public function testTraceablePlatformServiceNamingIncludesPlatformType()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'azure' => [
                        'eu' => [
                            'api_key' => 'azure_key',
                            'base_url' => 'myazure.openai.azure.com/',
                            'deployment' => 'gpt-35-turbo',
                            'api_version' => '2024-02-15-preview',
                        ],
                        'us' => [
                            'api_key' => 'azure_key_us',
                            'base_url' => 'myazure-us.openai.azure.com/',
                            'deployment' => 'gpt-4',
                            'api_version' => '2024-02-15-preview',
                        ],
                    ],
                    'anthropic' => [
                        'api_key' => 'anthropic_key',
                    ],
                ],
            ],
        ]);

        // Verify that traceable platforms include the full platform type to avoid naming collisions
        // For multi-instance platforms like azure, the service name should be ai.traceable_platform.azure.{instance}
        $this->assertTrue($container->hasDefinition('ai.traceable_platform.azure.eu'));
        $this->assertTrue($container->hasDefinition('ai.traceable_platform.azure.us'));

        // The default instance of anthropic is named ai.traceable_platform.anthropic.default
        $this->assertTrue($container->hasDefinition('ai.traceable_platform.anthropic.default'));

        // Verify the old naming pattern (just the suffix) is NOT used - this would have caused collisions
        $this->assertFalse($container->hasDefinition('ai.traceable_platform.eu'));
        $this->assertFalse($container->hasDefinition('ai.traceable_platform.us'));
    }

    public function testDecoratorPriority()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'anthropic' => [
                        'api_key' => 'test_key',
                    ],
                ],
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4',
                        'tools' => true,
                        'fault_tolerant_toolbox' => true,
                    ],
                ],
                'message_store' => [
                    'memory' => [
                        'main' => [],
                    ],
                ],
            ],
        ]);

        $decorators = [
            'ai.traceable_platform.anthropic.default',
            'ai.traceable_toolbox.my_agent',
            'ai.fault_tolerant_toolbox.my_agent',
            'ai.traceable_message_store.memory.main',
        ];

        foreach ($decorators as $decorator) {
            $this->assertTrue($container->hasDefinition($decorator), "Container should have definition for decorator: $decorator");
            $definition = $container->getDefinition($decorator);
            $this->assertNotNull($definition->getDecoratedService(), "Definition for $decorator should be decorated");
            $this->assertSame(-1024, $definition->getDecoratedService()[2], "Decorator $decorator should have priority -1024");
        }
    }

    public function testOvhPlatformConfiguration()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'ovh' => [
                        'api_key' => 'ovh-test-key',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->has('ai.platform.ovh'));

        $definition = $container->findDefinition('ai.platform.ovh');
        $arguments = $definition->getArguments();

        $this->assertCount(6, $arguments);
        $this->assertSame('ovh-test-key', $arguments[0]);
        $this->assertInstanceOf(Reference::class, $arguments[1]);
        $this->assertSame('http_client', (string) $arguments[1]);
        $this->assertInstanceOf(Reference::class, $arguments[2]);
        $this->assertSame('ai.platform.model_catalog.ovh', (string) $arguments[2]);
        $this->assertNull($definition->getArgument(3));
    }

    #[TestWith(['ovh'])]
    #[TestWith(['scaleway'])]
    public function testPlatformWithCustomHttpClient(string $platform)
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    $platform => [
                        'api_key' => 'test-key',
                        'http_client' => 'my.scoped_http_client',
                    ],
                ],
            ],
        ]);

        $definition = $container->findDefinition('ai.platform.'.$platform);

        $this->assertInstanceOf(Reference::class, $definition->getArgument(1));
        $this->assertSame('my.scoped_http_client', (string) $definition->getArgument(1));
    }

    public function testGenericPlatformConfiguration()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'generic' => [
                        'my_generic' => [
                            'base_url' => 'https://api.example.com',
                            'api_key' => 'generic-test-key',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.platform.generic.my_generic'));

        $definition = $container->getDefinition('ai.platform.generic.my_generic');
        $arguments = $definition->getArguments();

        $this->assertSame('https://api.example.com', $arguments[0]);
        $this->assertSame('generic-test-key', $arguments[1]);
        $this->assertInstanceOf(Reference::class, $arguments[2]);
        $this->assertSame('http_client', (string) $arguments[2]);
        $this->assertInstanceOf(Reference::class, $arguments[3]);
        $this->assertSame('ai.platform.model_catalog.generic', (string) $arguments[3]);
        $this->assertNull($arguments[4], 'Contract should be null');
        $this->assertInstanceOf(Reference::class, $arguments[5]);
        $this->assertSame('event_dispatcher', (string) $arguments[5]);
        $this->assertTrue($arguments[6]);
        $this->assertTrue($arguments[7]);
        $this->assertSame('/chat/completions', $arguments[8]);
        $this->assertSame('/embeddings', $arguments[9]);
    }

    public function testGenericPlatformCanBeInstantiated()
    {
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'generic' => [
                        'my_generic' => [
                            'base_url' => 'https://api.example.com',
                            'api_key' => 'generic-test-key',
                        ],
                    ],
                ],
            ],
        ]);

        $container->set('event_dispatcher', $this->createMock(EventDispatcherInterface::class));

        $platform = $container->get('ai.platform.generic.my_generic');
        $this->assertInstanceOf(PlatformInterface::class, $platform);
    }

    public function testSpeechAgentCanBeUsed()
    {
        // Not enabled
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'api_key' => 'sk-test',
                    ],
                ],
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4o',
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.speech_agent.my_agent'));
        $this->assertFalse($container->hasDefinition('ai.agent.my_agent.speech_configuration'));

        // Disabled without configuration
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'api_key' => 'sk-test',
                    ],
                ],
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4o',
                        'speech' => false,
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.speech_agent.my_agent'));
        $this->assertFalse($container->hasDefinition('ai.agent.my_agent.speech_configuration'));

        // Disabled with configuration
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'api_key' => 'sk-test',
                    ],
                    'elevenlabs' => [
                        'api_key' => 'test-key',
                    ],
                ],
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4o',
                        'speech' => [
                            'enabled' => false,
                            'text_to_speech_platform' => 'ai.platform.elevenlabs',
                            'tts_model' => 'eleven_multilingual_v2',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertFalse($container->hasDefinition('ai.speech_agent.my_agent'));
        $this->assertFalse($container->hasDefinition('ai.agent.my_agent.speech_configuration'));

        // Enabled with TTS
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'api_key' => 'sk-test',
                    ],
                    'elevenlabs' => [
                        'api_key' => 'test-key',
                    ],
                ],
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4o',
                        'speech' => [
                            'text_to_speech_platform' => 'ai.platform.elevenlabs',
                            'tts_model' => 'eleven_multilingual_v2',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.speech_agent.my_agent'));
        $this->assertTrue($container->hasDefinition('ai.agent.my_agent.speech_configuration'));

        $agentDefinition = $container->getDefinition('ai.speech_agent.my_agent');
        $this->assertInstanceOf(Reference::class, $agentDefinition->getArgument(0));
        $this->assertSame('.inner', (string) $agentDefinition->getArgument(0));
        $this->assertInstanceOf(Reference::class, $agentDefinition->getArgument(1));
        $this->assertSame('ai.agent.my_agent.speech_configuration', (string) $agentDefinition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $agentDefinition->getArgument(3));
        $this->assertSame('ai.platform.elevenlabs', (string) $agentDefinition->getArgument(3));
        $this->assertSame(['ai.agent.my_agent', null, -1024], $agentDefinition->getDecoratedService());

        $speechConfigDefinition = $container->getDefinition('ai.agent.my_agent.speech_configuration');
        $this->assertSame('eleven_multilingual_v2', $speechConfigDefinition->getArgument(0));
        $this->assertNull($speechConfigDefinition->getArgument(2));

        // Enabled with STT
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'api_key' => 'sk-test',
                    ],
                    'elevenlabs' => [
                        'api_key' => 'test-key',
                    ],
                ],
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4o',
                        'speech' => [
                            'speech_to_text_platform' => 'ai.platform.elevenlabs',
                            'stt_model' => 'scribe_v1',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.speech_agent.my_agent'));
        $this->assertTrue($container->hasDefinition('ai.agent.my_agent.speech_configuration'));

        $agentDefinition = $container->getDefinition('ai.speech_agent.my_agent');
        $this->assertInstanceOf(Reference::class, $agentDefinition->getArgument(0));
        $this->assertSame('.inner', (string) $agentDefinition->getArgument(0));
        $this->assertInstanceOf(Reference::class, $agentDefinition->getArgument(1));
        $this->assertSame('ai.agent.my_agent.speech_configuration', (string) $agentDefinition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $agentDefinition->getArgument(2));
        $this->assertSame('ai.platform.elevenlabs', (string) $agentDefinition->getArgument(2));
        $this->assertNull($agentDefinition->getArgument(3));
        $this->assertSame(['ai.agent.my_agent', null, -1024], $agentDefinition->getDecoratedService());

        $speechConfigDefinition = $container->getDefinition('ai.agent.my_agent.speech_configuration');
        $this->assertNull($speechConfigDefinition->getArgument(0));
        $this->assertSame('scribe_v1', $speechConfigDefinition->getArgument(2));

        // Enabled with TTS along with the model for STT but without the STT platform
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'api_key' => 'sk-test',
                    ],
                    'elevenlabs' => [
                        'api_key' => 'test-key',
                    ],
                ],
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4o',
                        'speech' => [
                            'text_to_speech_platform' => 'ai.platform.elevenlabs',
                            'tts_model' => 'eleven_multilingual_v2',
                            'stt_model' => 'scribe_v1',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.speech_agent.my_agent'));
        $this->assertTrue($container->hasDefinition('ai.agent.my_agent.speech_configuration'));

        $speechAgentDefinition = $container->getDefinition('ai.speech_agent.my_agent');
        $this->assertInstanceOf(Reference::class, $speechAgentDefinition->getArgument(0));
        $this->assertSame('.inner', (string) $speechAgentDefinition->getArgument(0));
        $this->assertInstanceOf(Reference::class, $agentDefinition->getArgument(1));
        $this->assertSame('ai.agent.my_agent.speech_configuration', (string) $agentDefinition->getArgument(1));
        $this->assertNull($speechAgentDefinition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $speechAgentDefinition->getArgument(3));
        $this->assertSame('ai.platform.elevenlabs', (string) $speechAgentDefinition->getArgument(3));
        $this->assertSame(['ai.agent.my_agent', null, -1024], $speechAgentDefinition->getDecoratedService());

        $speechConfigDefinition = $container->getDefinition('ai.agent.my_agent.speech_configuration');
        $this->assertSame(SpeechConfiguration::class, $speechConfigDefinition->getClass());
        $this->assertSame('eleven_multilingual_v2', $speechConfigDefinition->getArgument(0));
        $this->assertSame('scribe_v1', $speechConfigDefinition->getArgument(2));

        // Enabled with STT along with the model for TTS but without the TSS platform
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'api_key' => 'sk-test',
                    ],
                    'elevenlabs' => [
                        'api_key' => 'test-key',
                    ],
                ],
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4o',
                        'speech' => [
                            'speech_to_text_platform' => 'ai.platform.elevenlabs',
                            'stt_model' => 'eleven_multilingual_v2',
                            'tts_model' => 'scribe_v1',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.speech_agent.my_agent'));
        $this->assertTrue($container->hasDefinition('ai.agent.my_agent.speech_configuration'));

        $speechAgentDefinition = $container->getDefinition('ai.speech_agent.my_agent');
        $this->assertInstanceOf(Reference::class, $speechAgentDefinition->getArgument(0));
        $this->assertSame('.inner', (string) $speechAgentDefinition->getArgument(0));
        $this->assertInstanceOf(Reference::class, $agentDefinition->getArgument(1));
        $this->assertSame('ai.agent.my_agent.speech_configuration', (string) $agentDefinition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $speechAgentDefinition->getArgument(2));
        $this->assertSame('ai.platform.elevenlabs', (string) $speechAgentDefinition->getArgument(2));
        $this->assertNull($speechAgentDefinition->getArgument(3));
        $this->assertSame(['ai.agent.my_agent', null, -1024], $speechAgentDefinition->getDecoratedService());

        $speechConfigDefinition = $container->getDefinition('ai.agent.my_agent.speech_configuration');
        $this->assertSame(SpeechConfiguration::class, $speechConfigDefinition->getClass());
        $this->assertSame('eleven_multilingual_v2', $speechConfigDefinition->getArgument(2));
        $this->assertSame('scribe_v1', $speechConfigDefinition->getArgument(0));

        // Enabled with options for both TTS and STT
        $container = $this->buildContainer([
            'ai' => [
                'platform' => [
                    'openai' => [
                        'api_key' => 'sk-test',
                    ],
                    'cartesia' => [
                        'api_key' => 'test-key',
                        'version' => '2025-04-16',
                    ],
                ],
                'agent' => [
                    'my_agent' => [
                        'model' => 'gpt-4o',
                        'speech' => [
                            'speech_to_text_platform' => 'ai.platform.cartesia',
                            'stt_model' => 'whisper',
                            'stt_options' => ['language' => 'fr'],
                            'text_to_speech_platform' => 'ai.platform.openai',
                            'tts_model' => 'sonic',
                            'tts_options' => ['voice_id' => 'abc123'],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($container->hasDefinition('ai.speech_agent.my_agent'));
        $this->assertTrue($container->hasDefinition('ai.agent.my_agent.speech_configuration'));

        $speechAgentDefinition = $container->getDefinition('ai.speech_agent.my_agent');
        $this->assertInstanceOf(Reference::class, $speechAgentDefinition->getArgument(0));
        $this->assertSame('.inner', (string) $speechAgentDefinition->getArgument(0));
        $this->assertInstanceOf(Reference::class, $agentDefinition->getArgument(1));
        $this->assertSame('ai.agent.my_agent.speech_configuration', (string) $agentDefinition->getArgument(1));
        $this->assertInstanceOf(Reference::class, $speechAgentDefinition->getArgument(2));
        $this->assertSame('ai.platform.cartesia', (string) $speechAgentDefinition->getArgument(2));
        $this->assertInstanceOf(Reference::class, $speechAgentDefinition->getArgument(3));
        $this->assertSame('ai.platform.openai', (string) $speechAgentDefinition->getArgument(3));
        $this->assertSame(['ai.agent.my_agent', null, -1024], $speechAgentDefinition->getDecoratedService());

        $speechConfigDefinition = $container->getDefinition('ai.agent.my_agent.speech_configuration');
        $this->assertSame(SpeechConfiguration::class, $speechConfigDefinition->getClass());
        $this->assertSame('sonic', $speechConfigDefinition->getArgument(0));
        $this->assertSame(['voice_id' => 'abc123'], $speechConfigDefinition->getArgument(1));
        $this->assertSame('whisper', $speechConfigDefinition->getArgument(2));
        $this->assertSame(['language' => 'fr'], $speechConfigDefinition->getArgument(3));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function assertModelOptionsPlatform(mixed $platform, string $innerPlatform, string $model, array $options): void
    {
        $this->assertInstanceOf(Definition::class, $platform);
        $this->assertSame(ModelOptionsPlatform::class, $platform->getClass());
        $this->assertSame($innerPlatform, (string) $platform->getArgument(0));
        $this->assertSame($model, $platform->getArgument(1));
        $this->assertSame($options, $platform->getArgument(2));
    }

    /**
     * Instantiates the provider from the definition's arguments to ensure the wiring
     * survives contact with the constructor, and asserts the fact ends up in the memory.
     */
    private function assertStaticMemoryProviderLoadsFact(ContainerBuilder $container, string $serviceId, string $fact): void
    {
        $definition = $container->getDefinition($serviceId);
        $this->assertSame(StaticMemoryProvider::class, $definition->getClass());

        $provider = new StaticMemoryProvider(...$definition->getArguments());
        $memories = $provider->load(new Input('gpt-4', new MessageBag()));

        $this->assertCount(1, $memories);
        $this->assertStringContainsString($fact, $memories[0]->getContent());
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function buildContainer(array $configuration): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);
        $container->setParameter('kernel.environment', 'dev');
        $container->setParameter('kernel.build_dir', 'public');
        $container->setDefinition(ClockInterface::class, new Definition(MonotonicClock::class));
        $container->setDefinition('async_aws.client.bedrock_us', new Definition(BedrockRuntimeClient::class));
        $container->setDefinition(LoggerInterface::class, new Definition(NullLogger::class));
        $container->setDefinition('limiter.failover_platform', new Definition(RateLimiterFactory::class, [
            [
                'policy' => 'sliding_window',
                'id' => 'test',
                'interval' => '60 seconds',
                'limit' => 1,
            ],
            new Definition(InMemoryStorage::class),
        ]));
        $container->setDefinition('serializer', new Definition(Serializer::class));
        $container->setDefinition('http_client', new Definition(NativeHttpClient::class));

        $extension = (new AiBundle())->getContainerExtension();
        $extension->load($configuration, $container);

        (new DebugCompilerPass())->process($container);

        return $container;
    }

    /**
     * @return array<string, mixed>
     */
    private function getFullConfig(): array
    {
        return [
            'ai' => [
                'platform' => [
                    'amazeeai' => [
                        'api_key' => 'amazeeai_key_full',
                        'base_url' => 'https://amazeeai.example.com',
                    ],
                    'anthropic' => [
                        'api_key' => 'anthropic_key_full',
                    ],
                    'albert' => [
                        'api_key' => 'albert-test-key',
                        'base_url' => 'https://albert.api.etalab.gouv.fr',
                    ],
                    'azure' => [
                        'my_azure_instance' => [
                            'api_key' => 'azure_key_full',
                            'base_url' => 'myazure.openai.azure.com/',
                            'deployment' => 'gpt-35-turbo',
                            'api_version' => '2024-02-15-preview',
                        ],
                        'another_azure_instance' => [
                            'api_key' => 'azure_key_2',
                            'base_url' => 'myazure2.openai.azure.com/',
                            'deployment' => 'gpt-4',
                            'api_version' => '2024-02-15-preview',
                        ],
                    ],
                    'bedrock' => [
                        'default' => [],
                        'us' => [
                            'bedrock_runtime_client' => 'async_aws.client.bedrock_us',
                        ],
                    ],
                    'cache' => [
                        'azure' => [
                            'platform' => 'ai.platform.azure.my_azure_instance',
                        ],
                        'azure_with_custom_cache' => [
                            'platform' => 'ai.platform.azure.my_azure_instance',
                            'service' => 'cache.foo',
                        ],
                        'azure_with_custom_cache_key' => [
                            'platform' => 'ai.platform.azure.my_azure_instance',
                            'cache_key' => 'foo',
                        ],
                        'azure_with_custom_ttl' => [
                            'platform' => 'ai.platform.azure.my_azure_instance',
                            'ttl' => 10,
                        ],
                    ],
                    'cartesia' => [
                        'api_key' => 'cartesia_key_full',
                        'version' => '2025-04-16',
                        'http_client' => 'http_client',
                    ],
                    'decart' => [
                        'api_key' => 'foo',
                    ],
                    'elevenlabs' => [
                        'endpoint' => 'https://api.elevenlabs.io/v1',
                        'api_key' => 'elevenlabs_key_full',
                    ],
                    'failover' => [
                        'main' => [
                            'platforms' => [
                                'ai.platform.ollama',
                                'ai.platform.openai',
                            ],
                            'rate_limiter' => 'limiter.failover_platform',
                        ],
                    ],
                    'gemini' => [
                        'api_key' => 'gemini_key_full',
                    ],
                    'huggingface' => [
                        'api_key' => 'huggingface_key_full',
                    ],
                    'openai' => [
                        'api_key' => 'sk-openai_key_full',
                    ],
                    'mistral' => [
                        'api_key' => 'mistral_key_full',
                    ],
                    'openrouter' => [
                        'api_key' => 'sk-openrouter_key_full',
                    ],
                    'edenai' => [
                        'api_key' => 'edenai_key_full',
                    ],
                    'lmstudio' => [
                        'host_url' => 'http://127.0.0.1:1234',
                    ],
                    'ollama' => [
                        'endpoint' => 'http://127.0.0.1:11434',
                    ],
                    'ovh' => [
                        'api_key' => 'ovh_key_full',
                    ],
                    'cerebras' => [
                        'api_key' => 'csk-cerebras_key_full',
                    ],
                    'cohere' => [
                        'api_key' => 'cohere_key_full',
                    ],
                    'scaleway' => [
                        'api_key' => 'scaleway_key_full',
                    ],
                    'together' => [
                        'api_key' => 'together_key_full',
                    ],
                    'typesafe' => [
                        'api_key' => 'typesafe_key_full',
                    ],
                    'voyage' => [
                        'api_key' => 'voyage_key_full',
                    ],
                    'venice' => [
                        'api_key' => 'venice_api_key',
                    ],
                    'vertexai' => [
                        'location' => 'global',
                        'project_id' => '123',
                        'api_key' => 'vertex_key_full',
                    ],
                    'dockermodelrunner' => [
                        'host_url' => 'http://127.0.0.1:12434',
                    ],
                    'transformersphp' => [],
                ],
                'agent' => [
                    'my_chat_agent' => [
                        'platform' => 'openai_platform_service_id',
                        'model' => [
                            'name' => 'gpt-3.5-turbo',
                            'options' => [
                                'temperature' => 0.7,
                                'max_tokens' => 150,
                                'nested' => ['options' => ['work' => 'too']],
                            ],
                        ],
                        'prompt' => [
                            'text' => 'You are a helpful assistant.',
                            'include_tools' => true,
                        ],
                        'tools' => [
                            'enabled' => true,
                            'services' => [
                                ['service' => 'my_tool_service_id', 'name' => 'myTool', 'description' => 'A test tool'],
                                'another_tool_service_id', // String format
                            ],
                        ],
                        'fault_tolerant_toolbox' => false,
                    ],
                    'another_agent' => [
                        'model' => 'claude-3-opus-20240229',
                        'prompt' => 'Be concise.',
                    ],
                    'vocal_agent' => [
                        'model' => 'gpt-4o',
                        'speech' => [
                            'speech_to_text_platform' => 'ai.platform.elevenlabs',
                            'text_to_speech_platform' => 'ai.platform.elevenlabs',
                            'tts_model' => 'eleven_multilingual_v2',
                            'stt_model' => 'scribe_v1',
                        ],
                    ],
                ],
                'store' => [
                    'azuresearch' => [
                        'my_azuresearch_store' => [
                            'endpoint' => 'https://mysearch.search.windows.net',
                            'api_key' => 'azure_search_key',
                            'index_name' => 'my-documents',
                            'api_version' => '2023-11-01',
                            'vector_field' => 'contentVector',
                        ],
                        'my_azuresearch_store_with_scoped_http_client' => [
                            'http_client' => 'scoped_http_client',
                        ],
                    ],
                    'cache' => [
                        'my_cache_store' => [
                            'service' => 'cache.system',
                        ],
                        'my_cache_store_with_custom_key' => [
                            'service' => 'cache.system',
                            'cache_key' => 'bar',
                        ],
                        'my_cache_store_with_custom_strategy' => [
                            'service' => 'cache.system',
                            'strategy' => 'chebyshev',
                        ],
                        'my_cache_store_with_custom_strategy_and_custom_key' => [
                            'service' => 'cache.system',
                            'cache_key' => 'bar',
                            'strategy' => 'chebyshev',
                        ],
                    ],
                    'chromadb' => [
                        'my_chromadb_store' => [
                            'collection' => 'my_collection',
                        ],
                        'my_chromadb_store_with_custom_client' => [
                            'client' => 'bar',
                            'collection' => 'foo',
                        ],
                    ],
                    'clickhouse' => [
                        'my_clickhouse_store' => [
                            'dsn' => 'http://foo:bar@1.2.3.4:9999',
                            'database' => 'my_db',
                            'table' => 'my_table',
                        ],
                        'my_clickhouse_store_with_custom_dsn' => [
                            'dsn' => 'http://foo:bar@1.2.3.4:9999',
                            'database' => 'my_db',
                            'table' => 'my_table',
                        ],
                    ],
                    'elasticsearch' => [
                        'my_elasticsearch_store' => [
                            'endpoint' => 'http://127.0.0.1:9200',
                            'index_name' => 'my_index',
                        ],
                    ],
                    'cloudflare' => [
                        'my_cloudflare_store' => [
                            'account_id' => 'foo',
                            'api_key' => 'bar',
                            'index_name' => 'random',
                            'dimensions' => 1536,
                            'metric' => 'cosine',
                            'endpoint' => 'https://api.cloudflare.com/client/v5/accounts',
                        ],
                        'my_cloudflare_store_with_dimensions' => [
                            'account_id' => 'foo',
                            'api_key' => 'bar',
                            'index_name' => 'random',
                            'dimensions' => 1536,
                        ],
                        'my_cloudflare_store_with_metric' => [
                            'account_id' => 'foo',
                            'api_key' => 'bar',
                            'index_name' => 'random',
                            'metric' => 'cosine',
                        ],
                        'my_cloudflare_store_with_endpoint' => [
                            'account_id' => 'foo',
                            'api_key' => 'bar',
                            'index_name' => 'random',
                            'endpoint' => 'https://api.cloudflare.com/client/v6/accounts',
                        ],
                    ],
                    'manticoresearch' => [
                        'my_manticoresearch_store' => [
                            'endpoint' => 'http://127.0.0.1:9306',
                            'table' => 'test',
                            'field' => 'foo_vector',
                            'type' => 'hnsw',
                            'metric' => 'cosine',
                            'dimensions' => 768,
                        ],
                        'my_manticoresearch_store_with_quantization' => [
                            'endpoint' => 'http://127.0.0.1:9306',
                            'table' => 'test',
                            'field' => 'foo_vector',
                            'type' => 'hnsw',
                            'metric' => 'cosine',
                            'dimensions' => 768,
                            'quantization' => '1bit',
                        ],
                    ],
                    'mariadb' => [
                        'my_mariadb_store' => [
                            'connection' => 'default',
                            'table_name' => 'vector_table',
                            'index_name' => 'vector_idx',
                            'vector_field_name' => 'vector',
                            'dimensions' => 1024,
                        ],
                    ],
                    'meilisearch' => [
                        'my_meilisearch_store' => [
                            'endpoint' => 'http://127.0.0.1:7700',
                            'api_key' => 'foo',
                            'index_name' => 'test',
                            'embedder' => 'default',
                            'vector_field' => '_vectors',
                            'dimensions' => 768,
                            'semantic_ratio' => 0.5,
                        ],
                    ],
                    'memory' => [
                        'my_memory_store' => [
                            'strategy' => 'cosine',
                        ],
                    ],
                    'milvus' => [
                        'my_milvus_store' => [
                            'endpoint' => 'http://127.0.0.1:19530',
                            'api_key' => 'foo',
                            'database' => 'test',
                            'collection' => 'default',
                            'vector_field' => '_vectors',
                            'dimensions' => 768,
                        ],
                        'my_milvus_store_with_custom_metric_type' => [
                            'endpoint' => 'http://127.0.0.1:19530',
                            'api_key' => 'foo',
                            'database' => 'test',
                            'collection' => 'default',
                            'vector_field' => '_vectors',
                            'dimensions' => 768,
                            'metric' => 'COSINE',
                        ],
                    ],
                    'mongodb' => [
                        'my_mongo_store' => [
                            'database' => 'my_db',
                            'collection' => 'my_collection',
                            'index_name' => 'vector_index',
                            'vector_field' => 'embedding',
                            'bulk_write' => true,
                            'index_fields' => [
                                ['path' => 'metadata.store_code', 'type' => 'filter'],
                            ],
                        ],
                    ],
                    'neo4j' => [
                        'my_neo4j_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'username' => 'test',
                            'password' => 'test',
                            'database' => 'foo',
                            'vector_index_name' => 'test',
                            'node_name' => 'foo',
                            'vector_field' => '_vectors',
                            'dimensions' => 768,
                            'metric' => 'cosine',
                            'quantization' => true,
                        ],
                    ],
                    'opensearch' => [
                        'my_opensearch_store' => [
                            'endpoint' => 'http://127.0.0.1:9200',
                        ],
                        'my_opensearch_store_with_custom_index' => [
                            'endpoint' => 'http://127.0.0.1:9200',
                            'index_name' => 'foo',
                        ],
                        'my_opensearch_store_with_custom_field' => [
                            'endpoint' => 'http://127.0.0.1:9200',
                            'vectors_field' => 'foo',
                        ],
                        'my_opensearch_store_with_custom_space_type' => [
                            'endpoint' => 'http://127.0.0.1:9200',
                            'metric' => 'l1',
                        ],
                        'my_opensearch_store_with_custom_http_client' => [
                            'endpoint' => 'http://127.0.0.1:9200',
                            'http_client' => 'foo',
                        ],
                    ],
                    'pinecone' => [
                        'my_pinecone_store' => [
                            'api_key' => 'pckey',
                            'index_name' => 'my_index',
                            'namespace' => 'my_namespace',
                            'filter' => ['category' => 'books'],
                            'limit' => 10,
                        ],
                        'my_pinecone_store_with_filter' => [
                            'api_key' => 'pckey',
                            'index_name' => 'my_index',
                            'namespace' => 'my_namespace',
                            'filter' => ['category' => 'books'],
                        ],
                        'my_pinecone_store_with_limit' => [
                            'api_key' => 'pckey',
                            'index_name' => 'my_index',
                            'namespace' => 'my_namespace',
                            'filter' => ['category' => 'books'],
                            'limit' => 10,
                        ],
                    ],
                    'postgres' => [
                        'my_postgres_store' => [
                            'dsn' => 'pgsql:host=127.0.0.1;port=5432;dbname=postgresql_db',
                            'username' => 'postgres',
                            'password' => 'pass',
                            'table_name' => 'my_table',
                            'vector_field' => 'my_embedding',
                            'dimensions' => 1536,
                            'vector_type' => 'vector',
                            'index_method' => 'hnsw',
                            'index_opclass' => 'vector_l2_ops',
                        ],
                    ],
                    'qdrant' => [
                        'my_qdrant_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'api_key' => 'test',
                            'collection_name' => 'foo',
                            'dimensions' => 768,
                            'metric' => 'Cosine',
                            'async' => false,
                        ],
                        'my_custom_dimensions_qdrant_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'api_key' => 'test',
                            'collection_name' => 'foo',
                            'dimensions' => 768,
                            'metric' => 'Cosine',
                        ],
                        'my_custom_distance_qdrant_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'api_key' => 'test',
                            'collection_name' => 'foo',
                            'dimensions' => 768,
                            'metric' => 'Cosine',
                        ],
                        'my_async_qdrant_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'api_key' => 'test',
                            'collection_name' => 'foo',
                            'dimensions' => 768,
                            'metric' => 'Cosine',
                            'async' => false,
                        ],
                    ],
                    's3vectors' => [
                        'my_s3vectors_store' => [
                            'vector_bucket_name' => 'my-bucket',
                        ],
                    ],
                    'redis' => [
                        'my_redis_store' => [
                            'connection_parameters' => [
                                'host' => '1.2.3.4',
                                'port' => 6379,
                            ],
                            'index_name' => 'my_vector_index',
                            'dimensions' => 1536,
                        ],
                        'my_redis_store_with_custom_client' => [
                            'client' => 'foo',
                            'index_name' => 'my_vector_index',
                        ],
                        'my_redis_store_with_custom_key_prefix' => [
                            'client' => 'foo',
                            'index_name' => 'my_vector_index',
                            'key_prefix' => 'foo:',
                        ],
                        'my_redis_store_with_custom_distance' => [
                            'client' => 'foo',
                            'index_name' => 'my_vector_index',
                            'metric' => RedisMetric::L2->value,
                        ],
                    ],
                    'supabase' => [
                        'my_supabase_store' => [
                            'url' => 'https://test.supabase.co',
                            'api_key' => 'supabase_test_key',
                            'table' => 'my_supabase_table',
                            'vector_field' => 'my_embedding',
                            'dimensions' => 1024,
                            'function_name' => 'my_match_function',
                        ],
                        'my_supabase_store_with_custom_http_client' => [
                            'http_client' => 'foo',
                            'url' => 'https://test.supabase.co',
                            'api_key' => 'supabase_test_key',
                            'table' => 'my_supabase_table',
                            'vector_field' => 'my_embedding',
                            'dimensions' => 1024,
                        ],
                        'my_supabase_store_with_custom_function' => [
                            'url' => 'https://test.supabase.co',
                            'api_key' => 'supabase_test_key',
                            'table' => 'my_supabase_table',
                            'vector_field' => 'my_embedding',
                            'dimensions' => 1024,
                            'function_name' => 'foo',
                        ],
                    ],
                    'surrealdb' => [
                        'my_surrealdb_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'username' => 'test',
                            'password' => 'test',
                            'namespace' => 'foo',
                            'database' => 'bar',
                            'table' => 'bar',
                            'vector_field' => '_vectors',
                            'metric' => 'cosine',
                            'dimensions' => 768,
                            'namespaced_user' => true,
                        ],
                    ],
                    'typesense' => [
                        'my_typesense_store' => [
                            'endpoint' => 'http://localhost:8108',
                            'api_key' => 'foo',
                            'collection' => 'my_collection',
                            'vector_field' => 'vector',
                            'dimensions' => 768,
                        ],
                    ],
                    'weaviate' => [
                        'my_weaviate_store' => [
                            'endpoint' => 'http://localhost:8080',
                            'api_key' => 'bar',
                            'collection' => 'my_weaviate_collection',
                        ],
                    ],
                    'vektor' => [
                        'my_vektor_store' => [],
                        'my_vektor_store_with_custom_path' => [
                            'storage_path' => 'foo',
                        ],
                        'my_vektor_store_with_custom_dimensions' => [
                            'dimensions' => 764,
                        ],
                    ],
                ],
                'message_store' => [
                    'cache' => [
                        'my_cache_message_store' => [
                            'service' => 'cache.system',
                        ],
                        'my_cache_message_store_with_custom_cache_key' => [
                            'service' => 'cache.system',
                            'key' => 'foo',
                        ],
                    ],
                    'cloudflare' => [
                        'my_cloudflare_message_store' => [
                            'account_id' => 'foo',
                            'api_key' => 'bar',
                            'namespace' => 'random',
                        ],
                        'my_cloudflare_message_store_with_new_endpoint' => [
                            'account_id' => 'foo',
                            'api_key' => 'bar',
                            'namespace' => 'random',
                            'endpoint_url' => 'https://api.cloudflare.com/client/v6/accounts',
                        ],
                    ],
                    'doctrine' => [
                        'dbal' => [
                            'default' => [
                                'connection' => 'default',
                                'table_name' => 'foo',
                            ],
                        ],
                    ],
                    'memory' => [
                        'my_memory_message_store' => [],
                    ],
                    'meilisearch' => [
                        'my_meilisearch_store' => [
                            'endpoint' => 'http://127.0.0.1:7700',
                            'api_key' => 'foo',
                            'index_name' => 'test',
                        ],
                    ],
                    'mongodb' => [
                        'my_mongo_db_message_store' => [
                            'collection' => 'foo',
                            'database' => 'bar',
                        ],
                        'my_mongo_db_message_store_with_custom_client' => [
                            'client' => 'custom',
                            'collection' => 'foo',
                            'database' => 'bar',
                        ],
                    ],
                    'pogocache' => [
                        'my_pogocache_message_store' => [
                            'endpoint' => 'http://127.0.0.1:9401',
                            'password' => 'foo',
                            'key' => 'bar',
                        ],
                    ],
                    'redis' => [
                        'my_redis_store' => [
                            'connection_parameters' => [
                                'host' => '1.2.3.4',
                                'port' => 6379,
                            ],
                            'index_name' => 'my_message_store',
                        ],
                    ],
                    'session' => [
                        'my_session_message_store' => [
                            'identifier' => 'session',
                        ],
                    ],
                    'surrealdb' => [
                        'my_surrealdb_message_store' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'username' => 'test',
                            'password' => 'test',
                            'namespace' => 'foo',
                            'database' => 'bar',
                            'namespaced_user' => true,
                        ],
                        'my_surrealdb_message_store_with_custom_table' => [
                            'endpoint' => 'http://127.0.0.1:8000',
                            'username' => 'test',
                            'password' => 'test',
                            'namespace' => 'foo',
                            'database' => 'bar',
                            'table' => 'bar',
                            'namespaced_user' => true,
                        ],
                    ],
                ],
                'vectorizer' => [
                    'test_vectorizer' => [
                        'platform' => 'mistral_platform_service_id',
                        'model' => [
                            'name' => 'mistral-embed',
                            'options' => ['dimension' => 768],
                        ],
                    ],
                ],
                'indexer' => [
                    'my_text_indexer' => [
                        'loader' => InMemoryLoader::class,
                        'vectorizer' => 'ai.vectorizer.test_vectorizer',
                        'store' => 'my_azuresearch_store_service_id',
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array{Definition, Reference|Definition}
     */
    private function getCompositeModelCatalogs(mixed $modelCatalog): array
    {
        $this->assertInstanceOf(Definition::class, $modelCatalog);
        $this->assertSame(CompositeModelCatalog::class, $modelCatalog->getClass());

        $catalogs = $modelCatalog->getArgument(0);
        $this->assertCount(2, $catalogs);

        return $catalogs;
    }
}
