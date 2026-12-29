<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Definition\Configurator;

use Symfony\AI\AiBundle\Exception\InvalidArgumentException;
use Symfony\AI\Platform\ModelOptionsParser;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Store\Document\VectorizerInterface;
use Symfony\AI\Store\StoreInterface;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\ExprBuilder;
use Symfony\Component\Config\Definition\Dumper\JsonSchemaDumper;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Translation\TranslatorInterface;

return static function (DefinitionConfigurator $configurator): void {
    $import = fn (string $resource): ArrayNodeDefinition => require __DIR__.'/'.$resource.'.php';
    $importPlatform = static function (string $resource) use ($import): ArrayNodeDefinition {
        $node = $import($resource)->getNode(true);
        \assert($node instanceof PrototypedArrayNode && $node->getPrototype() instanceof ArrayNode);
        $options = $node->getPrototype()->getChildren();

        // Single unnamed instance, kept as "default" for backward compatibility
        return $import($resource)
            ->beforeNormalization()
                ->ifTrue(static fn ($v): bool => null === $v || [] === $v || (\is_array($v) && ([] !== array_intersect_key($v, $options) || [] !== array_filter($v, \is_scalar(...)))))
                ->then(static fn (?array $v): array => ['default' => $v ?? []])
            ->end();
    };
    $assertUniqueNames = static fn (string $message, array $subTypes = []): \Closure => static function (array $types) use ($message, $subTypes): array {
        $namesByArgument = [];
        foreach ($types as $type => $services) {
            if (isset($subTypes[$type])) {
                $services = $services[$subTypes[$type]] ?? [];
                $type .= '.'.$subTypes[$type];
            }

            foreach (array_keys($services) as $name) {
                $namesByArgument[(new Target((string) $name))->getParsedName()][] = $type.'.'.$name;
            }
        }

        foreach ($namesByArgument as $names) {
            if (\count($names) > 1) {
                throw new InvalidArgumentException(\sprintf($message, implode('", "', $names)));
            }
        }

        return $types;
    };

    $tools = (new ArrayNodeDefinition('tools'))
        ->info('Tools are opt-in: set to true to inject all services tagged with "ai.tool", or configure an explicit list of tools. When the option is omitted (or set to null or false), no tools are registered.')
        ->addDefaultsIfNotSet()
        ->treatFalseLike(['enabled' => false])
        ->treatTrueLike(['enabled' => true])
        ->treatNullLike(['enabled' => false])
        ->beforeNormalization()
            ->ifArray()
            ->then(static function (array $v): array {
                $services = $v['services'] ?? $v;
                unset($services['enabled'], $services['execution_strategy']);
                $executionStrategy = $v['execution_strategy'] ?? null;

                return [
                    'enabled' => $v['enabled'] ?? ([] !== $services || null !== $executionStrategy),
                    'execution_strategy' => $executionStrategy,
                    'services' => $services,
                ];
            })
        ->end()
        ->children()
            ->booleanNode('enabled')->defaultFalse()->end()
            ->scalarNode('execution_strategy')
                ->info('The tool execution strategy. Built-in options are "sequential" (default), "fiber" and "amp". A custom service ID implementing ToolExecutorInterface can also be provided.')
                ->defaultNull()
            ->end()
            ->arrayNode('services')
                ->arrayPrototype()
                    ->children()
                        ->stringNode('service')->cannotBeEmpty()->end()
                        ->stringNode('agent')->cannotBeEmpty()->end()
                        ->stringNode('mcp_server')
                            ->info('A remote MCP server whose tools are exposed to this agent, as "<client>.<server>" referencing a connection configured under "mcp.clients".')
                            ->example('research.filesystem')
                            ->cannotBeEmpty()
                        ->end()
                        ->stringNode('name')->end()
                        ->stringNode('description')->end()
                        ->stringNode('method')->end()
                        ->arrayNode('effects')
                            ->info('Only with "name" and "description": the effects of the tool, by default those of its #[AsTool] attribute.')
                            ->defaultNull()
                            ->beforeNormalization()->castToArray()->end()
                            ->enumPrototype()->values(['read_only', 'destructive', 'idempotent', 'open_world'])->end()
                        ->end()
                        ->stringNode('prefix')
                            ->info('Only with "mcp_server": prefix put in front of every remote tool name. Defaults to "<server>_", an empty string exposes the names as the server advertises them.')
                        ->end()
                    ->end()
                    ->beforeNormalization()
                        ->ifString()
                        ->then(static function (string $v) {
                            return ['service' => $v];
                        })
                    ->end()
                    ->validate()
                        ->ifTrue(static function ($v) {
                            $configured = 0;
                            foreach (['service', 'agent', 'mcp_server'] as $key) {
                                if (isset($v[$key]) && '' !== $v[$key]) {
                                    ++$configured;
                                }
                            }

                            return 1 !== $configured;
                        })
                        ->thenInvalid('Exactly one of "service", "agent" or "mcp_server" must be configured.')
                    ->end()
                    ->validate()
                        ->ifTrue(static function ($v) {
                            if (!isset($v['prefix'])) {
                                return false;
                            }

                            return !isset($v['mcp_server']);
                        })
                        ->thenInvalid('The "prefix" option is only supported together with "mcp_server".')
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $v): bool => null !== $v['effects'] && (!isset($v['description']) || (!isset($v['name']) && !isset($v['agent']))))
                        ->thenInvalid('The "effects" option is only supported together with "name" and "description".')
                    ->end()
                    ->validate()
                        ->ifTrue(static function ($v) {
                            if (!isset($v['mcp_server'])) {
                                return false;
                            }

                            return !str_contains($v['mcp_server'], '.');
                        })
                        ->thenInvalid('Invalid MCP server reference, expected the "<client>.<server>" format.')
                    ->end()
                ->end()
            ->end()
        ->end();

    $requireApproval = (new ArrayNodeDefinition('require_approval'))
        ->info('Suspend tool calls until they get approved: true for every tool that is not read-only, a list of tool names, or a map to choose the tools by effect or to delegate the decision to a service')
        ->addDefaultsIfNotSet()
        ->performNoDeepMerging()
        ->treatFalseLike(['enabled' => false])
        ->treatTrueLike(['enabled' => true])
        ->beforeNormalization()
            ->ifTrue(static fn ($v): bool => null === $v || [] === $v)
            ->then(static fn () => throw new InvalidConfigurationException('The "require_approval" option must not be empty, use true or false instead.'))
        ->end()
        ->beforeNormalization()
            ->ifArray()
            ->then(static fn (array $v): array => array_is_list($v) ? ['enabled' => true, 'tools' => $v] : $v + ['enabled' => true])
        ->end()
        ->children()
            ->booleanNode('enabled')->defaultFalse()->end()
            ->arrayNode('effects')
                ->info('Tools with one of these effects need approval, as well as tools that declare no effects')
                ->beforeNormalization()->castToArray()->end()
                ->enumPrototype()->values(['read_only', 'destructive', 'idempotent', 'open_world'])->end()
            ->end()
            ->arrayNode('tools')
                ->info('Names of tools that need approval')
                ->beforeNormalization()->castToArray()->end()
                ->stringPrototype()->cannotBeEmpty()->end()
            ->end()
            ->arrayNode('except')
                ->info('Names of tools that never need approval')
                ->beforeNormalization()->castToArray()->end()
                ->stringPrototype()->cannotBeEmpty()->end()
            ->end()
            ->stringNode('service')
                ->info('Service ID of an ApprovalPolicyInterface that decides for every tool call')
                ->cannotBeEmpty()
            ->end()
        ->end()
        ->validate()
            ->ifTrue(static fn (array $v): bool => isset($v['service']) && ([] !== $v['effects'] || [] !== $v['tools'] || [] !== $v['except']))
            ->thenInvalid('The "service" option of "require_approval" cannot be combined with "effects", "tools" or "except".')
        ->end()
        ->validate()
            ->ifTrue(static fn (array $v): bool => [] !== array_intersect($v['tools'], $v['except']))
            ->thenInvalid('A tool cannot be listed in both "tools" and "except" of "require_approval".')
        ->end();

    // the JSON schema of the configuration, added in Symfony 8.2, describes a list of tools only with this
    if (class_exists(JsonSchemaDumper::class)) {
        $tools->acceptAndWrap([ExprBuilder::TYPE_ARRAY], 'services');
    }

    $configurator->rootNode()
        ->children()
            ->arrayNode('platform')
                ->children()
                    ->append($importPlatform('platform/albert'))
                    ->append($importPlatform('platform/amazeeai'))
                    ->append($importPlatform('platform/anthropic'))
                    ->append($importPlatform('platform/azure'))
                    ->append($importPlatform('platform/bedrock'))
                    ->append($importPlatform('platform/cache'))
                    ->append($importPlatform('platform/cartesia'))
                    ->append($importPlatform('platform/cerebras'))
                    ->append($importPlatform('platform/cohere'))
                    ->append($importPlatform('platform/decart'))
                    ->append($importPlatform('platform/deepgram'))
                    ->append($importPlatform('platform/deepseek'))
                    ->append($importPlatform('platform/dockermodelrunner'))
                    ->append($importPlatform('platform/edenai'))
                    ->append($importPlatform('platform/elevenlabs'))
                    ->append($importPlatform('platform/failover'))
                    ->append($importPlatform('platform/fireworks'))
                    ->append($importPlatform('platform/gemini'))
                    ->append($importPlatform('platform/generic'))
                    ->append($importPlatform('platform/higgsfield'))
                    ->append($importPlatform('platform/huggingface'))
                    ->append($importPlatform('platform/lmstudio'))
                    ->append($importPlatform('platform/minimax'))
                    ->append($importPlatform('platform/mistral'))
                    ->append($importPlatform('platform/mock'))
                    ->append($importPlatform('platform/ollama'))
                    ->append($importPlatform('platform/openai'))
                    ->append($importPlatform('platform/openresponses'))
                    ->append($importPlatform('platform/openrouter'))
                    ->append($importPlatform('platform/ovh'))
                    ->append($importPlatform('platform/perplexity'))
                    ->append($importPlatform('platform/scaleway'))
                    ->append($importPlatform('platform/together'))
                    ->append($importPlatform('platform/transformersphp'))
                    ->append($importPlatform('platform/typesafe'))
                    ->append($importPlatform('platform/venice'))
                    ->append($importPlatform('platform/vertexai'))
                    ->append($importPlatform('platform/voyage'))
                ->end()
            ->end()
            ->arrayNode('agent')
                ->useAttributeAsKey('name')
                ->arrayPrototype()
                    ->children()
                        ->stringNode('platform')
                            ->info('Platform service ID or an environment variable naming a tagged platform')
                            ->defaultValue(PlatformInterface::class)
                        ->end()
                        ->variableNode('model')
                            ->validate()
                                ->ifTrue(static function ($v) {
                                    return !\is_string($v) && (!\is_array($v) || !isset($v['name']));
                                })
                                ->thenInvalid('Model must be a string or an array with a "name" key.')
                            ->end()
                            ->validate()
                                ->ifTrue(static function ($v) {
                                    // Check if both query parameters and options array are provided
                                    if (\is_array($v) && isset($v['name']) && isset($v['options']) && [] !== $v['options']) {
                                        return str_contains($v['name'], '?');
                                    }

                                    return false;
                                })
                                ->thenInvalid('Cannot use both query parameters in model name and options array.')
                            ->end()
                            ->beforeNormalization()
                                ->always(static function ($v) {
                                    if (\is_string($v)) {
                                        return $v;
                                    }

                                    // It's an array with 'name' and optionally 'options'
                                    $model = $v['name'];
                                    $options = $v['options'] ?? [];

                                    // Parse query parameters from model name if present
                                    if (str_contains($model, '?')) {
                                        $parsed = parse_url($model);
                                        $model = $parsed['path'] ?? '';

                                        if ('' === $model) {
                                            throw new InvalidConfigurationException('Model name cannot be empty.');
                                        }

                                        if (isset($parsed['scheme'])) {
                                            $model = $parsed['scheme'].':'.$model;
                                        }

                                        if (isset($parsed['query'])) {
                                            // If options array is also provided, throw an error
                                            if ([] !== $options) {
                                                throw new InvalidConfigurationException('Cannot use both query parameters in model name and options array.');
                                            }
                                            $options = ModelOptionsParser::parse($parsed['query']);
                                        }
                                    }

                                    if ([] === $options) {
                                        return $model;
                                    }

                                    if ([] !== ($v['options'] ?? [])) {
                                        return ['name' => $model, 'options' => $options];
                                    }

                                    array_walk_recursive($options, static function (mixed &$value): void {
                                        if (\is_bool($value)) {
                                            $value = $value ? 'true' : 'false';
                                        }
                                    });

                                    return $model.'?'.str_replace('%', '%%', http_build_query($options));
                                })
                            ->end()
                        ->end()
                        ->variableNode('memory')
                            ->info('Memory configuration: string for static memory, or array with "service" key for service reference')
                            ->defaultNull()
                            ->validate()
                                ->ifTrue(static function ($v) {
                                    return \is_string($v) && '' === $v;
                                })
                                ->thenInvalid('Memory cannot be empty.')
                            ->end()
                            ->validate()
                                ->ifTrue(static function ($v) {
                                    return \is_array($v) && !isset($v['service']);
                                })
                                ->thenInvalid('Memory array configuration must contain a "service" key.')
                            ->end()
                            ->validate()
                                ->ifTrue(static function ($v) {
                                    return \is_array($v) && isset($v['service']) && '' === $v['service'];
                                })
                                ->thenInvalid('Memory service cannot be empty.')
                            ->end()
                        ->end()
                        ->arrayNode('prompt')
                            ->info('The system prompt configuration')
                            ->beforeNormalization()
                                ->ifString()
                                ->then(static function (string $v) {
                                    return ['text' => $v];
                                })
                            ->end()
                            ->validate()
                                ->ifTrue(static function ($v) {
                                    if (!\is_array($v)) {
                                        return false;
                                    }
                                    $hasTextOrFile = isset($v['text']) || isset($v['file']);

                                    return !$hasTextOrFile;
                                })
                                ->thenInvalid('Either "text" or "file" must be configured for prompt.')
                            ->end()
                            ->validate()
                                ->ifTrue(static function ($v) {
                                    return \is_array($v) && isset($v['text']) && isset($v['file']);
                                })
                                ->thenInvalid('Cannot use both "text" and "file" for prompt. Choose one.')
                            ->end()
                            ->validate()
                                ->ifTrue(static function ($v) {
                                    return \is_array($v) && isset($v['text']) && '' === trim($v['text']);
                                })
                                ->thenInvalid('The "text" cannot be empty.')
                            ->end()
                            ->validate()
                                ->ifTrue(static function ($v) {
                                    return \is_array($v) && isset($v['file']) && '' === trim($v['file']);
                                })
                                ->thenInvalid('The "file" cannot be empty.')
                            ->end()
                            ->validate()
                                ->ifTrue(static function ($v) {
                                    return \is_array($v) && ($v['enabled'] ?? false) && !interface_exists(TranslatorInterface::class);
                                })
                                ->thenInvalid('System prompt translation is enabled, but no translator is present. Try running `composer require symfony/translation`.')
                            ->end()
                            ->children()
                                ->stringNode('text')
                                    ->info('The system prompt text')
                                ->end()
                                ->stringNode('file')
                                    ->info('Path to file containing the system prompt')
                                ->end()
                                ->booleanNode('include_tools')
                                    ->info('Include tool definitions at the end of the system prompt')
                                    ->defaultFalse()
                                ->end()
                                ->booleanNode('enable_translation')
                                    ->info('Enable translation for the system prompt')
                                    ->defaultFalse()
                                ->end()
                                ->stringNode('translation_domain')
                                    ->info('The translation domain for the system prompt')
                                    ->defaultNull()
                                ->end()
                            ->end()
                        ->end()
                        ->append($tools)
                        ->booleanNode('include_sources')
                            ->info('Include sources exposed by tools as part of the tool result metadata')
                            ->defaultFalse()
                        ->end()
                        ->stringNode('message_store')
                            ->info('Service name of the message store continuing and saving the conversations of the agent by their ID')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('max_tool_calls')
                            ->info('Maximum number of tool calls per agent call, null to disable')
                            ->defaultValue(50)
                            ->validate()
                                ->ifTrue(static fn ($v) => null !== $v && !\is_int($v))
                                ->thenInvalid('The "max_tool_calls" option must be an integer or null, got %s.')
                            ->end()
                        ->end()
                        ->booleanNode('fault_tolerant_toolbox')
                            ->info('Continue the agent run even if a tool call fails')
                            ->defaultTrue()
                        ->end()
                        ->append($requireApproval)
                        ->arrayNode('speech')
                            ->info('Speech (TTS/STT) decorator configuration')
                            ->treatFalseLike(['enabled' => false])
                            ->treatTrueLike(['enabled' => true])
                            ->treatNullLike(['enabled' => false])
                            ->children()
                                ->booleanNode('enabled')->defaultTrue()->end()
                                ->stringNode('text_to_speech_platform')
                                    ->info('Service name of the TTS platform (e.g. ai.platform.elevenlabs).')
                                    ->defaultNull()
                                ->end()
                                ->stringNode('speech_to_text_platform')
                                    ->info('Service name of the STT platform (e.g. ai.platform.openai).')
                                    ->defaultNull()
                                ->end()
                                ->stringNode('tts_model')
                                    ->info('Text-to-speech model name')
                                    ->defaultNull()
                                ->end()
                                ->variableNode('tts_options')
                                    ->info('Provider-specific TTS options')
                                    ->defaultValue([])
                                ->end()
                                ->stringNode('stt_model')
                                    ->info('Speech-to-text model name')
                                    ->defaultNull()
                                ->end()
                                ->variableNode('stt_options')
                                    ->info('Provider-specific STT options')
                                    ->defaultValue([])
                                ->end()
                            ->end()
                            ->validate()
                                ->ifTrue(static fn (array $v): bool => ($v['enabled'] ?? false) && null === ($v['text_to_speech_platform'] ?? null) && null === ($v['speech_to_text_platform'] ?? null))
                                ->thenInvalid('Either "text_to_speech_platform" or "speech_to_text_platform" must be configured when speech is enabled.')
                            ->end()
                            ->validate()
                                ->ifTrue(static fn (array $v): bool => ($v['enabled'] ?? false) && null === ($v['tts_model'] ?? null) && null === ($v['stt_model'] ?? null))
                                ->thenInvalid('At least one of "tts_model" or "stt_model" must be configured when speech is enabled.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('multi_agent')
                ->info('Multi-agent orchestration configuration')
                ->useAttributeAsKey('name')
                ->arrayPrototype()
                    ->children()
                        ->stringNode('orchestrator')
                            ->info('Service ID of the orchestrator agent')
                            ->isRequired()
                        ->end()
                        ->arrayNode('handoffs')
                            ->info('Handoff rules mapping agent service IDs to trigger keywords')
                            ->isRequired()
                            ->requiresAtLeastOneElement()
                            ->useAttributeAsKey('service')
                            ->arrayPrototype()
                                ->info('Keywords or phrases that trigger handoff to this agent')
                                ->requiresAtLeastOneElement()
                                ->scalarPrototype()->end()
                            ->end()
                        ->end()
                        ->stringNode('fallback')
                            ->info('Service ID of the fallback agent for unmatched requests')
                            ->isRequired()
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('store')
                ->children()
                    ->append($import('store/azuresearch'))
                    ->append($import('store/cache'))
                    ->append($import('store/chromadb'))
                    ->append($import('store/clickhouse'))
                    ->append($import('store/cloudflare'))
                    ->append($import('store/doctrine'))
                    ->append($import('store/elasticsearch'))
                    ->append($import('store/manticoresearch'))
                    ->append($import('store/mariadb'))
                    ->append($import('store/meilisearch'))
                    ->append($import('store/memory'))
                    ->append($import('store/milvus'))
                    ->append($import('store/mongodb'))
                    ->append($import('store/neo4j'))
                    ->append($import('store/opensearch'))
                    ->append($import('store/pinecone'))
                    ->append($import('store/postgres'))
                    ->append($import('store/qdrant'))
                    ->append($import('store/redis'))
                    ->append($import('store/s3vectors'))
                    ->append($import('store/sqlite'))
                    ->append($import('store/supabase'))
                    ->append($import('store/surrealdb'))
                    ->append($import('store/typesense'))
                    ->append($import('store/weaviate'))
                    ->append($import('store/vektor'))
                ->end()
                ->validate()
                    ->always($assertUniqueNames('The stores "%s" have conflicting names, store names must be unique across all store types.'))
                ->end()
            ->end()
            ->arrayNode('message_store')
                ->children()
                    ->append($import('message_store/cache'))
                    ->append($import('message_store/cloudflare'))
                    ->append($import('message_store/doctrine'))
                    ->append($import('message_store/meilisearch'))
                    ->append($import('message_store/memory'))
                    ->append($import('message_store/mongodb'))
                    ->append($import('message_store/pogocache'))
                    ->append($import('message_store/redis'))
                    ->append($import('message_store/session'))
                    ->append($import('message_store/surrealdb'))
                ->end()
                ->validate()
                    ->always($assertUniqueNames('The message stores "%s" have conflicting names, message store names must be unique across all message store types.', ['doctrine' => 'dbal']))
                ->end()
            ->end()
            ->arrayNode('vectorizer')
                ->info('Vectorizers for converting strings to Vector objects and transforming TextDocument arrays to VectorDocument arrays')
                ->useAttributeAsKey('name')
                ->arrayPrototype()
                    ->children()
                        ->stringNode('platform')
                            ->info('Platform service ID or an environment variable naming a tagged platform')
                            ->defaultValue(PlatformInterface::class)
                        ->end()
                        ->variableNode('model')
                            ->validate()
                                ->ifTrue(static function ($v) {
                                    return !\is_string($v) && (!\is_array($v) || !isset($v['name']));
                                })
                                ->thenInvalid('Model must be a string or an array with a "name" key.')
                            ->end()
                            ->validate()
                                ->ifTrue(static function ($v) {
                                    // Check if both query parameters and options array are provided
                                    if (\is_array($v) && isset($v['name']) && isset($v['options']) && [] !== $v['options']) {
                                        return str_contains($v['name'], '?');
                                    }

                                    return false;
                                })
                                ->thenInvalid('Cannot use both query parameters in model name and options array.')
                            ->end()
                            ->beforeNormalization()
                                ->always(static function ($v) {
                                    if (\is_string($v) || null === $v) {
                                        return $v;
                                    }

                                    // It's an array with 'name' and optionally 'options'
                                    $model = $v['name'];
                                    $options = $v['options'] ?? [];

                                    // Parse query parameters from model name if present
                                    if (str_contains($model, '?')) {
                                        $parsed = parse_url($model);
                                        $model = $parsed['path'] ?? '';

                                        if ('' === $model) {
                                            throw new InvalidConfigurationException('Model name cannot be empty.');
                                        }

                                        if (isset($parsed['scheme'])) {
                                            $model = $parsed['scheme'].':'.$model;
                                        }

                                        if (isset($parsed['query'])) {
                                            // If options array is also provided, throw an error
                                            if ([] !== $options) {
                                                throw new InvalidConfigurationException('Cannot use both query parameters in model name and options array.');
                                            }
                                            $options = ModelOptionsParser::parse($parsed['query']);
                                        }
                                    }

                                    if ([] === $options) {
                                        return $model;
                                    }

                                    if ([] !== ($v['options'] ?? [])) {
                                        return ['name' => $model, 'options' => $options];
                                    }

                                    array_walk_recursive($options, static function (mixed &$value): void {
                                        if (\is_bool($value)) {
                                            $value = $value ? 'true' : 'false';
                                        }
                                    });

                                    return $model.'?'.str_replace('%', '%%', http_build_query($options));
                                })
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('indexer')
                ->useAttributeAsKey('name')
                ->arrayPrototype()
                    ->children()
                        ->stringNode('loader')
                            ->info('Service name of loader')
                            ->defaultNull()
                        ->end()
                        ->variableNode('source')
                            ->info('Source identifier (file path, URL, etc.) or array of sources')
                            ->defaultNull()
                        ->end()
                        ->arrayNode('transformers')
                            ->info('Array of transformer service names')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                        ->arrayNode('filters')
                            ->info('Array of filter service names')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                        ->scalarNode('vectorizer')
                            ->info('Service name of vectorizer')
                            ->defaultValue(VectorizerInterface::class)
                        ->end()
                        ->stringNode('store')
                            ->info('Service name of store')
                            ->defaultValue(StoreInterface::class)
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('retriever')
                ->info('Retrievers for fetching documents from a vector store based on a query')
                ->useAttributeAsKey('name')
                ->arrayPrototype()
                    ->children()
                        ->scalarNode('vectorizer')
                            ->info('Service name of vectorizer')
                            ->defaultValue(VectorizerInterface::class)
                        ->end()
                        ->stringNode('store')
                            ->info('Service name of store')
                            ->defaultValue(StoreInterface::class)
                        ->end()
                    ->end()
                ->end()
            ->end()
        ->end()
        ->validate()
            ->ifTrue(static function ($v) {
                if (!isset($v['agent']) || !isset($v['multi_agent'])) {
                    return false;
                }

                $agentNames = array_keys($v['agent']);
                $multiAgentNames = array_keys($v['multi_agent']);
                $duplicates = array_intersect($agentNames, $multiAgentNames);

                return [] !== $duplicates;
            })
            ->then(static function ($v) {
                $agentNames = array_keys($v['agent'] ?? []);
                $multiAgentNames = array_keys($v['multi_agent'] ?? []);
                $duplicates = array_intersect($agentNames, $multiAgentNames);

                throw new InvalidArgumentException(\sprintf('Agent names and multi-agent names must be unique. Duplicate name(s) found: "%s"', implode(', ', $duplicates)));
            })
        ->end()
        ->validate()
            ->ifTrue(static function ($v) {
                if (!isset($v['multi_agent']) || !isset($v['agent'])) {
                    return false;
                }

                $agentNames = array_keys($v['agent']);

                foreach ($v['multi_agent'] as $multiAgentName => $multiAgent) {
                    // Check orchestrator exists
                    if (!\in_array($multiAgent['orchestrator'], $agentNames, true)) {
                        return true;
                    }

                    // Check fallback exists
                    if (!\in_array($multiAgent['fallback'], $agentNames, true)) {
                        return true;
                    }

                    // Check handoff agents exist
                    foreach (array_keys($multiAgent['handoffs']) as $handoffAgent) {
                        if (!\in_array($handoffAgent, $agentNames, true)) {
                            return true;
                        }
                    }
                }

                return false;
            })
            ->then(static function ($v) {
                $agentNames = array_keys($v['agent']);

                foreach ($v['multi_agent'] as $multiAgentName => $multiAgent) {
                    if (!\in_array($multiAgent['orchestrator'], $agentNames, true)) {
                        throw new InvalidArgumentException(\sprintf('The agent "%s" referenced in multi-agent "%s" as orchestrator does not exist', $multiAgent['orchestrator'], $multiAgentName));
                    }

                    if (!\in_array($multiAgent['fallback'], $agentNames, true)) {
                        throw new InvalidArgumentException(\sprintf('The agent "%s" referenced in multi-agent "%s" as fallback does not exist', $multiAgent['fallback'], $multiAgentName));
                    }

                    foreach (array_keys($multiAgent['handoffs']) as $handoffAgent) {
                        if (!\in_array($handoffAgent, $agentNames, true)) {
                            throw new InvalidArgumentException(\sprintf('The agent "%s" referenced in multi-agent "%s" as handoff target does not exist', $handoffAgent, $multiAgentName));
                        }
                    }
                }
            })
        ->end()
    ;
};
