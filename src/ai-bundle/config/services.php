<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Symfony\AI\Agent\Command\DropMessageStoreCommand;
use Symfony\AI\Agent\Command\SetupMessageStoreCommand;
use Symfony\AI\Agent\InputProcessor\ModelOverrideInputProcessor;
use Symfony\AI\Agent\Toolbox\Event\ToolCallArgumentsResolved;
use Symfony\AI\Agent\Toolbox\EventListener\ValidateToolCallArgumentsListener;
use Symfony\AI\Agent\Toolbox\MapToolArgumentsDescriber;
use Symfony\AI\Agent\Toolbox\Source\SourceCollectionNormalizer;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolver;
use Symfony\AI\Agent\Toolbox\ToolFactory\ReflectionToolFactory;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\AiBundle\Command\AgentCallCommand;
use Symfony\AI\AiBundle\Command\PlatformInvokeCommand;
use Symfony\AI\AiBundle\Mcp\McpSchemaAttributeDescriber;
use Symfony\AI\AiBundle\Profiler\DataCollector;
use Symfony\AI\AiBundle\Security\EventListener\IsGrantedToolAttributeListener;
use Symfony\AI\Platform\Bridge\Albert\ModelCatalog as AlbertModelCatalog;
use Symfony\AI\Platform\Bridge\Anthropic\Contract\AnthropicContract;
use Symfony\AI\Platform\Bridge\Anthropic\ModelCatalog as AnthropicModelCatalog;
use Symfony\AI\Platform\Bridge\Azure\OpenAi\ModelCatalog as AzureOpenAiModelCatalog;
use Symfony\AI\Platform\Bridge\Bedrock\Mantle\Messages\ModelCatalog as BedrockMantleMessagesModelCatalog;
use Symfony\AI\Platform\Bridge\Bedrock\Mantle\ModelCatalog as BedrockMantleModelCatalog;
use Symfony\AI\Platform\Bridge\Bedrock\Mantle\Responses\ModelCatalog as BedrockMantleResponsesModelCatalog;
use Symfony\AI\Platform\Bridge\Bedrock\ModelCatalog as BedrockModelCatalog;
use Symfony\AI\Platform\Bridge\Cartesia\ModelCatalog as CartesiaModelCatalog;
use Symfony\AI\Platform\Bridge\Cerebras\ModelCatalog as CerebrasModelCatalog;
use Symfony\AI\Platform\Bridge\Cohere\ModelCatalog as CohereModelCatalog;
use Symfony\AI\Platform\Bridge\Decart\ModelCatalog as DecartModelCatalog;
use Symfony\AI\Platform\Bridge\Deepgram\Contract\DeepgramContract;
use Symfony\AI\Platform\Bridge\DeepSeek\ModelCatalog as DeepSeekModelCatalog;
use Symfony\AI\Platform\Bridge\DockerModelRunner\ModelCatalog as DockerModelRunnerModelCatalog;
use Symfony\AI\Platform\Bridge\EdenAi\ModelCatalog as EdenAiModelCatalog;
use Symfony\AI\Platform\Bridge\ElevenLabs\Contract\ElevenLabsContract;
use Symfony\AI\Platform\Bridge\Gemini\Contract\GeminiContract;
use Symfony\AI\Platform\Bridge\Gemini\ModelCatalog as GeminiModelCatalog;
use Symfony\AI\Platform\Bridge\Generic\FallbackModelCatalog as GenericFallbackModelCatalog;
use Symfony\AI\Platform\Bridge\Higgsfield\Contract\HiggsfieldContract;
use Symfony\AI\Platform\Bridge\HuggingFace\Contract\HuggingFaceContract;
use Symfony\AI\Platform\Bridge\HuggingFace\ModelCatalog as HuggingFaceModelCatalog;
use Symfony\AI\Platform\Bridge\LmStudio\ModelCatalog as LmStudioModelCatalog;
use Symfony\AI\Platform\Bridge\MiniMax\Contract\MiniMaxContract;
use Symfony\AI\Platform\Bridge\MiniMax\ModelCatalog as MiniMaxModelCatalog;
use Symfony\AI\Platform\Bridge\Mistral\ModelCatalog as MistralModelCatalog;
use Symfony\AI\Platform\Bridge\Ollama\Contract\OllamaContract;
use Symfony\AI\Platform\Bridge\OpenAi\Contract\OpenAiContract;
use Symfony\AI\Platform\Bridge\OpenAi\ModelCatalog as OpenAiModelCatalog;
use Symfony\AI\Platform\Bridge\OpenResponses\FallbackModelCatalog as OpenResponsesFallbackModelCatalog;
use Symfony\AI\Platform\Bridge\OpenRouter\ModelCatalog as OpenRouterModelCatalog;
use Symfony\AI\Platform\Bridge\Ovh\ModelCatalog as OvhModelCatalog;
use Symfony\AI\Platform\Bridge\Perplexity\Contract\PerplexityContract;
use Symfony\AI\Platform\Bridge\Perplexity\ModelCatalog as PerplexityModelCatalog;
use Symfony\AI\Platform\Bridge\Scaleway\ModelCatalog as ScalewayModelCatalog;
use Symfony\AI\Platform\Bridge\Together\Contract\TogetherContract;
use Symfony\AI\Platform\Bridge\TransformersPhp\ModelCatalog as TransformersPhpModelCatalog;
use Symfony\AI\Platform\Bridge\TypeSafe\ModelCatalog as TypeSafeModelCatalog;
use Symfony\AI\Platform\Bridge\Venice\Contract\VeniceContract;
use Symfony\AI\Platform\Bridge\VertexAi\Contract\GeminiContract as VertexAiGeminiContract;
use Symfony\AI\Platform\Bridge\VertexAi\ModelCatalog as VertexAiModelCatalog;
use Symfony\AI\Platform\Bridge\Voyage\ModelCatalog as VoyageModelCatalog;
use Symfony\AI\Platform\Contract;
use Symfony\AI\Platform\Contract\JsonSchema\Describer\Describer;
use Symfony\AI\Platform\Contract\JsonSchema\Describer\MethodDescriber;
use Symfony\AI\Platform\Contract\JsonSchema\Describer\PropertyInfoDescriber;
use Symfony\AI\Platform\Contract\JsonSchema\Describer\SchemaAttributeDescriber;
use Symfony\AI\Platform\Contract\JsonSchema\Describer\SerializerDescriber;
use Symfony\AI\Platform\Contract\JsonSchema\Describer\TypeInfoDescriber;
use Symfony\AI\Platform\Contract\JsonSchema\Describer\ValidatorConstraintsDescriber;
use Symfony\AI\Platform\Contract\JsonSchema\Factory as SchemaFactory;
use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\AI\Platform\EventListener\StringToMessageBagListener;
use Symfony\AI\Platform\EventListener\TemplateRendererListener;
use Symfony\AI\Platform\Job\JobRunner;
use Symfony\AI\Platform\Message\TemplateRenderer\ExpressionLanguageTemplateRenderer;
use Symfony\AI\Platform\Message\TemplateRenderer\StringTemplateRenderer;
use Symfony\AI\Platform\Message\TemplateRenderer\TemplateRendererRegistry;
use Symfony\AI\Platform\Serializer\MessageBagNormalizer;
use Symfony\AI\Platform\Serializer\MessageNormalizer;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\AI\Platform\StructuredOutput\ResponseFormatFactory;
use Symfony\AI\Platform\StructuredOutput\ResponseFormatFactoryInterface;
use Symfony\AI\Platform\StructuredOutput\Serializer as StructuredOutputSerializer;
use Symfony\AI\Platform\StructuredOutput\Validator\ValidatorSubscriber;
use Symfony\AI\Platform\StructuredOutput\Validator\ViolationFormatter;
use Symfony\AI\Platform\StructuredOutput\Validator\ViolationFormatterInterface;
use Symfony\AI\Store\Command\ClearStoreCommand;
use Symfony\AI\Store\Command\DropStoreCommand;
use Symfony\AI\Store\Command\IndexCommand;
use Symfony\AI\Store\Command\RetrieveCommand;
use Symfony\AI\Store\Command\SetupStoreCommand;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;

return static function (ContainerConfigurator $container): void {
    $container->services()
        // contract
        ->set('ai.platform.contract.openai', Contract::class)
            ->factory([OpenAiContract::class, 'create'])
        ->set('ai.platform.contract.anthropic', Contract::class)
            ->factory([AnthropicContract::class, 'create'])
        ->set('ai.platform.contract.deepgram', Contract::class)
            ->factory([DeepgramContract::class, 'create'])
        ->set('ai.platform.contract.elevenlabs', Contract::class)
            ->factory([ElevenLabsContract::class, 'create'])
        ->set('ai.platform.contract.gemini', Contract::class)
            ->factory([GeminiContract::class, 'create'])
        ->set('ai.platform.contract.huggingface', Contract::class)
            ->factory([HuggingFaceContract::class, 'create'])
        ->set('ai.platform.contract.minimax', Contract::class)
            ->factory([MiniMaxContract::class, 'create'])
        ->set('ai.platform.contract.venice', Contract::class)
            ->factory([VeniceContract::class, 'create'])
        ->set('ai.platform.contract.vertexai.gemini', Contract::class)
            ->factory([VertexAiGeminiContract::class, 'create'])
        ->set('ai.platform.contract.ollama', Contract::class)
            ->factory([OllamaContract::class, 'create'])
        ->set('ai.platform.contract.perplexity', Contract::class)
            ->factory([PerplexityContract::class, 'create'])
        ->set('ai.platform.contract.together', Contract::class)
            ->factory([TogetherContract::class, 'create'])
        ->set('ai.platform.contract.higgsfield', Contract::class)
            ->factory([HiggsfieldContract::class, 'create'])

        // model catalog
        ->set('ai.platform.model_catalog.albert', AlbertModelCatalog::class)
        ->set('ai.platform.model_catalog.anthropic', AnthropicModelCatalog::class)
        ->set('ai.platform.model_catalog.azure.openai', AzureOpenAiModelCatalog::class)
        ->set('ai.platform.model_catalog.bedrock', BedrockModelCatalog::class)
        ->set('ai.platform.model_catalog.bedrock.completions', BedrockMantleModelCatalog::class)
        ->set('ai.platform.model_catalog.bedrock.messages', BedrockMantleMessagesModelCatalog::class)
        ->set('ai.platform.model_catalog.bedrock.responses', BedrockMantleResponsesModelCatalog::class)
        ->set('ai.platform.model_catalog.cartesia', CartesiaModelCatalog::class)
        ->set('ai.platform.model_catalog.cerebras', CerebrasModelCatalog::class)
        ->set('ai.platform.model_catalog.cohere', CohereModelCatalog::class)
        ->set('ai.platform.model_catalog.decart', DecartModelCatalog::class)
        ->set('ai.platform.model_catalog.deepseek', DeepSeekModelCatalog::class)
        ->set('ai.platform.model_catalog.dockermodelrunner', DockerModelRunnerModelCatalog::class)
        ->set('ai.platform.model_catalog.edenai', EdenAiModelCatalog::class)
        ->set('ai.platform.model_catalog.gemini', GeminiModelCatalog::class)
        ->set('ai.platform.model_catalog.generic', GenericFallbackModelCatalog::class)
        ->set('ai.platform.model_catalog.huggingface', HuggingFaceModelCatalog::class)
        ->set('ai.platform.model_catalog.lmstudio', LmStudioModelCatalog::class)
        ->set('ai.platform.model_catalog.minimax', MiniMaxModelCatalog::class)
        ->set('ai.platform.model_catalog.mistral', MistralModelCatalog::class)
        ->set('ai.platform.model_catalog.openai', OpenAiModelCatalog::class)
        ->set('ai.platform.model_catalog.openresponses', OpenResponsesFallbackModelCatalog::class)
        ->set('ai.platform.model_catalog.openrouter', OpenRouterModelCatalog::class)
        ->set('ai.platform.model_catalog.ovh', OvhModelCatalog::class)
        ->set('ai.platform.model_catalog.perplexity', PerplexityModelCatalog::class)
        ->set('ai.platform.model_catalog.scaleway', ScalewayModelCatalog::class)
        ->set('ai.platform.model_catalog.transformersphp', TransformersPhpModelCatalog::class)
        ->set('ai.platform.model_catalog.typesafe', TypeSafeModelCatalog::class)
        ->set('ai.platform.model_catalog.vertexai.gemini', VertexAiModelCatalog::class)
        ->set('ai.platform.model_catalog.voyage', VoyageModelCatalog::class)

        // message templates
        ->set('ai.platform.template_renderer.string', StringTemplateRenderer::class)
            ->tag('ai.platform.template_renderer');

    if (class_exists(ExpressionLanguage::class)) {
        $container->services()
            ->set('ai.platform.template_renderer.expression', ExpressionLanguageTemplateRenderer::class)
                ->args([
                    service('expression_language')->nullOnInvalid(),
                ])
                ->tag('ai.platform.template_renderer');
    }

    $container->services()
        ->set('ai.platform.template_renderer_registry', TemplateRendererRegistry::class)
            ->args([
                tagged_iterator('ai.platform.template_renderer'),
            ])
        ->set('ai.platform.template_renderer_listener', TemplateRendererListener::class)
            ->args([
                service('ai.platform.template_renderer_registry'),
                service('serializer')->nullOnInvalid(),
            ])
            ->tag('kernel.event_subscriber')
        ->set('ai.platform.string_to_message_bag_listener', StringToMessageBagListener::class)
            ->tag('kernel.event_listener', ['event' => InvocationEvent::class])

        // asynchronous jobs
        ->set('ai.platform.job_runner', JobRunner::class)
            ->args([
                service('clock'),
            ])
        ->alias(JobRunner::class, 'ai.platform.job_runner')

        // structured output
        ->set('ai.platform.response_format_factory', ResponseFormatFactory::class)
            ->args([
                service('ai.platform.json_schema_factory'),
            ])
        ->set('ai.platform.json_schema.describer.type_info', TypeInfoDescriber::class)
            ->args([
                service('type_info.resolver')->nullOnInvalid(),
            ])
            ->tag('ai.platform.json_schema.describer')
        ->set('ai.platform.json_schema.describer.method', MethodDescriber::class)
            ->tag('ai.platform.json_schema.describer')
        ->set('ai.platform.json_schema.describer.property_info', PropertyInfoDescriber::class)
            ->args([
                service('property_info')->nullOnInvalid(),
                service('property_info')->nullOnInvalid(),
                service('property_info.reflection_extractor')->nullOnInvalid(),
                service('property_info')->nullOnInvalid(),
            ])
            ->tag('ai.platform.json_schema.describer')
        ->set('ai.platform.json_schema.describer.serializer', SerializerDescriber::class)
            ->args([
                service('serializer.mapping.class_metadata_factory')->nullOnInvalid(),
            ])
            ->tag('ai.platform.json_schema.describer')
        ->set('ai.platform.json_schema.describer.validator', ValidatorConstraintsDescriber::class)
            ->args([
                service('validator')->nullOnInvalid(),
            ])
            ->tag('ai.platform.json_schema.describer')
        ->set('ai.platform.json_schema.describer.schema_attribute', SchemaAttributeDescriber::class)
            ->args([
                tagged_iterator('ai.platform.json_schema.provider', indexAttribute: 'key'),
            ])
            ->tag('ai.platform.json_schema.describer')
        ->set('ai.platform.json_schema.describer.mcp_schema', McpSchemaAttributeDescriber::class)
            ->args([service('ai.platform.json_schema.describer.schema_attribute')])
            ->tag('ai.platform.json_schema.describer')
        ->set('ai.platform.json_schema.describer', Describer::class)
            ->args([
                tagged_iterator('ai.platform.json_schema.describer'),
            ])
        ->set('ai.platform.json_schema_factory', SchemaFactory::class)
            ->args([
                service('ai.platform.json_schema.describer'),
            ])
        ->alias(ResponseFormatFactoryInterface::class, 'ai.platform.response_format_factory')
        ->set('ai.platform.structured_output_serializer', StructuredOutputSerializer::class)
        ->set('ai.platform.structured_output_subscriber', PlatformSubscriber::class)
            ->args([
                service('ai.platform.response_format_factory'),
                service('ai.platform.structured_output_serializer'),
            ])
            ->tag('kernel.event_subscriber')
        ->set('ai.platform.structured_output.violation_formatter', ViolationFormatter::class)
            ->args([
                ViolationFormatter::DEFAULT_TEMPLATE,
                service('translator')->nullOnInvalid(),
            ])
        ->alias(ViolationFormatterInterface::class, 'ai.platform.structured_output.violation_formatter')
        ->set('ai.platform.structured_output.validator_subscriber', ValidatorSubscriber::class)
            ->args([
                service('validator')->nullOnInvalid(),
                0,
                service('ai.platform.structured_output.violation_formatter'),
            ])
            ->tag('kernel.event_subscriber')

        // tools
        ->set('ai.toolbox.abstract', Toolbox::class)
            ->abstract()
            ->args([
                tagged_iterator('ai.tool'),
                service('ai.tool_factory'),
                service('ai.tool_call_argument_resolver'),
                service('logger')->ignoreOnInvalid(),
                service('event_dispatcher')->nullOnInvalid(),
            ])
        ->set('ai.toolbox.json_schema.describer', MapToolArgumentsDescriber::class)
            ->args([service('ai.platform.json_schema.describer')])
        ->set('ai.toolbox.json_schema_factory', SchemaFactory::class)
            ->args([service('ai.toolbox.json_schema.describer')])
        ->set('ai.tool_factory', ReflectionToolFactory::class)
            ->args([
                service('ai.toolbox.json_schema_factory'),
            ])
        ->set('ai.tool_result_converter', ToolResultConverter::class)
            ->args([
                service('serializer'),
            ])
        ->set('ai.tool_call_argument_resolver', ToolCallArgumentResolver::class)
            ->args([
                service('serializer'),
                service('type_info.resolver')->nullOnInvalid(),
            ])
        ->set('ai.tool.validate_tool_call_arguments_listener', ValidateToolCallArgumentsListener::class)
            ->args([
                service('validator')->nullOnInvalid(),
            ])
            ->tag('kernel.event_listener', ['event' => ToolCallArgumentsResolved::class])
        ->set('ai.security.is_granted_attribute_listener', IsGrantedToolAttributeListener::class)
            ->args([
                service('security.authorization_checker')->nullOnInvalid(),
                service('expression_language')->nullOnInvalid(),
            ])
            ->tag('kernel.event_listener', ['event' => ToolCallArgumentsResolved::class])

        // profiler
        ->set('ai.data_collector', DataCollector::class)
            ->args([
                tagged_iterator('ai.traceable_platform', 'name'),
                tagged_iterator('ai.traceable_toolbox', 'name'),
                tagged_iterator('ai.profiler_toolbox'),
                tagged_iterator('ai.traceable_message_store', 'name'),
                tagged_iterator('ai.traceable_agent', 'name'),
                tagged_iterator('ai.traceable_store', 'name'),
            ])
            ->tag('data_collector', ['id' => 'ai'])

        // serializer
        ->set('ai.platform.message_normalizer', MessageNormalizer::class)
            ->tag('serializer.normalizer')
        ->set('ai.platform.message_bag_normalizer', MessageBagNormalizer::class)
            ->args([service('ai.platform.message_normalizer')])
            ->tag('serializer.normalizer')
        ->set('ai.agent.source_collection_normalizer', SourceCollectionNormalizer::class)
            ->tag('serializer.normalizer')
        ->set('ai.agent.model_override_input_processor', ModelOverrideInputProcessor::class)
            ->tag('ai.agent.input_processor')

        // commands
        ->set('ai.command.chat', AgentCallCommand::class)
            ->args([
                tagged_locator('ai.agent', 'name'),
            ])
            ->tag('console.command')
        ->set('ai.command.setup_store', SetupStoreCommand::class)
            ->args([
                tagged_locator('ai.store', 'name'),
            ])
            ->tag('console.command')
        ->set('ai.command.drop_store', DropStoreCommand::class)
            ->args([
                tagged_locator('ai.store', 'name'),
            ])
            ->tag('console.command')
        ->set('ai.command.clear_store', ClearStoreCommand::class)
            ->args([
                tagged_locator('ai.store', 'name'),
            ])
            ->tag('console.command')
        ->set('ai.command.index', IndexCommand::class)
            ->args([
                tagged_locator('ai.indexer', 'name'),
            ])
            ->tag('console.command')
        ->set('ai.command.retrieve', RetrieveCommand::class)
            ->args([
                tagged_locator('ai.retriever', 'name'),
            ])
            ->tag('console.command')
        ->set('ai.command.platform_invoke', PlatformInvokeCommand::class)
            ->args([
                tagged_locator('ai.platform', 'name'),
            ])
            ->tag('console.command')
        ->set('ai.command.setup_message_store', SetupMessageStoreCommand::class)
            ->args([
                tagged_locator('ai.message_store', 'name'),
            ])
            ->tag('console.command')
        ->set('ai.command.drop_message_store', DropMessageStoreCommand::class)
            ->args([
                tagged_locator('ai.message_store', 'name'),
            ])
            ->tag('console.command')
    ;
};
