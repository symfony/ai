Symfony AI - Platform Component
===============================

The Platform component provides an abstraction for interacting with different
models, their providers and contracts.

Installation
------------

.. code-block:: terminal

    $ composer require symfony/ai-platform

Purpose
-------

The Platform component provides a unified interface for working with various AI models, hosted and run by different
providers. It allows developers to easily switch between different AI models and providers without changing their
application code. This is particularly useful for applications that require flexibility in choosing AI models based on
specific use cases or performance requirements.

Usage
-----

The instantiation of the :class:`Symfony\\AI\\Platform\\Platform` class is
usually delegated to a provider-specific factory, with a provider being
OpenAI, Anthropic, Google, Replicate, and others.

For example, to use the OpenAI provider, you would typically do something like this::

    use Symfony\AI\Platform\Bridge\OpenAi\Factory;

    $platform = Factory::createPlatform(env('OPENAI_API_KEY'));

With this :class:`Symfony\\AI\\Platform\\PlatformInterface` instance you can now interact with the LLM::

    // Generate a vector embedding for a text, returns a Symfony\AI\Platform\Result\VectorResult
    $vectorResult = $platform->invoke('text-embedding-3-small', 'What is the capital of France?');

    // Generate a text completion with GPT, returns a Symfony\AI\Platform\Result\TextResult
    $result = $platform->invoke('gpt-4o-mini', new MessageBag(Message::ofUser('What is the capital of France?')));

Depending on the model and its capabilities, different types of inputs and outputs are supported, which results in a
very flexible and powerful interface for working with AI models.

To use several backends behind a single ``Platform`` and route model invocations automatically,
see `Providers and Multi-Provider Platforms`_.

Models
------

The component provides a model base class :class:`Symfony\\AI\\Platform\\Model` which is a combination of a model name, a set of
capabilities, and additional options. Usually, bridges to specific providers extend this base class to provide a quick
start for vendor-specific models and their capabilities.

Capabilities are a list of enum cases defined by :class:`Symfony\\AI\\Platform\\Capability`, which can be used to check if a model
supports a specific feature, like ``Capability::INPUT_AUDIO``, ``Capability::OUTPUT_IMAGE``, or ``Capability::THINKING``.

Options are additional parameters that can be passed to the model, like ``temperature`` or ``max_output_tokens``, see
`Options`_.

Model Size Variants
~~~~~~~~~~~~~~~~~~~

For catalogs based on :class:`Symfony\\AI\\Platform\\ModelCatalog\\AbstractModelCatalog`, you can specify model size
variants using a colon notation (e.g., ``ai/qwen3:32B-Q4_K_M``). If the exact model name with size variant is not found in
the catalog, the system will automatically fall back to the base model name (``ai/qwen3``) and use its capabilities while
preserving the full model name for the provider.

You can also combine size variants with query parameters::

    use Symfony\AI\Platform\Bridge\DockerModelRunner\ModelCatalog;

    $catalog = new ModelCatalog();

    // Get model with size variant
    $model = $catalog->getModel('ai/qwen3:32B-Q4_K_M');

    // Get model with size variant and query parameters
    $model = $catalog->getModel('ai/qwen3:32B-Q4_K_M?temperature=0.5&top_p=0.9');

Custom models
~~~~~~~~~~~~~

For providers like Ollama, you can use custom models (built on top of ``Modelfile``), as those models are not listed in
the default catalog. The ``ModelCatalog`` automatically queries the model information from the Ollama API::

    use Symfony\AI\Platform\Bridge\Ollama\Factory;
    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;

    $platform = Factory::createPlatform('http://127.0.0.1:11434');

    $platform->invoke('your_custom_model_name', new MessageBag(
        Message::ofUser(...)
    ));

Passing a Model Instance
~~~~~~~~~~~~~~~~~~~~~~~~

Instead of a model name string, you can hand a fully defined model instance to ``Platform::invoke()``. This
skips the catalog lookup entirely and is useful when a provider ships a model that is not (yet) part of the
shipped catalog, without registering it or replacing the catalog::

    use Symfony\AI\Platform\Bridge\OpenAi\Gpt;
    use Symfony\AI\Platform\Capability;
    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;

    $model = new Gpt('gpt-newest', [
        Capability::INPUT_MESSAGES,
        Capability::OUTPUT_TEXT,
        Capability::TOOL_CALLING,
    ], ['temperature' => 0.5]);

    $result = $platform->invoke($model, new MessageBag(Message::ofUser(...)));

.. note::

    You must pass a **bridge-specific** model subclass (e.g. ``Gpt``, ``Claude``, ``Gemini``), not the base
    :class:`Symfony\\AI\\Platform\\Model`. Model clients, result converters, and contract normalizers select
    the right implementation via the concrete class, so a bare ``Model`` instance has no client to handle it.
    The platform routes the instance to the first provider whose model clients accept it; in multi-provider
    setups where the same class is shared (e.g. OpenAI and Azure both use ``Gpt``), the first matching provider
    wins.

Supported Models & Platforms
----------------------------

* **Language Models**
  * `OpenAI's GPT`_ with `OpenAI`_, `Azure`_, `OpenRouter`_ and `Eden AI`_ as Platform
  * `Anthropic's Claude`_ with `Anthropic`_, `AWS Bedrock`_ and `Eden AI`_ as Platform
  * `Meta's Llama`_ with `Azure`_, `Ollama`_, `Replicate`_, `AWS Bedrock`_ and `OpenRouter`_ as Platform
  * `Gemini`_ with `Google`_, `Vertex AI`_, `OpenRouter`_ and `Eden AI`_ as Platform
  * `Vertex AI Gen AI`_ with `Vertex AI`_ as Platform
  * `MiniMax's Models`_ with `MiniMax`_ as Platform
  * `DeepSeek's R1`_ with `OpenRouter`_ as Platform
  * `Amazon's Nova`_ with `AWS Bedrock`_ as Platform
  * `Mistral's Mistral`_ with `Mistral`_, `OpenRouter`_ and `Eden AI`_ as Platform
  * `Albert API`_ models with `Albert`_ as Platform (French government's sovereign AI gateway)
  * Open-weight models (`gpt-oss`_, `Qwen`_, `Gemma`_) with `Bedrock Mantle`_ as Platform
  * Open-weight models like Llama, Qwen, Kimi or GLM with `Together`_ as Platform
  * `Venice's Models`_ with `Venice`_ as Platform
  * `LiteLLM`_ as unified Platform
  * Fireworks' hosted models (e.g. Kimi K2, DeepSeek V3.1) with `Fireworks`_ as Platform
* **Embeddings Models**
  * `Gemini Text Embeddings`_ with `Google`_ and `OpenRouter`_
  * `Vertex AI Text Embeddings`_ with `Vertex AI`_
  * `OpenAI's Text Embeddings`_ with `OpenAI`_, `Azure`_, `OpenRouter`_ and `Eden AI`_ as Platform
  * `Voyage's Embeddings`_ with `Voyage`_ as Platform
  * `Venice's Embeddings`_ with `Venice`_ as Platform
  * `Mistral Embed`_ with `Mistral`_ and `OpenRouter`_ as Platform
  * `Qwen`_ with `OpenRouter`_ as Platform
  * Fireworks' embedding models with `Fireworks`_ as Platform
  * BGE embedding models with `Together`_ as Platform (dedicated endpoint required)
* **Other Models**
  * `OpenAI's GPT Image`_ with `OpenAI`_ as Platform (generation and editing)
  * `OpenAI's Whisper`_ with `OpenAI`_ and `Azure`_ as Platform
  * `Mistral OCR`_ with `Mistral`_ as Platform
  * `Mistral Moderation`_ with `Mistral`_ as Platform
  * Decision models (e.g. Gemini Decision 1, GPT-6 Luna, `TypeSafe's Jev`_ or Ollama's ``nimble``) with `Gemini`_,
    `OpenAI`_, `TypeSafe`_, `Ollama`_, `OpenRouter`_ and OVHcloud as Platform,
    see :doc:`platform/decision`
  * OCR and document parsing (invoices, resumes, identity documents) with `Eden AI`_ as Platform
  * `LM Studio Catalog`_ and `HuggingFace`_ Models  with `LM Studio`_ as Platform.
  * All models provided by `HuggingFace`_ can be listed with a command in the examples folder,
    and also filtered, e.g. ``php examples/huggingface/_model.php --provider=hf-inference --task=object-detection``
  * Fireworks' reranking models with `Fireworks`_ as Platform
  * Llama-Rank reranking models with `Together`_ as Platform (dedicated endpoint required)
  * `Voyage's Reranking`_ with `Voyage`_ as Platform
* **Voice Models**
  * `ElevenLabs TTS`_ with `ElevenLabs`_ as Platform
  * `ElevenLabs STT`_ with `ElevenLabs`_ as Platform
  * `Cartesia TTS`_ with `Cartesia`_ as Platform
  * `Cartesia STT`_ with `Cartesia`_ as Platform
  * `Deepgram TTS`_ with `Deepgram`_ as Platform
  * `Deepgram STT`_ with `Deepgram`_ as Platform
  * `Mistral Voxtral TTS`_ with `Mistral`_ as Platform
  * Text-to-speech and speech-to-text with `Together`_ as Platform
  * `Ollama TTS`_ with `Ollama`_ as Platform
  * `Venice TTS`_ with `Venice`_ as Platform
  * `Venice STT`_ with `Venice`_ as Platform
  * Multi-provider TTS and STT with `Eden AI`_ as Platform

  For complete Deepgram setup and usage guide (TTS + STT), see :doc:`platform/deepgram`.
* **Image/Video Models**
  * `Decart T2I`_ with `Decart`_  as Platform
  * `Decart T2V`_ with `Decart`_  as Platform
  * Image generation with `Together`_ as Platform
  * Image and video generation with `Higgsfield`_ as Platform (asynchronous, job-based)
  * `Venice T2I`_ with `Venice`_ as Platform
  * `Venice T2V`_ with `Venice`_ as Platform
  * Image generation, object detection and explicit content detection with `Eden AI`_ as Platform

  For complete Venice setup and usage guide (chat, images, audio and video), see :doc:`platform/venice`.

Generic Platforms
~~~~~~~~~~~~~~~~~

Platforms like `LiteLLM`_, `OpenRouter`_ or `Eden AI`_ provide a unified API to access multiple models from different providers.
Therefore, they rely on endpoint and contract design, that is inspired by OpenAI's original GPT API - an implicit
standard in the industry. Platforms using this de facto standard can be used with the generic bridge. The base URL
includes the API version, e.g. ``https://api.example.com/v1``, as the bridge appends ``/chat/completions`` and
``/embeddings`` to it::

    use Symfony\AI\Platform\Bridge\Generic\Factory;
    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;

    $platform = Factory::createPlatform('https://api.example.com/v1', 'sk-xxxxxx', $httpClient, $modelCatalog);

    $messages = new MessageBag(
        Message::forSystem('You are a pirate and you write funny.'),
        Message::ofUser('What is the Symfony framework?'),
    );
    $result = $platform->invoke('model-name', $messages);

    echo $result->asText();

This requires to configure a :class:`Symfony\\AI\\Platform\\Bridge\\Generic\\ModelCatalog` explicitly, using
:class:`Symfony\\AI\\Platform\\Bridge\\Generic\\CompletionsModel` or :class:`Symfony\\AI\\Platform\\Bridge\\Generic\\EmbeddingsModel`,
see `LiteLLM example`_ for more details.

Alternatively, use the :doc:`models.dev bridge <platform/models-dev>` to
auto-discover model capabilities for many providers without manually curating
model catalogs.

See :doc:`platform/model-catalogs` for keeping catalogs current, adding custom
models, or bypassing the catalog.

AWS Bedrock reaches its models through two inference engines - the SDK-based ``InvokeModel`` API
and the OpenAI- and Anthropic-compatible Mantle endpoint - each with its own factory and model
catalog. See :doc:`platform/bedrock` for the full setup and usage guide.

Eden AI pairs its OpenAI-compatible chat and embeddings endpoints with expert models for OCR,
document parsing, speech and images, which are addressed as ``feature/subfeature/provider``.
See :doc:`platform/edenai` for the full setup and usage guide.

Hugging Face routes chat completion and other tasks to its own inference service or to
third-party inference providers. See :doc:`platform/huggingface` for the full setup and
usage guide, including tool calling.

Perplexity's Agent API grounds answers in real-time web search, through presets or the models of
several providers. See :doc:`platform/perplexity` for the full setup and usage guide.

Providers and Multi-Provider Platforms
--------------------------------------

A :class:`Symfony\\AI\\Platform\\Platform` is a router over one or more
:class:`Symfony\\AI\\Platform\\ProviderInterface` instances. A provider encapsulates
everything needed to talk to a single inference backend (model clients, result
converters, contract, model catalog). The standalone ``Factory::createPlatform()``
method is a convenience that wraps a single provider in a ``Platform``.

For multi-provider setups, build the platform manually from multiple providers.
The :class:`Symfony\\AI\\Platform\\ModelRouter\\CatalogBasedModelRouter` (the default)
routes each invocation to the first provider whose catalog knows the requested model::

    use Symfony\AI\Platform\Bridge\Anthropic\Factory as AnthropicFactory;
    use Symfony\AI\Platform\Bridge\OpenAi\Factory as OpenAiFactory;
    use Symfony\AI\Platform\Platform;

    $platform = new Platform([
        OpenAiFactory::createProvider(apiKey: env('OPENAI_API_KEY')),
        AnthropicFactory::createProvider(apiKey: env('ANTHROPIC_API_KEY')),
    ]);

    $platform->invoke('gpt-4o', $messages);             // → OpenAI
    $platform->invoke('claude-sonnet-4-6', $messages);  // → Anthropic

Provider instances also support an optional ``$name`` parameter for connection-level
identity, useful when running several instances of the same bridge (e.g. one OpenAI
connection per region)::

    OpenAiFactory::createProvider(apiKey: env('OPENAI_EU_KEY'), name: 'openai-eu');
    OpenAiFactory::createProvider(apiKey: env('OPENAI_US_KEY'), name: 'openai-us');

Custom Routing Strategies
~~~~~~~~~~~~~~~~~~~~~~~~~

Custom routing strategies (load balancing, model-pattern matching, input-based
selection) are implemented as :class:`Symfony\\AI\\Platform\\ModelRouterInterface`
implementations passed as the second ``Platform`` constructor argument.

A router receives the requested model, the available providers, and the invocation
input and options. It answers with a
:class:`Symfony\\AI\\Platform\\ModelRouter\\RoutingDecision`, which names the provider
serving the request and — optionally — a model and options replacing the requested
ones. Leaving the model or options at ``null`` keeps the requested values, so a router
that only dispatches between providers never has to think about either::

    use Symfony\AI\Platform\ModelRouter\RoutingDecision;
    use Symfony\AI\Platform\ModelRouterInterface;

    final class VisionModelRouter implements ModelRouterInterface
    {
        public function __construct(
            private readonly ModelRouterInterface $fallback = new CatalogBasedModelRouter(),
        ) {
        }

        public function resolve(string|Model $model, iterable $providers, array|string|object $input, array $options = []): RoutingDecision
        {
            if (!$input instanceof MessageBag || !$input->containsImage()) {
                return $this->fallback->resolve($model, $providers, $input, $options);
            }

            $decision = $this->fallback->resolve('claude-sonnet-4-6', $providers, $input, $options);

            return new RoutingDecision($decision->getProvider(), 'claude-sonnet-4-6', reason: 'image detected');
        }
    }

Because :class:`Symfony\\AI\\Platform\\ModelRouter\\CatalogBasedModelRouter` never
replaces the model, it works as the terminal resolver that model-selecting routers
delegate to: they decide *which* model, and hand the "who serves it" question back to
the default router instead of reimplementing catalog lookup.

The selected model may be a name or a fully defined
:class:`Symfony\\AI\\Platform\\Model`. A name is resolved through the chosen provider's
model catalog; a ``Model`` instance bypasses the catalog and carries its own options,
which lets a router tune options per routing decision::

    return new RoutingDecision(
        $decision->getProvider(),
        new Model('gpt-4o', options: ['temperature' => 0.2]),
        reason: 'deterministic answer requested',
    );

Because providers and models differ in the options they understand, a decision that
redirects a request may also have to rewrite the invocation options — renaming an
option for the selected provider, or dropping one the selected model does not
support::

    unset($options['seed']); // not supported by the selected provider

    return new RoutingDecision($decision->getProvider(), 'claude-sonnet-4-6', $options, 'image detected');

Routing runs for every invocation, including those made with a ``Model`` instance, so a
custom router sees all traffic through the platform.

.. note::

    A router that names a provider unable to serve the selected model causes a
    :class:`Symfony\\AI\\Platform\\Exception\\ModelNotFoundException` at invocation time.
    Delegating to the default router (as above) resolves the provider from the model and
    avoids constructing such a decision by hand.

See `High Availability`_ for a router that falls back to other providers and models.

Routing Events
~~~~~~~~~~~~~~

Before resolving a model to a provider, ``Platform`` dispatches a
:class:`Symfony\\AI\\Platform\\Event\\ModelRoutingEvent`. Listeners can modify the
model, input, or options, or short-circuit routing entirely by setting a
provider directly::

    use Symfony\AI\Platform\Event\ModelRoutingEvent;

    $eventDispatcher->addListener(ModelRoutingEvent::class, function (ModelRoutingEvent $event) use ($customProvider) {
        if ('priority-model' === $event->getModel()) {
            $event->setProvider($customProvider);  // skip router, use this provider
        }
    });

``getModel()`` returns the requested model name, or a :class:`Symfony\\AI\\Platform\\Model`
instance when the caller passed one to ``invoke()``. Listeners that match on the model
name should account for both.

Listeners and routers overlap in power — both can change the model, the options,
or the provider — so use them for different jobs: a listener observes or adjusts
an invocation *before* routing (pinning a provider behind a feature flag,
rewriting input, overriding in tests), while the router *is* the routing strategy
that answers which provider and model serve every request. As a rule of thumb:
logic that decides between providers or models belongs in a
:class:`Symfony\\AI\\Platform\\ModelRouterInterface` implementation; logic that
tweaks a request on its way there belongs in a listener. If a listener starts
iterating providers, it wants to be a router.

Provider-level events (:class:`Symfony\\AI\\Platform\\Event\\InvocationEvent` and
:class:`Symfony\\AI\\Platform\\Event\\ResultEvent`) still fire inside the selected
provider for per-invocation concerns. They name the provider serving the call through
``getProvider()``, as the result conversion events below do. On ``ModelRoutingEvent``,
which fires before routing, ``getProvider()`` only returns a provider pinned by a listener.

Result Conversion Events
~~~~~~~~~~~~~~~~~~~~~~~~

``ResultEvent`` fires when the deferred result *object* is created, before the raw
result is converted. Because :class:`Symfony\\AI\\Platform\\Result\\DeferredResult` is
lazy, the actual result is only available later. To act on the resolved result, listen
to :class:`Symfony\\AI\\Platform\\Event\\ResultConvertedEvent`, which is dispatched once
the result has been converted (and :class:`Symfony\\AI\\Platform\\Event\\ResultErrorEvent`
when conversion fails)::

    use Symfony\AI\Platform\Event\ResultConvertedEvent;
    use Symfony\AI\Platform\Event\ResultErrorEvent;

    $eventDispatcher->addListener(ResultConvertedEvent::class, function (ResultConvertedEvent $event) {
        // $event->getResult() is the resolved result; a listener may replace it via setResult()
    });

    $eventDispatcher->addListener(ResultErrorEvent::class, function (ResultErrorEvent $event) {
        // $event->getError() carries the conversion exception (still rethrown to the caller)
    });

A listener exception from ``ResultConvertedEvent`` propagates to the caller and does
not trigger ``ResultErrorEvent``, which fires only when the conversion itself fails.

For a streamed result, ``ResultConvertedEvent`` fires when the stream result is created,
not when it is fully consumed.

Options
-------

The third parameter of the :method:`Symfony\\AI\\Platform\\PlatformInterface::invoke`
method is an array of options. The :class:`Symfony\\AI\\Platform\\PlatformOptions`
class lists the options the platform knows. They work the same way on every platform:

* ``PlatformOptions::MAX_OUTPUT_TOKENS`` and ``PlatformOptions::TEMPERATURE`` set
  parameters of the model. Each bridge sends them as the field its provider expects, for
  example ``max_tokens`` for Anthropic or ``maxOutputTokens`` for Gemini. A bridge that
  does not translate an option ignores it.
* ``PlatformOptions::LANGUAGE`` sets the language of the input, as an ISO 639-1 code like
  ``en``: the audio for speech to text, the speech for text to speech, or the document for
  the OCR models of Eden AI. ElevenLabs, for example, receives it as ``language_code``.
* ``PlatformOptions::STREAM`` and ``PlatformOptions::TOOLS`` turn on streaming and tool
  calling.
* ``PlatformOptions::RESPONSE_FORMAT`` sets the format of the result: a class or a JSON
  schema for structured output, or a format like ``mp3`` for models that return audio.
* ``PlatformOptions::QUESTIONS`` sets the questions of a decision model.
* ``PlatformOptions::HTTP_OPTIONS`` sets options of the HTTP request, see below.

All other options belong to a provider. Pass them under
``PlatformOptions::PROVIDER_OPTIONS``, and the bridge sends them as they are::

    use Symfony\AI\Platform\PlatformOptions;

    $result = $platform->invoke('claude-sonnet-4-5', $input, [
        PlatformOptions::TEMPERATURE => 0.7,
        PlatformOptions::MAX_OUTPUT_TOKENS => 1000,
        PlatformOptions::PROVIDER_OPTIONS => [
            'thinking' => ['type' => 'enabled', 'budget_tokens' => 500],
        ],
    ]);

The platform throws an
:class:`Symfony\\AI\\Platform\\Exception\\InvalidArgumentException` for any other
option on the top level. If a provider option sets the same field as a platform option,
like ``max_tokens`` and ``PlatformOptions::MAX_OUTPUT_TOKENS`` for Anthropic, the
provider option wins. Lists are combined instead: ``tools`` in the provider options are
sent in addition to the ones of ``PlatformOptions::TOOLS``.

The options in the name of a model, like ``gpt-4o-mini?temperature=0.7&service_tier=flex``,
don't need this structure: the platform options stay on the top level, and the others
become provider options. The options you pass to ``invoke()`` are merged with them,
including the provider options.

.. note::

    For the options of a provider, please refer to the documentation of its bridge.

``PlatformOptions::HTTP_OPTIONS`` sets options of the HTTP request sent to the
provider, for a single invocation::

    use Symfony\AI\Platform\PlatformOptions;

    $result = $platform->invoke('gemini-2.5-flash', $input, [
        PlatformOptions::HTTP_OPTIONS => ['max_duration' => 30],
    ]);

It accepts the options of the Symfony HttpClient, like ``timeout`` or ``max_duration``.
The options the bridge sets itself, like ``headers`` or ``auth_bearer``, cannot be
overridden, and the request payload belongs to the bridge: passing ``body`` or ``json``
is not supported. Bridges that do not call their provider over HTTP, like Amazon
Bedrock through the AWS SDK, Claude Code, Codex or TransformersPHP, ignore it. For
asynchronous jobs and batches, it only applies to the requests starting the job: the
requests of the job client polling its status and fetching its result are not affected.

Language Models and Messages
----------------------------

One central feature of the Platform component is the support for language
models and easing the interaction with them. This is supported by providing
an extensive set of data classes around the concept of messages and their content.

Messages can be of different types, most importantly :class:`Symfony\\AI\\Platform\\Message\\UserMessage`, :class:`Symfony\\AI\\Platform\\Message\\SystemMessage`, or :class:`Symfony\\AI\\Platform\\Message\\AssistantMessage`, can
have different content types, like :class:`Symfony\\AI\\Platform\\Message\\Content\\Text`, :class:`Symfony\\AI\\Platform\\Message\\Content\\Image` or :class:`Symfony\\AI\\Platform\\Message\\Content\\Audio`, and can be grouped into a :class:`Symfony\\AI\\Platform\\Message\\MessageBag`::

    use Symfony\AI\Platform\Message\Content\Image;
    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;

    // Create a message bag with a user message
    $messageBag = new MessageBag(
        Message::forSystem('You are a helpful assistant.'),
        Message::ofUser('Please describe this picture?', Image::fromFile('/path/to/image.jpg')),
    );

Message Unique IDs
~~~~~~~~~~~~~~~~~~

Each message automatically receives a unique identifier (UUID v7) upon creation.
This provides several benefits:

- **Traceability**: Track individual messages through your application
- **Time-ordered**: UUIDs are naturally sortable by creation time
- **Timestamp extraction**: Get the exact creation time from the ID
- **Database-friendly**: Sequential nature improves index performance

::

    use Symfony\AI\Platform\Message\Message;

    $message = Message::ofUser('Hello, AI!');

    // Access the unique ID
    $id = $message->getId(); // Returns Symfony\Component\Uid\Uuid instance

    // Extract creation timestamp
    $createdAt = $id->getDateTime(); // Returns \DateTimeImmutable
    echo $createdAt->format('Y-m-d H:i:s.u'); // e.g., "2025-06-29 15:30:45.123456"

    // Get string representation
    echo $id->toRfc4122(); // e.g., "01928d1f-6f2e-7123-a456-123456789abc"

Message Templates
~~~~~~~~~~~~~~~~~

Message templates allow dynamic variable substitution in messages. Both system and user messages support templates, enabling reusable message patterns with runtime variables.

String Templates
................

String templates use curly braces for variable placeholders::

    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;
    use Symfony\AI\Platform\Message\Template;

    // System message with template
    $messages = new MessageBag(
        Message::forSystem(Template::string('You are a {role} assistant.')),
        Message::ofUser('What is PHP?')
    );

    $result = $platform->invoke('gpt-4o-mini', $messages, [
        'template_vars' => ['role' => 'programming'],
    ]);

User messages also support templates::

    $messages = new MessageBag(
        Message::forSystem('You are a helpful assistant.'),
        Message::ofUser(Template::string('Tell me about {topic}'))
    );

    $result = $platform->invoke('gpt-4o-mini', $messages, [
        'template_vars' => ['topic' => 'PHP'],
    ]);

Multiple messages can use the same variable set::

    $messages = new MessageBag(
        Message::forSystem(Template::string('You are a {domain} assistant.')),
        Message::ofUser(Template::string('Calculate {operation}'))
    );

    $result = $platform->invoke('gpt-4o-mini', $messages, [
        'template_vars' => [
            'domain' => 'math',
            'operation' => '2 + 2',
        ],
    ]);

Object Variables
................

Template variables are not restricted to scalar values - objects can be passed as
well. They are normalized into an array first, and since the string renderer
flattens nested arrays into dot-paths, the object's properties are addressable
with dotted placeholders::

    $messages = new MessageBag(
        Message::forSystem('You are a product copywriter.'),
        Message::ofUser(Template::string('Write a teaser for {product.name}, priced at {product.price} EUR.'))
    );

    $result = $platform->invoke('gpt-4o-mini', $messages, [
        'template_vars' => ['product' => $product],
    ]);

By default, every property the normalizer can read ends up in the prompt. To
control which ones are exposed - for example to keep internal fields out of the
prompt - pass a normalizer context via the ``template_options`` option, such as
serialization groups::

    $result = $platform->invoke('gpt-4o-mini', $messages, [
        'template_vars' => ['product' => $product],
        'template_options' => [
            'normalizer_context' => [
                'groups' => ['prompt'],
            ],
        ],
    ]);

With that context, only properties within the ``prompt`` serialization group are
normalized, and therefore only those can be referenced in the template.

.. note::

    Object variables require a normalizer, see `Setup`_ below. Objects implementing
    ``\Stringable`` are an exception: they are used as-is and not normalized.

Expression Templates
....................

For advanced use cases, expression templates provide dynamic evaluation using Symfony's Expression Language::

    $template = Template::expression('price * quantity');

.. note::

    Expression templates require the ``symfony/expression-language`` component to be installed.

Setup
.....

To use templates, register the ``TemplateRendererListener`` with your platform's event dispatcher::

    use Symfony\AI\Platform\EventListener\TemplateRendererListener;
    use Symfony\AI\Platform\Message\TemplateRenderer\StringTemplateRenderer;
    use Symfony\AI\Platform\Message\TemplateRenderer\TemplateRendererRegistry;
    use Symfony\Component\EventDispatcher\EventDispatcher;

    $eventDispatcher = new EventDispatcher();
    $rendererRegistry = new TemplateRendererRegistry([
        new StringTemplateRenderer(),
    ]);
    $templateListener = new TemplateRendererListener($rendererRegistry);
    $eventDispatcher->addSubscriber($templateListener);

    $platform = Factory::createPlatform($apiKey, eventDispatcher: $eventDispatcher);

To use objects as template variables, the listener needs a normalizer as second
argument - without it, object variables are rejected with an exception::

    use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;

    $templateListener = new TemplateRendererListener($rendererRegistry, new ObjectNormalizer());

.. note::

    When using the AI Bundle, template rendering is automatically configured and available without manual setup,
    including the ``serializer`` service as normalizer, so object variables work out of the box.

.. _platform-result-streaming:

Result Streaming
----------------

Since LLMs usually generate a result word by word, most of them also support streaming the result using Server Side
Events. Symfony AI supports that by abstracting the conversion and yielding semantic
:class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\DeltaInterface` deltas as content of the result.

The simplest way to consume a stream is ``asTextStream()``, which filters for
:class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\TextDelta` deltas only::

    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;

    // Initialize Platform and LLM

    $messages = new MessageBag(
        Message::forSystem('You are a thoughtful philosopher.'),
        Message::ofUser('What is the purpose of an ant?'),
    );
    $result = $platform->invoke($model, $messages, [
        'stream' => true, // enable streaming of response text
    ]);

    foreach ($result->asTextStream() as $delta) {
        echo $delta;
    }

If you need access to all delta types (e.g. tool calls, thinking, metadata), use
``asStream()`` instead::

    use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
    use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;

    foreach ($result->asStream() as $delta) {
        if ($delta instanceof TextDelta) {
            echo $delta;
        }

        if ($delta instanceof ToolCallComplete) {
            // handle tool calls
        }
    }

The following delta types are available:

* :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\TextDelta` -- a chunk of generated text
* :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\ThinkingStart` -- signals the start of a thinking block
* :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\ThinkingDelta` -- a chunk of model reasoning
* :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\ThinkingComplete` -- signals thinking is complete, includes accumulated thinking text and optional signature
* :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\ThinkingSignature` -- a cryptographic signature for a thinking block
* :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\CommentaryStart` -- signals the start of a commentary block, the model narrating what it is about to do
* :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\CommentaryDelta` -- a chunk of that narration
* :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\CommentaryComplete` -- signals commentary is complete, includes the accumulated narration
* :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\ToolCallStart` -- signals the start of a tool call
* :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\ToolInputDelta` -- a chunk of tool call input data
* :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\ToolCallComplete` -- signals all tool calls are complete and ready for execution
* :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\WebSearchComplete` --
  signals provider-hosted web search output is ready for replay
* :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\MetadataDelta` -- metadata associated with the stream
* :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\ChoiceDelta` -- a choice delta (e.g. multiple completions)
* :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\BinaryDelta` -- a chunk of binary data
* :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\PartialObjectDelta` -- the partially populated object of a
  streamed structured output

Thinking has the same shape for every bridge. A block starts with a ``ThinkingStart``. Its text
follows as ``ThinkingDelta`` chunks if the provider streams it. A ``ThinkingComplete`` closes the
block and carries the whole text and the signature, if the provider sent one.

Some providers leave out the start or the completion. The platform adds a
:class:`Symfony\\AI\\Platform\\Result\\Stream\\ThinkingFrameListener` to every streamed result,
which emits the missing deltas. If a stream fails while a block is open, no
``ThinkingComplete`` follows.

Tool calls follow a fixed shape across bridges: every call is announced with a
``ToolCallStart`` at the position it appears in the response, its arguments follow as
``ToolInputDelta`` chunks if the provider streams them, and one final ``ToolCallComplete``
carries all calls of the response ready for execution. The position of a ``ToolCallStart``
relative to the surrounding text and thinking deltas is what the provider generated, which
matters when the assistant message is sent back on a later turn.

.. note::

    A provider that does not identify its tool calls before they are complete only emits
    ``ToolCallComplete``. Consumers should therefore treat ``ToolCallStart`` and
    ``ToolInputDelta`` as optional, and ``ToolCallComplete`` as the authoritative one.

    Multi-candidate responses are the exception to the single terminal ``ToolCallComplete``: the
    Gemini and VertexAI bridges wrap each chunk's candidates in a ``ChoiceDelta`` that carries one
    ``ToolCallComplete`` per function call, without ``ToolCallStart``.

Stream Listeners
~~~~~~~~~~~~~~~~

A stream listener is called for every delta while a stream is read. Use it to change a stream
before your application receives it (e.g. to add, replace or remove deltas).

To create a stream listener, extend
:class:`Symfony\\AI\\Platform\\Result\\Stream\\AbstractStreamListener` and override the methods
you need::

    use Symfony\AI\Platform\Result\Stream\AbstractStreamListener;
    use Symfony\AI\Platform\Result\Stream\CompleteEvent;
    use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
    use Symfony\AI\Platform\Result\Stream\DeltaEvent;

    final class QuotingListener extends AbstractStreamListener
    {
        private bool $opened = false;

        public function onDelta(DeltaEvent $event): void
        {
            if (!$this->opened && $event->getDelta() instanceof TextDelta) {
                $this->opened = true;

                // emitted before the current delta
                $event->prepend(new TextDelta('"'));
            }
        }

        public function onComplete(CompleteEvent $event): void
        {
            if ($this->opened) {
                // emitted after the last delta of the stream
                $event->append(new TextDelta('"'));
            }
        }
    }

This listener puts the text of a response in quotes. The ``DeltaEvent`` also has an ``append()``
method to emit deltas after the current one, ``setDelta()`` to replace it and ``skipDelta()`` to
remove it.

To use the listener for one call, add it to the streamed result before you read the stream::

    $result = $platform->invoke($model, $messages, ['stream' => true]);
    $result->getResult()->addListener(new QuotingListener());

    foreach ($result->asStream() as $delta) {
        // ...
    }

To use it for every stream of your application, listen to the
:class:`Symfony\\AI\\Platform\\Event\\ResultConvertedEvent`::

    use Symfony\AI\Platform\Event\ResultConvertedEvent;
    use Symfony\AI\Platform\Result\StreamResult;

    $eventDispatcher->addListener(ResultConvertedEvent::class, function (ResultConvertedEvent $event) {
        $result = $event->getResult();

        if ($result instanceof StreamResult) {
            // each stream needs its own instance, because the listener keeps state
            $result->addListener(new QuotingListener());
        }
    });

Listeners run in the order they were added. The deltas a listener emits are passed to the
listeners added after it and to your application. The listeners added before it don't receive
them.

.. note::

    The platform adds its own listeners before yours (e.g. to frame thinking blocks and to
    collect the token usage). They don't receive the deltas your listener emits.

A stream listener runs inside the stream and changes what your application receives, so take
extra care when you write one:

* Create a new listener for every stream. A listener that keeps state, like ``$opened`` above,
  gives wrong results when two streams share it.
* Don't read the stream in a listener, for example with ``getContent()``. A stream is read once,
  so the listener takes the deltas your application is waiting for, and PHP can stop with a
  fatal error.
* An exception thrown in ``onDelta()`` stops the stream. The code that reads the stream
  receives the exception.
* The deltas you emit are part of the message that ``getAssistantMessage()`` returns. If you
  add that message to the next call, the model receives them as its own answer.

Finish Reason
~~~~~~~~~~~~~

Every bridge whose provider reports why generation stopped exposes it as the ``finish_reason``
result metadata, for both buffered and streamed results. This is what tells a complete answer
apart from one that was cut off by the output token limit::

    use Symfony\AI\Platform\FinishReason\FinishReasonCase;

    $result = $platform->invoke($model, $messages, [PlatformOptions::MAX_OUTPUT_TOKENS => 50]);

    $finishReason = $result->getMetadata()->get('finish_reason');

    if ($finishReason?->is(FinishReasonCase::LENGTH)) {
        // the answer is truncated -- continue generation or raise the limit
    }

Providers spell the reason differently, so the value is a
:class:`Symfony\\AI\\Platform\\FinishReason\\FinishReason` object that normalizes it into a
:class:`Symfony\\AI\\Platform\\FinishReason\\FinishReasonCase` while keeping the provider's own
wording available::

    $finishReason->getCase(); // FinishReasonCase::LENGTH
    $finishReason->getRaw();  // "max_tokens" on Anthropic, "MAX_TOKENS" on Gemini, "length" on OpenAI

The normalized cases are ``STOP``, ``LENGTH``, ``TOOL_CALL``, ``CONTENT_FILTER``,
``STOP_SEQUENCE`` and ``OTHER``. A provider-specific reason without an equivalent -- such as
Gemini's ``RECITATION`` -- normalizes to ``OTHER``, and ``getRaw()`` tells those apart.

The translation itself lives in the bridge, in a ``FinishReasonMapper`` next to its result converter,
the same way ``TokenUsageExtractor`` is provided per bridge. A new bridge maps its own vocabulary onto
the cases above without touching the Platform component.

.. note::

    The metadata is only set when the provider reports a reason, so guard against ``null``.
    The normalized case reflects what the provider actually reported: a provider that ends a
    tool-call turn with a plain ``stop`` surfaces as ``STOP``, not ``TOOL_CALL``.

When streaming, the reason is only known once the stream has been consumed. It is emitted as
the final ``MetadataDelta``, which ``asStream()`` promotes into the result metadata and skips
from the visible deltas::

    foreach ($result->asTextStream() as $delta) {
        echo $delta;
    }

    // available after the stream has been fully consumed
    $finishReason = $result->getMetadata()->get('finish_reason');

.. note::

    A streamed ``LENGTH`` is not surfaced by every bridge. Some providers -- Anthropic among them --
    treat a truncation at the output token limit as an error mid-stream and throw a
    :class:`Symfony\\AI\\Platform\\Exception\\MaxOutputTokensException` instead of emitting the reason,
    so the same ``max_tokens`` case that surfaces as ``LENGTH`` on a buffered result raises an exception
    when streamed. A limit reached inside a tool call throws in both modes, since a tool call with
    partial arguments is never usable. So does a limit that cuts an Anthropic response anywhere but in
    its text, for example while the model is still thinking or after a server tool like web search or
    code execution returned. A buffered result does not return the text that came before the cut then.
    Wrap the consumption loop in a ``try``/``catch`` when you need to handle truncation of a streamed
    response.

Token Usage
~~~~~~~~~~~

Every bridge whose provider reports what a call consumed exposes it as the ``token_usage``
result metadata, a :class:`Symfony\\AI\\Platform\\TokenUsage\\TokenUsageInterface`::

    $result = $platform->invoke($model, $messages);
    $result->asText();

    $usage = $result->getMetadata()->get('token_usage');

    $usage->getPromptTokens();
    $usage->getCompletionTokens();
    $usage->getModel(); // "gpt-4o-2024-08-06"

``getModel()`` reports the model the provider says consumed the tokens, which is what makes a
usage priceable: it is usually the resolved snapshot rather than the alias that was requested.
It is ``null`` when the provider does not name a model in the payload the usage was read from --
Cohere and the Vertex AI embeddings endpoint, for instance, report none.

A run that calls more than one model -- an agent embedding a query before answering it, say --
aggregates its usages into a
:class:`Symfony\\AI\\Platform\\TokenUsage\\TokenUsageAggregation`. Its ``getModel()`` answers
only when every usage agrees on a model, so price a mixed run per call instead::

    $usage = $result->getMetadata()->get('token_usage');

    $usages = $usage instanceof TokenUsageAggregation ? $usage->getTokenUsages() : [$usage];

    $cost = 0.0;
    foreach ($usages as $call) {
        $price = $pricing[$call->getModel()] ?? null;
        if (null === $price) {
            continue;
        }

        $cost += $call->getPromptTokens() / 1_000_000 * $price['input']
            + $call->getCompletionTokens() / 1_000_000 * $price['output'];
    }

.. note::

    Like the finish reason, a streamed usage is only known once the stream has been consumed, and
    it is aggregated from the usage events the provider emits along the way. The platform registers
    the :class:`Symfony\\AI\\Platform\\TokenUsage\\StreamListener` on every stream result to collect them.

Custom Tool Calls (Provider Extensions)
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Some providers report sub-calls of their own built-in tools as a ``custom_tool_call`` output
item -- not part of the official OpenAI Responses specification, but an extension some
providers use for tools they resolve entirely server-side (e.g. xAI's ``x_search`` reporting
the searches it ran as ``x_keyword_search``/``x_semantic_search`` calls). Since the provider
has already executed the call by the time it is reported, the OpenResponses bridge converts it
into a :class:`Symfony\\AI\\Platform\\Result\\CustomToolCallResult` rather than a ``ToolCall`` --
the application is not expected to answer it::

    use Symfony\AI\Platform\Result\CustomToolCallResult;
    use Symfony\AI\Platform\Result\MultiPartResult;

    $result = $platform->invoke($model, $messages);

    if ($result instanceof MultiPartResult) {
        foreach ($result->getContent() as $part) {
            if ($part instanceof CustomToolCallResult) {
                // $part->getName(), $part->getInput(), $part->getStatus()
            }
        }
    }

.. note::

    Like the other built-in server-side tool results, ``custom_tool_call`` items are only
    available on non-streamed responses.

Commentary
~~~~~~~~~~

Newer OpenAI models (``gpt-5.4`` and later) may narrate what they are about to do before using a
tool, in an assistant message of the ``commentary`` phase next to the final answer. The
OpenResponses bridge reports that narration as a
:class:`Symfony\\AI\\Platform\\Result\\CommentaryResult`, so ``asText()`` still returns the answer
alone::

    use Symfony\AI\Platform\Result\CommentaryResult;

    $result = $platform->invoke($model, $messages);

    echo $result->asText(); // the answer

    foreach ($result->asMultiPart() as $part) {
        if ($part instanceof CommentaryResult) {
            // $part->getContent(), e.g. "I'll run Python to verify it."
        }
    }

A streamed response reports it with the ``Commentary*`` deltas listed in
:ref:`Result Streaming <platform-result-streaming>`.
:method:`Symfony\\AI\\Platform\\Message\\Message::ofAssistant` keeps it as a
:class:`Symfony\\AI\\Platform\\Message\\Content\\Commentary` part, which is replayed to the model with
its phase on the next turn.

Citations
~~~~~~~~~

Bridges whose provider grounds an answer in web sources expose the URLs as ``citations``
result metadata, a deduplicated list of strings::

    $result = $platform->invoke($model, $messages);

    foreach ($result->getMetadata()->get('citations') ?? [] as $url) {
        // ...
    }

.. note::

    The metadata is only set when the provider reports citations for the response, so
    guard against ``null``.

The Perplexity bridge derives it from the web search results of the run: the first URL is
the source of the ``[1]`` (or ``[web:1]``) marker in the answer, and so on. The full results are available as
``search_results`` metadata. The OpenResponses bridge reports it too, extracted from
``url_citation`` annotations on the assistant message -- for example when a model uses a
citation-grounded built-in tool such as xAI's ``x_search``.

Streaming in a Symfony Controller
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

To stream AI responses directly to the browser, wrap the consumption loop in a
``StreamedResponse``. This sends output to the client as soon as each chunk arrives, without
buffering the entire response in memory::

    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;
    use Symfony\AI\Platform\PlatformInterface;
    use Symfony\Component\HttpFoundation\StreamedResponse;
    use Symfony\Component\Routing\Attribute\Route;

    final class ChatController
    {
        #[Route('/chat/stream', name: 'chat_stream')]
        public function stream(PlatformInterface $platform): StreamedResponse
        {
            $messages = new MessageBag(
                Message::ofUser('Tell me about Symfony.'),
            );

            $result = $platform->invoke('gpt-6-luna', $messages, [
                'stream' => true,
            ]);

            return new StreamedResponse(function () use ($result) {
                foreach ($result->asTextStream() as $text) {
                    echo $text;
                    flush();
                }
            });
        }
    }

For JSON-based streaming (useful with JavaScript frontends), use ``StreamedJsonResponse`` instead,
which formats each chunk as a JSON event that can be consumed by an ``EventSource`` or ``fetch``
reader. For more robust real-time delivery — automatic reconnection or multiplexing across
clients — an additional layer like `Mercure`_ can be used.

Code Examples
~~~~~~~~~~~~~

* `Streaming Claude`_
* `Streaming GPT`_
* `Streaming Mistral`_
* `Streaming Venice`_

Thinking / Extended Reasoning
-----------------------------

Some models support "extended thinking" or "reasoning" where the model
explicitly works through a problem step by step before producing its final
answer. This is exposed through the ``Capability::THINKING`` capability and
the streaming delta types :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\ThinkingDelta`
and :class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\ThinkingComplete`.

Enabling Thinking
~~~~~~~~~~~~~~~~~

To enable thinking, pass the ``thinking`` option when invoking the model. For
Anthropic, the option configures the thinking budget (maximum tokens the model
may use for reasoning)::

    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;

    // Initialize Anthropic Platform

    $messages = new MessageBag(
        Message::forSystem('You are a helpful math tutor.'),
        Message::ofUser('What is the sum of the first 100 prime numbers?'),
    );

    $result = $platform->invoke('claude-sonnet-4-6', $messages, [
        'stream' => true,
        PlatformOptions::PROVIDER_OPTIONS => [
            'thinking' => [
                'type' => 'enabled',
                'budget_tokens' => 10000,
            ],
        ],
    ]);

Consuming Thinking in Streams
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

When streaming, the generator yields thinking-related deltas alongside
:class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\TextDelta` and
:class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\ToolCallComplete`
deltas::

    use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
    use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
    use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;

    foreach ($result->asStream() as $delta) {
        if ($delta instanceof ThinkingDelta) {
            // Incremental reasoning chunk (not shown to the user in most UIs)
            echo '[thinking] ' . $delta->getThinking();

            continue;
        }

        if ($delta instanceof ThinkingComplete) {
            // The full thinking block is complete
            echo '[thinking done] ' . $delta->getThinking() . "\n";

            // Anthropic includes a cryptographic signature for verification
            if (null !== $delta->getSignature()) {
                // Store signature if you need to echo the thinking block
                // back in subsequent requests
            }

            continue;
        }

        if ($delta instanceof TextDelta) {
            echo $delta;
        }
    }

The ``ThinkingComplete`` delta has three methods:

* ``getThinking()`` (string): the model's accumulated reasoning text
* ``getSignature()`` (?string): a cryptographic signature (Anthropic only), required
  when echoing thinking blocks back in multi-turn conversations
* ``getType()`` (?string): the type of the reasoning entry, such as ``summary_text``
  or ``reasoning_text`` (OpenResponses only)

Multi-Turn Conversations with Thinking
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

When using thinking in multi-turn conversations, Anthropic requires that
thinking blocks from previous assistant turns be included in the conversation
history. The :class:`Symfony\\AI\\Platform\\Message\\AssistantMessage` accepts a
variadic list of :class:`Symfony\\AI\\Platform\\Message\\Content\\ContentInterface`
parts, including :class:`Symfony\\AI\\Platform\\Message\\Content\\Thinking` blocks
that carry the original reasoning text and its provider-specific signature::

    use Symfony\AI\Platform\Message\AssistantMessage;
    use Symfony\AI\Platform\Message\Content\Text;
    use Symfony\AI\Platform\Message\Content\Thinking;

    // Include the model's thinking from a previous turn
    $assistant = new AssistantMessage(
        new Thinking('Let me work through this step by step...', 'sig_abc123...'),
        new Text('The answer is 42.'),
    );

    $messages = new MessageBag(
        Message::ofUser('What is the meaning of life?'),
        $assistant,
        Message::ofUser('Can you elaborate?'),
    );

In practice you usually do not have to build the parts yourself.
:method:`Symfony\\AI\\Platform\\Message\\Message::ofAssistant` accepts strings,
content parts, and result objects, and unwraps them into the matching content
parts (including thinking blocks with their signatures). Passing the result of a
previous invocation back into the message bag is therefore a one-liner::

    use Symfony\AI\Platform\Message\Message;

    $result = $platform->invoke($model, $messages)->getResult();

    $messages = $messages->with(Message::ofAssistant($result));

:class:`Symfony\\AI\\Platform\\Result\\MultiPartResult` is unwrapped recursively,
so a result that contains a :class:`Symfony\\AI\\Platform\\Result\\ThinkingResult`
followed by a :class:`Symfony\\AI\\Platform\\Result\\TextResult` (and any tool
calls) is replayed in the same order on the next turn.

Replaying a Streamed Turn
~~~~~~~~~~~~~~~~~~~~~~~~~

A streamed response carries the assistant turn as deltas.
:method:`Symfony\\AI\\Platform\\Message\\Message::ofAssistant` accepts a streamed result
just like a buffered one and returns the turn the provider produced - text, thinking
blocks with their signatures, and tool calls, in order::

    $result = $platform->invoke($model, $messages, ['stream' => true])->getResult();
    \assert($result instanceof StreamResult);

    foreach ($result->getContent() as $delta) {
        echo $delta;
    }

    $messages = $messages->with(Message::ofAssistant($result));

The turn is collected while the stream is read;
:method:`Symfony\\AI\\Platform\\Result\\StreamResult::getAssistantMessage` returns it
directly, draining a stream that was never iterated.
:class:`Symfony\\AI\\Platform\\Result\\Stream\\AssistantMessageStreamListener` performs
the reassembly and can be used on its own.

.. caution::

    Read the turn *after* the deltas, as above. A stream is read once, so asking for the
    turn first drains it and the deltas never reach the loop that follows.

Checking for Thinking Support
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

You can check if a model supports thinking before enabling it::

    use Symfony\AI\Platform\Capability;

    $model = $catalog->getModel('claude-sonnet-4-6');

    if ($model->supports(Capability::THINKING)) {
        $options['thinking'] = ['type' => 'enabled', 'budget_tokens' => 10000];
    }

Prompt Caching (Anthropic)
--------------------------

Anthropic supports `prompt caching`_, which can significantly reduce costs and
latency for repeated prompts. Symfony AI automatically enables prompt caching
when using the Anthropic bridge by annotating the most cacheable regions of the
request with ``cache_control`` markers: the system prompt, the last tool
definition, and the last two user messages. The system prompt is typically the
largest and most stable region, making it the most effective caching target.

The caching behavior is configured via the ``cacheRetention`` parameter on the
:class:`Symfony\\AI\\Platform\\Bridge\\Anthropic\\ModelClient`::

    use Symfony\AI\Platform\Bridge\Anthropic\Factory;

    // Using the Factory (defaults to 'short')
    $platform = Factory::createPlatform($apiKey);

    // Explicitly setting the cache retention
    $platform = Factory::createPlatform($apiKey, cacheRetention: 'long');

    // Disabling prompt caching
    $platform = Factory::createPlatform($apiKey, cacheRetention: 'none');

Supported values:

* ``short`` (default): 5-minute cache window using Anthropic's ephemeral TTL
* ``long``: 1-hour cache window (only available on ``api.anthropic.com``)
* ``none``: disables prompt caching entirely

.. note::

    OpenAI caches prompt prefixes automatically without any configuration needed.

.. _`prompt caching`: https://docs.anthropic.com/en/docs/build-with-claude/prompt-caching

Image Processing
----------------

Some LLMs also support images as input, which Symfony AI supports as content
type within the :class:`Symfony\\AI\\Platform\\Message\\UserMessage`::

    use Symfony\AI\Platform\Message\Content\Image;
    use Symfony\AI\Platform\Message\Content\ImageUrl;
    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;

    // Initialize Platform, LLM & agent

    $messages = new MessageBag(
        Message::forSystem('You are an image analyzer bot that helps identify the content of images.'),
        Message::ofUser(
            'Describe the image as a comedian would do it.',
            Image::fromFile(dirname(__DIR__).'/tests/fixtures/image.jpg'), // Path to an image file
            Image::fromDataUrl('data:image/png;base64,...'), // Data URL of an image
            new ImageUrl('https://foo.com/bar.png'), // URL to an image
        ),
    );
    $result = $agent->call($messages);

Code Examples
~~~~~~~~~~~~~

* `Binary Image Input with GPT`_
* `Image URL Input with GPT`_

Document Processing
-------------------

Models that support document understanding can receive PDF files through the
:class:`Symfony\\AI\\Platform\\Message\\Content\\Document` content type within a
:class:`Symfony\\AI\\Platform\\Message\\UserMessage`. This is useful for extracting
information, summarizing content, or answering questions about a document::

    use Symfony\AI\Platform\Message\Content\Document;
    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;

    // Initialize Platform, LLM & agent

    $messages = new MessageBag(
        Message::ofUser(
            'Summarize the key points of this document.',
            Document::fromFile('/path/to/report.pdf'), // Path to a PDF file
        ),
    );
    $result = $platform->invoke('gpt-6-luna', $messages);

Code Examples
~~~~~~~~~~~~~

* `PDF Input with GPT`_
* `PDF Input with Claude`_

.. _platform-asynchronous-jobs:

Asynchronous Jobs
-----------------

Some work cannot be answered in the same request it was asked for: video generation runs for minutes,
and several providers offer asynchronous or batch endpoints that accept a request now and produce the
result later. Those providers answer the invocation with a job identifier, so ``invoke()`` returns a
:class:`Symfony\\AI\\Platform\\Result\\JobResult` whose content is a
:class:`Symfony\\AI\\Platform\\Job\\JobHandle`::

    use Symfony\AI\Platform\Message\Content\Text;

    $handle = $platform->invoke('MiniMax-Hailuo-02', new Text('A cat playing the piano'), [
        PlatformOptions::PROVIDER_OPTIONS => [
            'duration' => 6,
        ],
    ])->asJob();

The handle holds no connection and no client, only what is needed to ask the provider about that job
again, so it can be stored and picked up somewhere else entirely::

    use Symfony\AI\Platform\Job\JobHandle;
    use Symfony\AI\Platform\Job\JobStateCase;

    // in the process that started the job
    $jobId = $handle->getId();
    $repository->save($jobId, $handle->toString());

    // in a worker, possibly much later
    $handle = JobHandle::fromString($repository->load($jobId));

    if ($jobClient->getStatus($handle)->is(JobStateCase::SUCCEEDED)) {
        $result = $jobClient->getResult($handle);
    }

:method:`Symfony\\AI\\Platform\\Job\\JobHandle::toString` and its ``fromString`` counterpart cover
storage that holds a single column; ``toArray()``/``fromArray()`` cover the structured case, and the
handle is ``JsonSerializable`` so it also drops straight into a Messenger message. Note that the job
identifier is the provider's, so an application storing handles of several providers keys them by
provider and id rather than by id alone.

The client resolving a job comes from the bridge that started it, so a process that only resolves
jobs needs neither a provider nor a platform::

    use Symfony\AI\Platform\Bridge\MiniMax\Factory;

    $jobClient = Factory::createJobClient($apiKey);

.. note::

    Only bridges whose provider works this way return a ``JobResult``; everything else answers
    synchronously. These bridges are:

    * Eden AI, for speech-to-text jobs that are still running when the provider answers
    * MiniMax, for video generation and asynchronous speech synthesis
    * Higgsfield, for every image and video generation
    * Venice, for video generation
    * Replicate, for every prediction
    * OpenAI, Gemini and Mistral, for batch requests

.. _platform-job-runner:

Waiting for a Job
~~~~~~~~~~~~~~~~~

:method:`Symfony\\AI\\Platform\\Job\\JobClientInterface::getStatus` sends one request and returns
the current state of the job. To wait until the job is done, use the
:class:`Symfony\\AI\\Platform\\Job\\JobRunner`. It checks the state of the job at regular intervals
and returns the result when the job succeeds::

    use Symfony\AI\Platform\Job\JobRunner;

    $runner = new JobRunner();

    // waits as long and checks as often as the bridge defines for this job
    // (if the bridge defines nothing: 120 seconds, one check per second)
    $result = $runner->wait($jobClient, $handle);

    $result->asFile('video.mp4');

The runner returns a :class:`Symfony\\AI\\Platform\\Result\\DeferredResult`, the same class that
``invoke()`` returns. You read it with the same methods (e.g. ``asText()`` or ``asFile()``).

The bridge stores on the handle how long the job usually takes and how often to check it. For
example, MiniMax video generation takes several minutes, while speech synthesis takes a few
seconds. Pass your own limits when you can't wait that long, for example inside a web request::

    // stop waiting after 5 seconds
    $result = $runner->wait($jobClient, $handle, maxDuration: 5);

    // check the state every half second
    $result = $runner->wait($jobClient, $handle, pollInterval: 0.5);

    // send at most 3 status requests (e.g. because of a rate limit)
    $result = $runner->wait($jobClient, $handle, maxPolls: 3);

``maxDuration`` counts real time, including the time each status request takes. When you set
both ``maxDuration`` and ``maxPolls``, the runner stops at the first limit it reaches.

To apply the same limits to every job, pass them to the constructor of the runner. The values you
pass to ``wait()`` take priority over the values of the constructor, and both take priority over
the values of the handle.

When the job doesn't end with a result, the runner throws an exception::

    use Symfony\AI\Platform\Exception\JobFailedException;
    use Symfony\AI\Platform\Exception\JobTimeoutException;

    try {
        $result = $runner->wait($jobClient, $handle, maxDuration: 5);
    } catch (JobTimeoutException $exception) {
        // a limit was reached, but the job is still running: keep the handle and wait again later
        $repository->save($handle->getId(), $handle->toString());
    } catch (JobFailedException $exception) {
        // the job ended without a result (e.g. it failed or expired);
        // $exception->getStatus() returns its final state
        $logger->error($exception->getMessage());
    }

The message of the ``JobTimeoutException`` says which limit was reached. If the job client can't
handle the job (e.g. because another provider started it), the runner throws an
``InvalidArgumentException`` before it sends any request.

A request of the job client can also fail, e.g. because the connection is lost. The job client and the
runner then throw the same exceptions as a call to a model, see :ref:`platform-error-handling`. The job
may still be running, so keep the handle. For a batch, this can also happen while you iterate over the
items.

Each bridge converts the states of its provider to a :class:`Symfony\\AI\\Platform\\Job\\JobStateCase`
(e.g. ``RUNNING`` or ``SUCCEEDED``). :method:`Symfony\\AI\\Platform\\Job\\JobStatus::getRaw` returns
the original state of the provider. A state that the bridge doesn't know becomes ``UNKNOWN``, and
the runner keeps waiting.

Waiting for Jobs in a Symfony Application
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The AI Bundle registers a runner as the ``ai.platform.job_runner`` service. You can autowire it
with the ``JobRunner`` type. It uses the clock of your application and has no limits of its own,
so each job uses the values of its bridge.

Each platform that supports jobs also registers its job client as the
``ai.platform.job_client.<name>`` service. To autowire it, type the argument with
:class:`Symfony\\AI\\Platform\\Job\\JobClientInterface` and give it the name of the platform
(e.g. ``$minimax``)::

    use Symfony\AI\Platform\Job\JobClientInterface;
    use Symfony\AI\Platform\Job\JobHandle;
    use Symfony\AI\Platform\Job\JobRunner;

    final class VideoJobHandler
    {
        public function __construct(
            private JobRunner $jobRunner,
            private JobClientInterface $minimax,
        ) {
        }

        public function __invoke(JobHandle $handle): void
        {
            $result = $this->jobRunner->wait($this->minimax, $handle);

            // ...
        }
    }

If your application handles jobs of several providers, get the job client from a service locator.
All job clients have the ``ai.platform.job_client`` tag.
:method:`Symfony\\AI\\Platform\\Job\\JobHandle::getProvider` returns the name of the platform that
started the job, which is also the key of its job client in the locator::

    use Psr\Container\ContainerInterface;
    use Symfony\AI\Platform\Job\JobHandle;
    use Symfony\AI\Platform\Job\JobRunner;
    use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

    final class JobHandler
    {
        public function __construct(
            #[AutowireLocator('ai.platform.job_client', indexAttribute: 'key')]
            private ContainerInterface $jobClients,
            private JobRunner $jobRunner,
        ) {
        }

        public function __invoke(JobHandle $handle): void
        {
            // getProvider() returns null if the bridge didn't store a provider name
            $provider = $handle->getProvider() ?? throw new \InvalidArgumentException('The job handle has no provider.');

            $this->jobRunner->wait($this->jobClients->get($provider), $handle);
        }
    }

Batch Requests
~~~~~~~~~~~~~~

Providers charge about half as much for work they may schedule at their own convenience. Such a
batch is an asynchronous job carrying many requests, so an invocation asking for one is given many
inputs, keyed by the identifier each result is reported back under::

    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;

    $handle = $platform->invoke('gpt-4o-mini', [
        'capital-fr' => new MessageBag(Message::ofUser('What is the capital of France?')),
        'capital-de' => new MessageBag(Message::ofUser('What is the capital of Germany?')),
    ], ['max_output_tokens' => 50, PlatformOptions::PROVIDER_OPTIONS => ['batch' => true]])->asJob();

Every input becomes the request it would have been on its own. The keys are yours: a batch comes
back as an unordered file hours later, and the identifier is the only thing tying a result to the
request it came from.

A finished batch is a :class:`Symfony\\AI\\Platform\\Result\\BatchResult`, one
:class:`Symfony\\AI\\Platform\\Result\\BatchItem` per request, read from the download as they
are iterated - so the traversal is one-shot. Requests succeed and fail individually, and an item
without a result says why: one the batch never sent, because it was canceled or expired, cost
nothing and can be submitted again, where one that errored has to be fixed first::

    use Symfony\AI\Platform\Result\BatchItemCase;

    foreach ($jobClient->getResult($handle)->getContent() as $item) {
        if ($item->isSuccess()) {
            echo $item->getId().': '.$item->getResult()->asText();
        } elseif ($item->is(BatchItemCase::CANCELED, BatchItemCase::EXPIRED)) {
            $queue->resubmit($item->getId());
        }
    }

The result is fetched from the client rather than from a ``JobRunner`` here, because a canceled or
expired batch is terminal without having succeeded: the runner reports it as a
:class:`Symfony\\AI\\Platform\\Exception\\JobFailedException`, where an OpenAI or Mistral client
still hands out the requests it did get through. An expired Gemini batch has no results, so
``getResult()`` throws that exception too. On top of the interface, the OpenAI, Gemini and Mistral
clients report a batch's progress in one request and cancel one that is no longer worth finishing.

.. warning::

    An OpenAI batch handle states the 24 hour window of the batch and one poll per minute, a Mistral
    one the same 24 hours and two polls per minute, a Gemini one 48 hours. Without a ``maxDuration``,
    ``JobRunner::wait()`` blocks for that long, so never call it for a batch in a web request.

A successful item holds the ordinary result a synchronous invocation would have produced, except for
structured output: the schema is sent with every request, but deserializing an answer happens when an
invocation's result is converted, and a batch invocation's result is its handle - so an item holds
the JSON as text, for the caller to deserialize and validate.

.. note::

    OpenAI decides per endpoint, not per model, which requests may be batched. A model its Responses
    endpoint does not accept in a batch is rejected when the batch is created.

Gemini takes batches the same way, through ``Symfony\AI\Platform\Bridge\Gemini\Factory::createJobClient()``.
The inputs are sent inline, so a batch is limited to about 20MB of requests, and one not finished
within 48 hours expires. A batch sends its response
format as ``responseSchema``, as Gemini ignores ``responseJsonSchema`` there, so only the OpenAPI
subset of JSON Schema is enforced.

.. note::

    Mistral validates every request when the batch is submitted. An invalid one fails the invocation
    with a :class:`Symfony\\AI\\Platform\\Exception\\BadRequestException` naming its identifier, and no
    batch is created. Its client reports every item as succeeded or errored, never as canceled or
    expired.

Code Examples
~~~~~~~~~~~~~

* `Asynchronous Video Generation with MiniMax`_
* `Resuming a MiniMax Video Job`_
* `Asynchronous Image Generation with Higgsfield`_
* `Asynchronous Video Generation with Venice`_
* `Asynchronous Text Generation with Replicate`_
* `Batch Requests with GPT`_
* `Batch Requests with Gemini`_
* `Batch Requests with Mistral`_

Audio Processing
----------------

Similar to images, some LLMs also support audio as input, which is just another content type within the
:class:`Symfony\\AI\\Platform\\Message\\UserMessage`::

    use Symfony\AI\Platform\Message\Content\Audio;
    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;

    // Initialize Platform, LLM & agent

    $messages = new MessageBag(
        Message::ofUser(
            'What is this recording about?',
            Audio::fromFile('/path/audio.mp3'), // Path to an audio file
        ),
    );
    $result = $agent->call($messages);

Code Examples
~~~~~~~~~~~~~

* `Audio Input with GPT`_

Text-to-Speech
--------------

Beyond consuming audio, some models can generate audio from text. Pass a plain
string as input and configure the voice and instructions through options. The
result exposes the generated audio as binary data, which can be written to a file::

    use Symfony\AI\Platform\Bridge\OpenAi\TextToSpeech\Voice;

    // Initialize Platform

    $result = $platform->invoke('gpt-4o-mini-tts', 'Welcome to Symfony AI!', [
        PlatformOptions::PROVIDER_OPTIONS => [
            'voice' => Voice::CORAL,
            'instructions' => 'Speak in a cheerful and positive tone.',
        ],
    ]);

    // Write the audio binary to a file
    file_put_contents('output.mp3', $result->asBinary());

Mistral's Voxtral models use the dedicated ``/v1/audio/speech`` endpoint. Select a preset or
saved voice with the ``voice`` option, or clone a voice for a single request by passing a
base64-encoded MP3 or WAV clip as ``ref_audio``. The ``response_format`` option accepts ``mp3``
(default), ``wav``, ``flac``, ``opus`` and ``pcm``::

    use Symfony\AI\Platform\Bridge\Mistral\Factory;
    use Symfony\AI\Platform\Bridge\Mistral\TextToSpeech\Format;

    $platform = Factory::createPlatform($apiKey);

    $result = $platform->invoke('voxtral-mini-tts-3-0', 'Welcome to Symfony AI!', [
        'response_format' => Format::WAV,
        PlatformOptions::PROVIDER_OPTIONS => [
            'voice' => 'gb_jane_neutral',
        ],
    ]);

    file_put_contents('output.wav', $result->asBinary());

Code Examples
~~~~~~~~~~~~~

* `Audio Output with GPT`_
* `Ollama Text-to-Speech`_
* `Text-to-Speech with Mistral`_

Speech-to-Text
--------------

Some models can transcribe audio into text. Pass an
:class:`Symfony\\AI\\Platform\\Message\\Content\\Audio` as input and read the transcript
through ``asText()``::

    use Symfony\AI\Platform\Bridge\ElevenLabs\Factory;
    use Symfony\AI\Platform\Message\Content\Audio;

    // Initialize Platform

    $result = $platform->invoke(
        model: 'scribe_v2',
        input: Audio::fromFile('/path/audio.mp3'),
    );

    echo $result->asText(); // "Hello there"

ElevenLabs Scribe accepts provider-specific options that are forwarded to the
``/v1/speech-to-text`` request, such as ``language_code``, ``diarize``,
``num_speakers``, ``timestamps_granularity``, ``keyterms``,
``secondary_language_codes`` and ``additional_formats``. When
``additional_formats`` is requested, the result is exposed as a structured
:class:`Symfony\\AI\\Platform\\Bridge\\ElevenLabs\\Result\\Transcript` object through
``asObject()`` instead of a plain text result::

    $result = $platform->invoke(
        model: 'scribe_v2',
        input: Audio::fromFile('/path/audio.mp3'),
        options: [
            PlatformOptions::PROVIDER_OPTIONS => [
                'language_code' => 'en',
                'diarize' => true,
                'timestamps_granularity' => 'word',
                'additional_formats' => [
                    ['format' => 'srt', 'include_timestamps' => true],
                ],
            ],
        ],
    );

    echo $result->asObject()->getText(); // the plain transcript
    echo $result->asObject()->asSubRipText(); // the SRT subtitles
    echo $result->asObject()->getAdditionalFormat('srt'); // the SRT subtitles

Mistral's Voxtral models transcribe through the dedicated ``/v1/audio/transcriptions`` endpoint when
the model is passed as :class:`Symfony\\AI\\Platform\\Bridge\\Mistral\\SpeechToText`. Set the ``verbose``
option to get a :class:`Symfony\\AI\\Platform\\Bridge\\Mistral\\SpeechToText\\Result\\Transcript` with
timestamped segments instead of a plain text result, and add ``diarize`` to tell the speakers apart::

    use Symfony\AI\Platform\Bridge\Mistral\SpeechToText;
    use Symfony\AI\Platform\PlatformOptions;

    $result = $platform->invoke(
        model: new SpeechToText('voxtral-mini-transcribe-3'),
        input: Audio::fromFile('/path/podcast.mp3'),
        options: [
            PlatformOptions::PROVIDER_OPTIONS => [
                'verbose' => true,
                'diarize' => true,
            ],
        ],
    );

    foreach ($result->asObject()->getSegments() as $segment) {
        echo $segment->getSpeakerId().': '.$segment->getText();
    }

Mistral only reports the language of the audio, available through ``getLanguage()``, when the
``return_language`` option is set. It can't be combined with ``language``.

Code Examples
~~~~~~~~~~~~~

* `ElevenLabs Speech-to-Text with SRT`_
* `Mistral Speech-to-Text with speakers`_

Document OCR
------------

Mistral's ``mistral-ocr-latest`` model uses a dedicated ``/v1/ocr`` endpoint that extracts text
(as markdown), layout images and per-page annotations from a document or image. Unlike chat
completions, it is invoked with a single document content object - a
:class:`Symfony\\AI\\Platform\\Message\\Content\\DocumentUrl`,
:class:`Symfony\\AI\\Platform\\Message\\Content\\Document` (binary PDF) or
:class:`Symfony\\AI\\Platform\\Message\\Content\\ImageUrl` - and returns a typed
:class:`Symfony\\AI\\Platform\\Bridge\\Mistral\\Ocr\\Result\\OcrResult`::

    use Symfony\AI\Platform\Bridge\Mistral\Factory;
    use Symfony\AI\Platform\Bridge\Mistral\Ocr\Result\OcrResult;
    use Symfony\AI\Platform\Message\Content\DocumentUrl;

    $platform = Factory::createPlatform($apiKey);

    $result = $platform->invoke('mistral-ocr-latest', new DocumentUrl('https://example.com/document.pdf'));

    $ocr = $result->asObject();
    \assert($ocr instanceof OcrResult);

    echo $ocr->getMarkdown();

The result exposes every ``Page`` with its markdown, dimensions, extracted layout images
(with bounding boxes) and optional annotations.

Eden AI also exposes OCR and document parsing (invoices, resumes, identity documents) from
multiple providers. See :doc:`platform/edenai`.

Code Examples
~~~~~~~~~~~~~

* `OCR with Mistral (URL)`_
* `OCR with Mistral (binary)`_

Moderation
----------

Mistral's ``mistral-moderation-latest`` model tells whether a text falls into categories such
as hate, violence, self-harm, personal data or jailbreaking. A string or a list of strings is
sent to the ``/v1/moderations`` endpoint, a
:class:`Symfony\\AI\\Platform\\Message\\MessageBag` or a list of them to
``/v1/chat/moderations``, which classifies the last message of each conversation in the
context of the previous ones. Both return a typed
:class:`Symfony\\AI\\Platform\\Bridge\\Mistral\\Moderation\\Result\\ModerationResult`::

    use Symfony\AI\Platform\Bridge\Mistral\Factory;
    use Symfony\AI\Platform\Bridge\Mistral\Moderation\Result\ModerationResult;

    $platform = Factory::createPlatform($apiKey);

    $result = $platform->invoke('mistral-moderation-latest', $userInput);

    $moderation = $result->asObject(ModerationResult::class);

    if ($moderation->isFlagged()) {
        echo implode(', ', $moderation->getFlaggedCategories());
    }

The result holds one ``Verdict`` per text or per conversation. A category is flagged when its
score is over the threshold Mistral set for it; read the scores of a verdict with
``getScores()`` to apply your own thresholds instead.

Code Examples
~~~~~~~~~~~~~

* `Moderation with Mistral`_

Embeddings
----------

Creating embeddings of word, sentences, or paragraphs is a typical use case around the interaction with LLMs.

The standalone usage results in a :class:`Symfony\\AI\\Platform\\Vector\\Vector` instance::

    use Symfony\AI\Platform\Bridge\OpenAi\Embeddings;

    // Initialize platform

    $vectors = $platform->invoke('text-embedding-3-small', $textInput)->asVectors();

    dump($vectors[0]->getData()); // returns something like: [0.123, -0.456, 0.789, ...]

Code Examples
~~~~~~~~~~~~~

* `Embeddings with OpenAI`_
* `Embeddings with Voyage`_
* `Multimodal embeddings with Voyage`_
* `Embeddings with Venice`_
* `Embeddings with Mistral`_

Structured Output
-----------------

A typical use-case of LLMs is to classify and extract data from unstructured sources, which is supported by some models
by features like Structured Output or providing a Response Format.

PHP Classes as Output
~~~~~~~~~~~~~~~~~~~~~

Symfony AI supports that use-case by abstracting the hustle of defining and providing schemas to the LLM and converting
the result back to PHP objects.

To achieve this, the ``Symfony\AI\Platform\StructuredOutput\PlatformSubscriber`` needs to be registered with the platform::

    use Symfony\AI\Platform\Bridge\Mistral\Factory;
    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;
    use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
    use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\MathReasoning;
    use Symfony\Component\EventDispatcher\EventDispatcher;

    $dispatcher = new EventDispatcher();
    $dispatcher->addSubscriber(new PlatformSubscriber());

    $platform = Factory::createPlatform($apiKey, eventDispatcher: $dispatcher);
    $messages = new MessageBag(
        Message::forSystem('You are a helpful math tutor. Guide the user through the solution step by step.'),
        Message::ofUser('how can I solve 8x + 7 = -23'),
    );
    $result = $platform->invoke('mistral-small-latest', $messages, ['response_format' => MathReasoning::class]);

    dump($result->asObject()); // returns an instance of `MathReasoning` class

To let static analysis tools like PHPStan or Psalm know the type of the object, pass the class to ``asObject()``.
It throws an ``UnexpectedResultTypeException`` if the structured output is not an instance of that class::

    $reasoning = $result->asObject(MathReasoning::class); // typed as `MathReasoning`

Self-Referencing Classes
~~~~~~~~~~~~~~~~~~~~~~~~

A class can reference itself, for example a category with a parent category. The schema then describes the class
once under ``$defs`` and refers to it with ``$ref``::

    final class Category
    {
        public function __construct(
            public string $name,
            public ?self $parent = null,
        ) {
        }
    }

.. note::

    Not every provider accepts such a schema. Anthropic rejects recursive schemas with an HTTP 400 error, also on
    Amazon Bedrock, and the Vertex AI bridge doesn't support ``$ref``. Use classes without self-references for these
    providers.

Array Structures as Output
~~~~~~~~~~~~~~~~~~~~~~~~~~

Also PHP array structures as ``response_format`` are supported, which also requires the event subscriber mentioned above. On
top this example uses the feature through the agent to leverage tool calling::

    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;

    // Initialize Platform, LLM and agent with processors and Clock tool

    $messages = new MessageBag(Message::ofUser('What date and time is it?'));
    $result = $agent->call($messages, ['response_format' => [
        'type' => 'json_schema',
        'json_schema' => [
            'name' => 'clock',
            'strict' => true,
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'date' => ['type' => 'string', 'description' => 'The current date in the format YYYY-MM-DD.'],
                    'time' => ['type' => 'string', 'description' => 'The current time in the format HH:MM:SS.'],
                ],
                'required' => ['date', 'time'],
                'additionalProperties' => false,
            ],
        ],
    ]]);

    dump($result->asObject()); // returns an array

Populating Existing Object Instances
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Instead of a class name, ``response_format`` also accepts an existing object
instance. The answer of the model is written to the instance, and the very same
instance is returned. This is useful for enriching database records, completing
incomplete records, or collecting data progressively across multiple invocations
using the same object.

The generated schema requires every property, so the model answers all of them and
its values replace the ones already set, unless you
:ref:`ask only for missing properties <platform-missing-properties>`. A property
excluded with the Serializer's ``#[Ignore]`` attribute is left out of the schema and
keeps its value.

Provide the object both as a ``template_vars`` entry (to give the model context
about the already known values) and as the ``response_format`` (to populate it).
This relies on the ``TemplateRendererListener`` being registered with a normalizer
so the object's properties can be rendered into the prompt template::

    use Symfony\AI\Platform\EventListener\TemplateRendererListener;
    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;
    use Symfony\AI\Platform\Message\Template;
    use Symfony\AI\Platform\Message\TemplateRenderer\StringTemplateRenderer;
    use Symfony\AI\Platform\Message\TemplateRenderer\TemplateRendererRegistry;
    use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
    use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;

    $registry = new TemplateRendererRegistry([new StringTemplateRenderer()]);
    $dispatcher->addSubscriber(new TemplateRendererListener($registry, new ObjectNormalizer()));
    $dispatcher->addSubscriber(new PlatformSubscriber());

    $city = new City(name: 'Berlin');

    $messages = new MessageBag(
        Message::ofUser(Template::string('Research missing data for: {city.name}')),
    );

    $result = $platform->invoke($model, $messages, [
        'template_vars' => ['city' => $city],
        'response_format' => $city,
    ]);

    // The same instance is returned, populated with the answer
    assert($city === $result->asObject());

To limit which properties are exposed to the model (for example to avoid leaking
internal fields), pass a normalizer context through ``template_options``, such as
serialization groups::

    $result = $platform->invoke($model, $messages, [
        'template_vars' => ['product' => $product],
        'template_options' => [
            'normalizer_context' => [
                'groups' => ['public'],
            ],
        ],
        'response_format' => $product,
    ]);

.. _platform-missing-properties:

Asking Only for Missing Properties
..................................

Set the ``missing_properties_only`` option to describe only the properties that the instance doesn't have yet. The
model doesn't repeat values you already know, and it can't change them::

    $city = new City(name: 'Berlin');

    $result = $platform->invoke($model, $messages, [
        'template_vars' => ['city' => $city],
        'response_format' => $city,
        'missing_properties_only' => true,
    ]);

    // The schema describes population, country and mayor, but not name
    assert('Berlin' === $result->asObject()->name);

A property is missing when it is uninitialized, ``null`` or an empty collection. Other values, including ``''``, ``0``
and ``false``, are not missing. Properties that can't be written after the object is created, like ``readonly`` ones, are
never described.

Nested objects follow the same rules. An object with missing properties is completed in place, and an object without
missing properties is left out of the schema. A filled collection is left out too, its items are not completed. The
nested object must be readable and writable, through a public property or a getter and a setter. If one of them is
missing, the object is not completed.

The answer is written to the instance before it is validated. When the validation fails, the invalid values stay on the
instance.

An :class:`Symfony\\AI\\Platform\\Exception\\InvalidArgumentException` is thrown before the request is sent if nothing is
missing, or if ``response_format`` is not an object.

Scoping the Schema to Serializer Groups
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Structured output and tools are often built on top of existing domain objects, where only a subset of the properties
should be exposed to the model. The :class:`Symfony\\AI\\Platform\\Contract\\JsonSchema\\Factory` accepts an optional
context on both ``buildProperties()`` and ``buildParameters()``. Its ``serializer_groups`` key scopes the generated
schema to the given Symfony Serializer groups::

    use Symfony\Component\Serializer\Attribute\Groups;

    final class Product
    {
        #[Groups(['read', 'write'])]
        public string $name = '';

        #[Groups(['write'])]
        public ?int $price = null;

        #[Groups(['read'])]
        public string $slug = '';

        public string $internalNote = '';
    }

Without a context, all properties are described, which is the default behavior::

    use Symfony\AI\Platform\Contract\JsonSchema\Factory;

    $factory = new Factory();

    $factory->buildProperties(Product::class);
    // properties: name, price, slug, internalNote

Passing ``serializer_groups`` limits the schema to the properties tagged with one of the given groups::

    $factory->buildProperties(Product::class, ['serializer_groups' => ['write']]);
    // properties: name, price

    $factory->buildProperties(Product::class, ['serializer_groups' => ['read', 'write']]);
    // properties: name, price, slug

The same context is accepted by ``buildParameters()`` for tool method arguments, and it is propagated into nested
schemas, so discriminated sub-schemas (``anyOf``) are scoped the same way.

Renaming Properties
~~~~~~~~~~~~~~~~~~~

The model sees the PHP property names by default. If the JSON keys need to follow another convention (e.g. snake
case), use the ``#[SerializedName]`` attribute of the Symfony Serializer::

    use Symfony\Component\Serializer\Attribute\SerializedName;

    final class CircuitMetadata
    {
        public function __construct(
            public int $rounds,
            #[SerializedName('rest_between_rounds')]
            public int $restBetweenRounds,
        ) {
        }
    }

The generated schema uses ``rest_between_rounds`` as the key, and the model's answer is mapped back onto
``$restBetweenRounds``. The same applies to DTOs used as tool arguments.

With ``#[SerializedPath('[timing][rest]')]`` instead, the key is nested under ``timing`` in both the schema and the
model's answer.

Validating Structured Output
~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The model fills the properties of your class, but it can still break your validation constraints. Register the
``ValidatorSubscriber`` to validate the object with the Symfony Validator component. It needs the
``symfony/validator`` package::

    use Symfony\AI\Platform\Exception\ValidationException;
    use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
    use Symfony\AI\Platform\StructuredOutput\Validator\ValidatorSubscriber;
    use Symfony\Component\EventDispatcher\EventDispatcher;

    $dispatcher = new EventDispatcher();
    $dispatcher->addSubscriber(new PlatformSubscriber());
    $dispatcher->addSubscriber(new ValidatorSubscriber());

    $platform = Factory::createPlatform($apiKey, eventDispatcher: $dispatcher);
    $result = $platform->invoke('gpt-6-luna', $messages, ['response_format' => MathReasoning::class]);

    try {
        $mathReasoning = $result->asObject();
    } catch (ValidationException $e) {
        $violations = $e->getViolations();
        // ...
    }

The object is validated when you read the result, so ``asObject()`` throws the exception. In a Symfony application,
the AI Bundle registers the subscriber for you when ``symfony/validator`` is installed.

Validation Groups
.................

By default, the constraints of the ``Default`` group are validated. Use the ``validate_response`` option to choose
other groups for one invocation::

    use Symfony\Component\Validator\Constraints\GroupSequence;

    $result = $platform->invoke('gpt-6-luna', $messages, [
        'response_format' => Invoice::class,
        // a group, a list of groups, a GroupSequence, or false to skip the validation
        'validate_response' => new GroupSequence(['Default', 'strict']),
    ]);

The option applies to streamed structured output too.

Retrying Invalid Answers
........................

A model can often fix its answer once it knows what was wrong. Use the ``validation_retries`` option to send the
violations back to the model and ask it again::

    $result = $platform->invoke('gpt-6-luna', $messages, [
        'response_format' => ProductListing::class,
        // number of new requests after a failed validation (0 by default)
        'validation_retries' => 2,
    ]);

    $productListing = $result->asObject();

For each retry, the subscriber adds the rejected answer and a message with the violations to the conversation. Then
it calls the same provider again. The token usage of the result includes all requests. If the last answer is still
invalid, ``asObject()`` throws a ``ValidationException`` with the violations of that answer.

To retry every invocation, pass the number to the subscriber::

    $dispatcher->addSubscriber(new ValidatorSubscriber(retries: 2));

In a Symfony application, redefine the service of the subscriber:

.. code-block:: yaml

    # config/services.yaml
    services:
        ai.platform.structured_output.validator_subscriber:
            class: Symfony\AI\Platform\StructuredOutput\Validator\ValidatorSubscriber
            arguments:
                $validator: '@validator'
                $retries: 2
                $violationFormatter: '@ai.platform.structured_output.violation_formatter'
            tags: ['kernel.event_subscriber']

Retries have these limits:

* The input must be a ``MessageBag``, because the subscriber adds messages to it.
* Streamed structured output is never retried.
* Only violations are retried. An answer that doesn't fit the types of your class throws a ``RuntimeException``.
* When you populate an existing object, every answer is written to it, including the rejected ones.

Each retry dispatches its own ``InvocationEvent`` and ``ResultEvent``. The ``ResultConvertedEvent`` or
``ResultErrorEvent`` is dispatched once, after the last answer.

Changing the Retry Message
..........................

The ``ViolationFormatter`` writes the message that lists the violations. Each one becomes a line like
``- name: This value should not be blank.``.
Pass your own template to change the text around them. The template must contain the ``{violations}`` placeholder::

    use Symfony\AI\Platform\StructuredOutput\Validator\ViolationFormatter;

    $formatter = new ViolationFormatter(<<<'TEXT'
        The object you returned was rejected for these reasons:
        {violations}

        Send the whole object again and change only the values listed above.
        TEXT);

    $dispatcher->addSubscriber(new ValidatorSubscriber(retries: 2, violationFormatter: $formatter));

The Validator component translates the violation messages. To translate the template too, pass a translatable
message and a translator. The template is then translated on each retry, in the current locale of the translator::

    use Symfony\Component\Translation\TranslatableMessage;

    $formatter = new ViolationFormatter(new TranslatableMessage('ai.fix_violations', [], 'ai'), $translator);

In a Symfony application, the AI Bundle registers the formatter as the
``ai.platform.structured_output.violation_formatter`` service. Redefine this service to change the template, and pass
the ``translator`` service if your template is translatable:

.. code-block:: yaml

    # config/services.yaml
    services:
        ai.platform.structured_output.violation_formatter:
            class: Symfony\AI\Platform\StructuredOutput\Validator\ViolationFormatter
            arguments:
                $template: !service
                    class: Symfony\Component\Translation\TranslatableMessage
                    arguments: ['ai.fix_violations', [], 'ai']
                $translator: '@translator'

To build the message in your own way, implement
:class:`Symfony\\AI\\Platform\\StructuredOutput\\Validator\\ViolationFormatterInterface` and pass it to the subscriber.
In a Symfony application, define your class as the ``ai.platform.structured_output.violation_formatter`` service.

Streaming Partial Objects
~~~~~~~~~~~~~~~~~~~~~~~~~

When ``stream: true`` is combined with ``response_format: SomeClass::class``, the platform yields a
progressively-populated instance of the target class on every chunk that materially changes the
recovered structure. Use ``DeferredResult::asStreamedObject()`` to iterate the snapshots and
``DeferredResult::asObject()`` to obtain the final, validated object once the stream completes::

    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;
    use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;

    // Initialize platform with PlatformSubscriber registered on the event dispatcher.

    $messages = new MessageBag(Message::ofUser('Give me a recipe for a Margherita pizza.'));
    $result = $platform->invoke('gpt-4o-mini', $messages, [
        'stream' => true,
        'response_format' => Recipe::class,
    ]);

    foreach ($result->asStreamedObject() as $recipe) {
        render($recipe); // progressively populated Recipe instance (name, then ingredients, then steps)
    }

    $final = $result->asObject(); // fully materialized Recipe; runs ValidatorSubscriber if registered

``asStreamedObject()`` yields the typed object directly. Under the hood each snapshot is emitted as a
``PartialObjectDelta`` carrying both the typed object (``$delta->getObject()``) and the raw JSON buffer
accumulated so far (``$delta->getBuffer()``); iterate ``asStream()`` instead if you need the raw buffer.
Snapshots are de-duplicated — the listener only emits when the parsed structure actually changes. If the
``ValidatorSubscriber`` is registered, validation runs once on the final object only; partial snapshots
are never validated, since they are by definition incomplete.

A snapshot only has the properties that the model wrote so far. A typed property without a default
value stays uninitialized until the model writes it. Give a default value to the properties that you
read while streaming, or make them nullable::

    class Recipe
    {
        public string $name = '';

        /** @var list<string> */
        public array $ingredients = [];
    }

Parsing Partial JSON from Streams
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

When consuming structured output as a stream, every delta only contains a fragment of the final JSON payload. To
render incremental UI updates (e.g. progressively filling a form, showing a partial list of items, etc.) you need a
parser that can recover the largest valid structure from an incomplete payload. The
``Symfony\AI\Platform\StructuredOutput\Streaming\PartialJsonParser`` provides exactly that.

The parser first attempts a strict ``json_decode`` and, if that fails, applies best-effort fixes in order:
trailing commas, unclosed strings, dangling colons, partial ``true``/``false``/``null`` literals, and unclosed
``{`` / ``[`` structures::

    use Symfony\AI\Platform\StructuredOutput\Streaming\PartialJsonParser;

    $buffer = '';

    foreach ($chunks as $chunk) {
        $buffer .= $chunk;

        $partial = PartialJsonParser::parse($buffer, $errorMessage);

        if (null !== $partial) {
            // render the partial structure (array/object/scalar)
        }
    }

The method is ``static``, stateless, and dependency-free. It returns ``null`` and sets ``$errorMessage`` to the
``json_last_error_msg()`` text only when the input is unrecoverable. On success ``$errorMessage`` is reset to ``null``.

When you already have a streaming ``DeferredResult``, ``asPartialJsonStream()`` wires the parser to the text-delta
stream for you and yields the recovered structure each time it changes::

    $deferred = $platform->invoke('gpt-6-luna', $messages, ['stream' => true]);

    foreach ($deferred->asPartialJsonStream() as $partial) {
        // render the partial structure (array/object/scalar)
    }

The generator skips deltas that leave the recovered structure unchanged and silently swallows buffers that are not
recoverable yet, so a consumer can treat each iteration as a denser snapshot of the same logical value.

Code Examples
~~~~~~~~~~~~~

* `Structured Output with PHP class`_
* `Structured Output with array`_
* `Retrying invalid structured output`_
* `Populating existing objects`_
* `Asking only for missing properties`_
* `Partial JSON streaming via DeferredResult`_
* `Streaming Structured Output`_

Server Tools
------------

Some platforms provide built-in server-side tools for enhanced capabilities without custom implementations:

* :doc:`platform/openai-server-tools` - Web Search, File Search, Code Interpreter, Image Generation, MCP, Computer Use
* :doc:`platform/anthropic-server-tools` - Bash, Text Editor, Code Execution
* :doc:`platform/gemini-server-tools` - URL Context, Google Search, Code Execution
* :doc:`platform/vertexai-server-tools` - URL Context, Google Search, Code Execution

For complete Vertex AI setup and usage guide, see :doc:`platform/vertexai`.

Parallel Platform Calls
-----------------------

Since the ``Platform`` sits on top of Symfony's HttpClient component, it supports multiple model calls in parallel,
which can be useful to speed up the processing::

    // Initialize Platform

    foreach ($inputs as $input) {
        $results[] = $platform->invoke('gpt-4o-mini', $input);
    }

    foreach ($results as $result) {
        echo $result->asText().PHP_EOL;
    }

Cached Platform Calls
---------------------

Thanks to Symfony's Cache component, platform calls can be cached to reduce calls and resources consumption::

    use Symfony\AI\Agent\Agent;
    use Symfony\AI\Platform\Bridge\Cache\CachePlatform;
    use Symfony\AI\Platform\Bridge\OpenAi\Factory;
    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;
    use Symfony\Component\Cache\Adapter\ArrayAdapter;
    use Symfony\Component\Cache\Adapter\TagAwareAdapter;
    use Symfony\Component\HttpClient\HttpClient;

    $platform = Factory::createPlatform($apiKey, HttpClient::create());
    $cachePlatform = new CachePlatform($platform, cache: new TagAwareAdapter(new ArrayAdapter()), cacheKey: 'capitals');

    $firstResult = $cachePlatform->invoke('gpt-4o-mini', new MessageBag(Message::ofUser('What is the capital of France?')));

    echo $firstResult->asText().\PHP_EOL;

    $secondResult = $cachePlatform->invoke('gpt-4o-mini', new MessageBag(Message::ofUser('What is the capital of France?')));

    echo $secondResult->asText().\PHP_EOL;

The ``cacheKey`` argument caches every call. Without it, only the calls with the ``prompt_cache_key`` option are cached.
The options of a call override the key and the lifetime in seconds, and an empty key sends the call to the provider::

    $cachePlatform->invoke('gpt-4o-mini', $messages, ['prompt_cache_key' => 'geography', 'prompt_cache_ttl' => 3600]);
    $cachePlatform->invoke('gpt-4o-mini', $messages, ['prompt_cache_key' => '']);

Without a lifetime, a result stays in the cache as long as the cache pool keeps it, and the same call always gets the
same answer. Streams, and results that cannot be stored like web searches, are never cached, so each of these calls
reaches the provider.

A result is stored when you read it. This way, calls still run in parallel, but identical calls started before the first
result is read all reach the provider.

.. _platform-error-handling:

Handling Errors
---------------

Calling a model can fail for many reasons, e.g. a wrong API key, a rate limit or a lost connection. The
platform throws its own exceptions for these failures, whichever provider you use. All of them implement
:class:`Symfony\\AI\\Platform\\Exception\\ExceptionInterface`.

The request is only completed when you read the result. That's why most failures are thrown by methods like
``asText()`` or ``getResult()``, and not by ``invoke()``. Put both calls in the ``try`` block::

    use Symfony\AI\Platform\Exception\ExceptionInterface;
    use Symfony\AI\Platform\Exception\RetryableExceptionInterface;

    try {
        $text = $platform->invoke('gpt-6-astra', $messages)->asText();
    } catch (RetryableExceptionInterface $e) {
        // the same call may work later, e.g. try again in a message handler
    } catch (ExceptionInterface $e) {
        // the call usually fails again until you change something, e.g. log the error
    }

When you stream a result, the connection can also fail between two deltas. Put the loop that reads the
stream in the ``try`` block too. If the provider ends the stream too early, you get an
:class:`Symfony\\AI\\Platform\\Exception\\IncompleteStreamException` (``incomplete_stream``). It isn't
marked as retryable, but the same call may work later.

The exceptions below have a code that is the same for every provider, e.g. to log it or to send it to a
client. They implement :class:`Symfony\\AI\\Platform\\Exception\\ErrorCodeAwareInterface`, and
``getErrorCode()`` returns the code in parentheses.

These exceptions implement :class:`Symfony\\AI\\Platform\\Exception\\RetryableExceptionInterface`:

:class:`Symfony\\AI\\Platform\\Exception\\TransportException` (``transport_error``)
    The provider can't be reached, doesn't answer in time or the connection is lost. For providers called
    over HTTP, ``getPrevious()`` returns the exception of the HTTP client.
:class:`Symfony\\AI\\Platform\\Exception\\ServerException` (``provider_error``)
    The provider reports an error on its side.
:class:`Symfony\\AI\\Platform\\Exception\\RateLimitExceededException` (``rate_limit_exceeded``)
    You sent too many requests. ``getRetryAfter()`` returns the seconds to wait, or ``null`` if the
    provider doesn't tell.

For these exceptions, change something before you try again:

:class:`Symfony\\AI\\Platform\\Exception\\AuthenticationException` (``authentication_failed``)
    The provider rejects the API key.
:class:`Symfony\\AI\\Platform\\Exception\\ModelNotFoundException` (``model_not_found``)
    No provider can serve the model. Check the name of the model.
:class:`Symfony\\AI\\Platform\\Exception\\BadRequestException` (``bad_request``)
    The provider rejects the request, e.g. because of an unknown option. DeepSeek, Fireworks and Together
    can also throw an :class:`Symfony\\AI\\Platform\\Exception\\InvalidRequestException` with the same code.
:class:`Symfony\\AI\\Platform\\Exception\\ExceedContextSizeException` (``context_length_exceeded``)
    The input is too long for the model. Shorten the conversation or use a model with a larger context
    window.
:class:`Symfony\\AI\\Platform\\Exception\\MaxOutputTokensException` (``max_output_tokens_exceeded``)
    The answer was cut at the output limit before it was usable. Raise the limit or ask for less.
:class:`Symfony\\AI\\Platform\\Exception\\ContentFilterException` (``content_filtered``)
    The provider filtered the input or the answer.
:class:`Symfony\\AI\\Platform\\Exception\\MissingModelSupportException` (``unsupported_capability``)
    The model doesn't support a feature that you use, e.g. structured output.

.. note::

    Not every provider reports the reason in a way that the platform can recognize. In that case, you get a
    more general exception, e.g. a ``BadRequestException`` for an input that is too long.

    Model catalogs that call an API throw a ``RateLimitExceededException`` or a ``ServerException`` if the
    provider can't answer at the moment. For any other error status, you get a ``RuntimeException``.

High Availability
-----------------

A provider can be down, reject a request because of a rate limit, or not answer in time.
To keep your application working, a platform with several providers can ask the next one
when a provider fails. Use the
:class:`Symfony\\AI\\Platform\\Bridge\\Failover\\FailoverModelRouter` of the
``symfony/ai-failover-platform`` package for this::

    use Symfony\AI\Platform\Bridge\Anthropic\Factory as AnthropicFactory;
    use Symfony\AI\Platform\Bridge\Failover\FailoverModelRouter;
    use Symfony\AI\Platform\Bridge\OpenAi\Factory as OpenAiFactory;
    use Symfony\AI\Platform\Platform;

    $platform = new Platform([
        OpenAiFactory::createProvider(env('OPENAI_API_KEY')),
        AnthropicFactory::createProvider(env('ANTHROPIC_API_KEY')),
    ], new FailoverModelRouter([
        'gpt-6-astra' => ['claude-fable-5-1'],
        'claude-sonnet-5-5' => ['gpt-6-luna'],
    ]));

    // OpenAI is asked for "gpt-6-astra"; if that fails, Anthropic is asked for "claude-fable-5-1"
    $result = $platform->invoke('gpt-6-astra', $messages);

The requested model is tried first, on every provider that supports it. Then each fallback
model is tried in the same way. Without fallback models, the router only switches between
providers of the same model, e.g. two regions.

The next provider is also asked when the failure only shows up while reading the result, like
a rate limit or a server error. When all providers fail, the last failure is thrown. The next
provider is not asked in these cases:

* the answer was filtered, cut at the output limit or failed the validation;
* the request was canceled;
* a stream breaks off after it started.

.. note::

    The invocation options are passed on unchanged, including the ones under
    ``PlatformOptions::PROVIDER_OPTIONS``, so only use options that all models understand.
    Options for a single model can go into its name, like ``gpt-4o-mini?service_tier=flex``.
    To replace all options for each fallback, write a custom router that returns a
    :class:`Symfony\\AI\\Platform\\Bridge\\Failover\\FailoverProvider`. It takes a list of
    :class:`Symfony\\AI\\Platform\\ModelRouter\\RoutingDecision` objects, each with its own
    provider, model and options.

Skipping Failing Providers
~~~~~~~~~~~~~~~~~~~~~~~~~~

By default, a provider that is down is still asked first on every call. Pass a rate limiter to
limit the failures of each provider. A provider that reached the limit is skipped until the limiter
allows new failures, and only asked when no other provider is left::

    use Symfony\Component\RateLimiter\RateLimiterFactory;
    use Symfony\Component\RateLimiter\Storage\CacheStorage;

    // After 3 failures within a minute, the provider is skipped
    $rateLimiter = new RateLimiterFactory([
        'id' => 'failover',
        'policy' => 'sliding_window',
        'limit' => 3,
        'interval' => '1 minute',
    ], new CacheStorage($cachePool));

    $router = new FailoverModelRouter($fallbackModels, $rateLimiter, $logger);

The factory comes from the `Rate Limiter component`_. With a shared storage, like a cache pool, all requests
and workers skip the provider. Only failures that show that the provider is not available count: rate limits,
server and connection errors, and a rejected API key. Failures caused by the request, like a too long prompt, don't.

The failures are counted by the name of the provider. When you use several instances of the same bridge, give them
different names, with the ``name`` argument of the factory.

The optional logger gets a warning for each failure.

Configuring the Failover in the Bundle
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

When using the bundle, combine the configured platforms to a ``failover`` platform:

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        platform:
            openai:
                # ...
            anthropic:
                # ...
            failover:
                main:
                    platforms:
                        - 'ai.platform.openai'
                        - 'ai.platform.anthropic'
                    models:
                        gpt-6-astra: ['claude-fable-5-1']
                        claude-sonnet-5-5: ['gpt-6-luna']
                    rate_limiter: 'limiter.failover_platform'

    # config/packages/rate_limiter.yaml
    framework:
        rate_limiter:
            failover_platform:
                policy: 'sliding_window'
                limit: 3
                interval: '1 minute'

The platform is available as the ``ai.platform.failover.main`` service. The ``models`` and
``rate_limiter`` options can be left out. The ``platforms`` have to be configured under
``ai.platform``. Only their configuration is used, so decorators of these services don't apply inside the
failover; decorate the ``ai.platform.failover.main`` service instead. To cache the answers, configure a ``cache`` platform that uses the failover platform.

Testing Tools
-------------

The component ships more than one test double, and which one fits depends on *how much of the
platform the test should keep running*. They cut the pipeline at different depths, from replacing
one provider down to replacing nothing but the network:

* :class:`Symfony\\AI\\Platform\\Test\\Recording\\RecordingProvider` replaces one provider, keeping the
  real ``Platform``, routing and model catalog. The answer is a real result captured once. Use it when
  a test needs a realistic answer but does not care how the bridge produced it.
* :class:`Symfony\\AI\\Platform\\Test\\MockPlatformFactory` keeps the real ``Platform``, ``Provider``,
  routing and contract, and fakes only the ``ModelClient`` and ``ResultConverter``. The answer is a
  string, a map or a closure you write. Use it to test *your* code against a given answer, or when
  the test is about the platform itself: model routing and resolution, non-text result types, or
  asserting on the payload the platform built.
* :class:`Symfony\\AI\\Platform\\Test\\Replay\\CassetteHttpClient` replaces nothing but the network.
  Contract, ``ModelClient`` and ``ResultConverter`` all run for real, against bytes recorded from the
  provider once. Use it when the test is about a bridge's internals.

The lower a tool cuts, the more of the library a test actually covers, and the more setup it needs.
A second axis runs across that: ``MockPlatformFactory`` returns an answer you wrote by hand, while
the two recorders return what a provider really sent, which is what makes them drift-checkable.

Mock Platform
~~~~~~~~~~~~~

:class:`Symfony\\AI\\Platform\\Test\\MockPlatformFactory` builds a real ``Platform`` around a mock
provider, without calling external APIs. It goes through real model routing, can coexist with real
providers, dispatches the platform events and lets a test assert on exactly what was sent. It threads
a scripted :class:`Symfony\\AI\\Platform\\Result\\ResultInterface` through unchanged, so every result
type is supported. The closure receives the payload and options after the contract converted them.

The scripted response can be a fixed string, a map keyed by model name, or a closure::

    use Symfony\AI\Platform\Test\MockPlatformFactory;

    // 1. Fixed string - every call returns a TextResult
    $platform = MockPlatformFactory::createPlatform('Mock result');
    echo $platform->invoke('gpt-4o-mini', 'What is the capital of France?')->asText(); // "Mock result"

    // 2. Map keyed by model name - per-model response
    $platform = MockPlatformFactory::createPlatform([
        'gpt-4o-mini' => 'cheap answer',
        'gpt-4o' => 'expensive answer',
    ]);

    // 3. Closure - full control, branch on the payload or options
    $platform = MockPlatformFactory::createPlatform(
        fn ($model, $payload, $options) => "Echo: {$payload}"
    );

Because the result is passed through verbatim, structured output, embeddings, streams and tool
calls work the same way::

    use Symfony\AI\Platform\Result\ObjectResult;
    use Symfony\AI\Platform\Result\VectorResult;
    use Symfony\AI\Platform\Test\MockPlatformFactory;
    use Symfony\AI\Platform\Vector\Vector;

    $platform = MockPlatformFactory::createPlatform(fn () => new ObjectResult((object) ['city' => 'Paris']));
    echo $platform->invoke('gpt-4o-mini', 'extract the city')->asObject()->city; // "Paris"

    $platform = MockPlatformFactory::createPlatform(fn () => new VectorResult([new Vector([0.1, 0.2, 0.3])]));
    $vectors = $platform->invoke('text-embedding-3-small', 'vectorize')->asVectors();

With the ``stream`` option, a string answer is streamed word by word, as
:class:`Symfony\\AI\\Platform\\Result\\Stream\\Delta\\TextDelta` objects. So a streamed call with a
``response_format`` gets partial objects, like with a real provider. To stream tool calls, return a
``StreamResult`` instead::

    use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
    use Symfony\AI\Platform\Result\StreamResult;
    use Symfony\AI\Platform\Result\ToolCall;

    $platform = MockPlatformFactory::createPlatform(fn () => new StreamResult((function () {
        yield new ToolCallComplete([new ToolCall('call_1', 'clock')]);
    })()));

The mock records every call, so a test can assert on the exact payload and options the platform
built (tool option translation, merged model options, and so on). Build the provider yourself to
keep a reference to its :class:`Symfony\\AI\\Platform\\Test\\MockModelClient`::

    use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
    use Symfony\AI\Platform\Platform;
    use Symfony\AI\Platform\Provider;
    use Symfony\AI\Platform\Test\MockModelClient;
    use Symfony\AI\Platform\Test\MockResultConverter;

    $client = new MockModelClient('ok');
    $provider = new Provider('mock', [$client], [new MockResultConverter()], new FallbackModelCatalog());
    $platform = new Platform([$provider]);

    $platform->invoke('gpt-4o-mini', 'Hello', ['temperature' => 0.5]);

    $calls = $client->getCalls();
    // $calls[0]['model']->getName() === 'gpt-4o-mini'
    // $calls[0]['options'] === ['temperature' => 0.5]

By default the factory uses a :class:`Symfony\\AI\\Platform\\ModelCatalog\\FallbackModelCatalog`,
so any model name resolves to the mock. To gate which model names route to the mock - for example
in a multi-provider routing test - pass a :class:`Symfony\\AI\\Platform\\Test\\MockModelCatalog` with
explicit models instead::

    use Symfony\AI\Platform\Capability;
    use Symfony\AI\Platform\Model;
    use Symfony\AI\Platform\Test\MockModelCatalog;
    use Symfony\AI\Platform\Test\MockPlatformFactory;

    $provider = MockPlatformFactory::createProvider('mock answer', new MockModelCatalog([
        'mock-model' => ['class' => Model::class, 'capabilities' => [Capability::INPUT_MESSAGES]],
    ]));
    // $provider->supports('mock-model') === true
    // $provider->supports('gpt-4o') === false

The fallback catalog gives every model all capabilities, including ``Capability::INPUT_MESSAGES``.
In an application, the AI Bundle registers the
:class:`Symfony\\AI\\Platform\\EventListener\\StringToMessageBagListener`, which turns a string input
into a message bag for these models. An embedding model of the mock then gets a message bag instead
of the text to embed. To mock an embedding model, give it its own capabilities in front of the
fallback catalog::

    use Symfony\AI\Platform\Capability;
    use Symfony\AI\Platform\Model;
    use Symfony\AI\Platform\ModelCatalog\CompositeModelCatalog;
    use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
    use Symfony\AI\Platform\Test\MockModelCatalog;
    use Symfony\AI\Platform\Test\MockPlatformFactory;

    $platform = MockPlatformFactory::createPlatform($responses, new CompositeModelCatalog([
        new MockModelCatalog([
            'text-embedding-3-small' => ['class' => Model::class, 'capabilities' => [Capability::INPUT_TEXT, Capability::EMBEDDINGS]],
        ]),
        new FallbackModelCatalog(),
    ]), eventDispatcher: $eventDispatcher);

Recording Real Provider Results
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

When a test only needs a realistic, deterministic answer from a provider, wrap a real provider in
:class:`Symfony\\AI\\Platform\\Test\\Recording\\RecordingProvider`. The first run, when the cassette
file does not exist yet, calls the real provider and captures its result into the cassette; commit
the cassette and later runs replay it offline, so the real provider is never called and needs no API
key. Delete the cassette to re-record::

    use Symfony\AI\Platform\Bridge\Anthropic\Factory;
    use Symfony\AI\Platform\Test\Recording\Cassette;
    use Symfony\AI\Platform\Test\Recording\RecordingProvider;

    $provider = new RecordingProvider(
        Factory::createProvider($_SERVER['ANTHROPIC_API_KEY'] ?? 'no-key-needed-on-replay'),
        new Cassette(__DIR__.'/fixtures/weather.json'),
    );

    $result = $provider->invoke('claude-sonnet-4-6', $messages);

By default the mode follows the cassette file: record when it is missing, replay when it exists. Pass
the third constructor argument to force a mode - for example ``record: false`` in CI to fail loudly
instead of issuing a real request when a cassette is missing::

    // force replay (never call the real provider)
    $provider = new RecordingProvider($realProvider, $cassette, record: false);

The recorded interaction is matched by a signature derived from the model, input and options, so a
replayed call must use the same arguments. An input that legitimately differs between runs, such as
a timestamp or retrieved context, would otherwise miss its own recording; pass a ``signature``
closure to normalize those parts before hashing::

    $provider = new RecordingProvider($realProvider, $cassette, signature: fn ($model, $input, $options) => hash(
        'xxh128',
        preg_replace('/\d{4}-\d{2}-\d{2}/', '<date>', json_encode([$model, $input, $options])),
    ));

Supported result types are text, structured output (``ObjectResult``), embeddings (``VectorResult``),
tool calls (``ToolCallResult``) and text streams.

Result metadata is recorded too, so a replayed result can be asserted on for what the provider
reported alongside the answer - most usefully token usage::

    $result = $provider->invoke('claude-sonnet-4-6', $messages);

    // read the result first: a DeferredResult copies the metadata up when it resolves,
    // so getMetadata() is empty until asText() (or another as*() call) has run
    $result->asText();

    $result->getMetadata()->get('token_usage')->getTotalTokens();
    $result->getMetadata()->get('finish_reason')->getCase();

Metadata is preserved for the values a provider reports at this boundary: scalars, ``null``,
:class:`Symfony\\AI\\Platform\\FinishReason\\FinishReason` and token usage
(:class:`Symfony\\AI\\Platform\\TokenUsage\\TokenUsage` and
:class:`Symfony\\AI\\Platform\\TokenUsage\\TokenUsageAggregation`), plus arrays nesting any of
those to any depth. Values keep their type across a round trip, floats included. Anything else
throws while recording rather than being dropped silently, so a cassette never claims to hold
something it lost.

A cassette stores the model name, the signature and the result. The input itself is never written,
only its hash, but a recorded answer can still repeat back what the prompt contained, so treat a
cassette like any other committed fixture.

.. note::

    On replay the recorded result is returned verbatim, so the bridge ``ResultConverter`` runs only
    at record time. To exercise bridge internals offline, record at the HTTP boundary with
    :class:`Symfony\\AI\\Platform\\Test\\Replay\\CassetteHttpClient` instead, described next.

Recording Real Responses
~~~~~~~~~~~~~~~~~~~~~~~~

To exercise a bridge's *internals* (its Contract normalizers, ``ModelClient`` payload building and
``ResultConverter``) against realistic data without a network, record a real HTTP response once and
replay it offline. :class:`Symfony\\AI\\Platform\\Test\\Replay\\CassetteHttpClient` is an
``HttpClientInterface`` you pass to any real bridge ``Factory``; because replay serves a real
``MockResponse``, the **real** converter runs on replay (unlike the mocks above, which bypass it).

By default the mode follows the cassette file: record when it is missing, replay when it exists
(override with an explicit ``record:`` argument). Record once with a real API key, commit the
generated cassette, and replay it in CI::

    use Symfony\AI\Platform\Bridge\Mistral\Factory;
    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;
    use Symfony\AI\Platform\Test\Replay\CassetteHttpClient;
    use Symfony\AI\Platform\Test\Replay\HttpCassette;
    use Symfony\Component\HttpClient\HttpClient;

    $cassette = new HttpCassette(__DIR__.'/fixtures/mistral_chat.json');

    // cassette missing (+ real key) -> hits the live API and writes the cassette (secrets redacted)
    // cassette exists -> serves the recorded response; the real Mistral ResultConverter runs
    $http = new CassetteHttpClient($cassette, HttpClient::create());

    $platform = Factory::createPlatform($apiKey, $http);
    $result = $platform->invoke('mistral-large-latest', new MessageBag(Message::ofUser('Hello')));

    echo $result->asText(); // produced by the real converter from the recorded bytes

Recorded interactions replay first-in-first-out (like ``MockHttpClient`` with an array of responses).
Each replayed request is checked against the method, URL, query options and body signature stored in
the cassette, so a bridge payload regression fails before the recorded response is served. A streamed
response is stored with its raw Server-Sent Event body, so the bridge's stream parser frames it on
replay exactly as it would on the wire, while headers describing the live transfer (``content-length``,
``content-encoding``, ...) are dropped because they would contradict the replayed body. Credentials
(``Authorization``, ``x-api-key``, ``x-goog-api-key``, the ``auth_bearer`` shorthand, cookies and
provider account identifiers) are replaced with ``[redacted]`` in both request and response headers,
as are credentials sent as body or query parameters (``api_key``, ``access_token``), before the
cassette is written. Values that only the recording environment knows, like a real endpoint or key,
can be passed as ``$replacements`` to ``HttpCassette``: they are swapped for their placeholders
everywhere in the recorded requests and responses, so a replay run using the placeholders matches
the recording. Per-request trace headers (``date``,
``cf-ray``, correlation and request ids, proxy latencies) are dropped on write, so that re-recording
a cassette produces a diff of what the provider actually changed instead of noise; rate limiting
headers are kept, because the converters read them. Binary response bodies (generated images, audio,
...) are not stored byte-for-byte: the cassette keeps a metadata stub (status, headers, byte size)
and replay serves a small placeholder body, so the real converter still runs without committing
opaque bytes.

Request bodies are redacted too, since a recorded prompt carries whatever the user sent: an address
typed into a chat, a phone number quoted back from a ticket, occasionally an API key pasted by
mistake. Credentials are always replaced. Personal data is replaced by default and can be kept when
it is the subject of the test, and extra patterns cover identifiers that only exist in one codebase::

    use Symfony\AI\Platform\Test\Replay\BodyRedactor;
    use Symfony\AI\Platform\Test\Replay\HttpCassette;

    // default: credentials and personal data
    $cassette = new HttpCassette(__DIR__.'/fixtures/mistral_chat.json');

    // keep personal data, still redact credentials
    $cassette = new HttpCassette(
        __DIR__.'/fixtures/mistral_chat.json',
        redactor: BodyRedactor::credentialsOnly(),
    );

    // add patterns for identifiers specific to your domain
    $cassette = new HttpCassette(
        __DIR__.'/fixtures/mistral_chat.json',
        redactor: new BodyRedactor(extraPatterns: ['/\bCUST-\d{5}\b/' => '[redacted-customer]']),
    );

Both stored signatures are computed over the redacted body, so a committed cassette stays
reproducible from what it actually contains. The default patterns are deliberately conservative: an
over-eager rule that swallowed timestamps or identifiers out of a payload would corrupt the very
recording it is meant to protect.

Replay verification accounts for this: the outgoing body is checked as sent first, and only retried
against its redacted form when that does not match, so a cassette recorded before redaction cannot
start failing. The trade-off is that verification is exact only on the parts redaction leaves
alone. Two bodies differing solely in a redacted value are indistinguishable to the check, because
the cassette no longer holds what would tell them apart.

Verification is unconditional: it is what turns a replay test from a fixed-response stub into a
check of the payload the bridge actually builds, so there is no flag to switch it off. The
consequence is that anything non-deterministic in a request body invalidates the signature on the
next run. A tool returning the current time is the common case: record the timestamp once and
replay it, rather than letting the tool produce a new value on every run.

For a bridge test suite with several recorded scenarios, extend
:class:`Symfony\\AI\\Platform\\Test\\Replay\\AbstractBridgeReplayTestCase`: implement
``createPlatform()`` to build the bridge's platform around the injected replay client and
``cassetteDirectory()`` to point at the committed ``<scenario>.json`` cassettes, then call
``$this->platformForCassette('scenario')`` in each test. A scenario without a cassette is skipped
instead of failing, so tests can be written before the recording exists; cassettes can also be
hand-seeded to pin a specific response shape::

    use Symfony\AI\Platform\Bridge\Mistral\Factory;
    use Symfony\AI\Platform\PlatformInterface;
    use Symfony\AI\Platform\Test\Replay\AbstractBridgeReplayTestCase;
    use Symfony\Contracts\HttpClient\HttpClientInterface;

    final class ReplayTest extends AbstractBridgeReplayTestCase
    {
        public function testText()
        {
            $platform = $this->platformForCassette('text');

            $result = $platform->invoke('mistral-large-latest', new MessageBag(Message::ofUser('Hello')));

            $this->assertSame('Hello! How can I help you today?', $result->asText());
        }

        protected function createPlatform(HttpClientInterface $httpClient): PlatformInterface
        {
            return Factory::createPlatform('test-key', $httpClient);
        }

        protected function cassetteDirectory(): string
        {
            return __DIR__.'/Fixtures/cassettes';
        }
    }

Code Examples
~~~~~~~~~~~~~

* `Parallel GPT Calls`_
* `Parallel Embeddings Calls`_
* `Cerebras Chat`_
* `Cerebras Streaming`_
* `Fireworks Chat`_
* `Fireworks Streaming`_
* `Fireworks Tool Call`_
* `Fireworks Structured Output`_
* `Fireworks Embeddings`_
* `Fireworks Rerank`_
* `Fireworks Token Metadata`_
* `Together Chat`_
* `Together Streaming`_
* `Together Tool Call`_
* `Together Structured Output`_
* `Together Image`_
* `Together Text-to-Speech`_
* `Together Speech-to-Text`_
* `Higgsfield Text-to-Image`_
* `Higgsfield Image-to-Video`_
* `Voyage Rerank`_

.. note::

    Please be aware that some embedding models also support batch processing out of the box.

.. _`OpenAI's GPT`: https://platform.openai.com/docs/models/overview
.. _`OpenAI`: https://platform.openai.com/docs/overview
.. _`Azure`: https://learn.microsoft.com/azure/ai-services/openai/concepts/models
.. _`Anthropic's Claude`: https://www.anthropic.com/claude
.. _`Anthropic`: https://www.anthropic.com/
.. _`AWS Bedrock`: https://aws.amazon.com/bedrock/
.. _`Bedrock Mantle`: https://docs.aws.amazon.com/bedrock/latest/userguide/bedrock-mantle.html
.. _`LiteLLM`: https://docs.litellm.ai/docs/
.. _`Cartesia`: https://cartesia.ai/
.. _`Cartesia STT`: https://cartesia.ai/ink
.. _`Cartesia TTS`: https://cartesia.ai/sonic
.. _`Decart`: https://decart.ai/
.. _`Decart T2I`: https://platform.decart.ai/models/lucy-image
.. _`Decart T2V`: https://platform.decart.ai/models/lucy
.. _`Deepgram`: https://deepgram.com/
.. _`Deepgram STT`: https://deepgram.com/product/speech-to-text
.. _`Deepgram TTS`: https://deepgram.com/product/text-to-speech
.. _`ElevenLabs`: https://elevenlabs.io/
.. _`ElevenLabs STT`: https://elevenlabs.io/speech-to-text
.. _`ElevenLabs TTS`: https://elevenlabs.io/text-to-speech
.. _`Fireworks`: https://fireworks.ai/
.. _`Higgsfield`: https://higgsfield.ai/
.. _`LiteLLM example`: https://github.com/symfony/ai/blob/main/examples/litellm/chat.php
.. _`Meta's Llama`: https://www.llama.com/
.. _`Ollama`: https://ollama.com/
.. _`Ollama TTS`: https://docs.ollama.com/capabilities/speech
.. _`Replicate`: https://replicate.com/
.. _`Gemini`: https://gemini.google.com/
.. _`Vertex AI`: https://cloud.google.com/vertex-ai/generative-ai/docs
.. _`Google`: https://ai.google.dev/
.. _`OpenRouter`: https://www.openrouter.ai/
.. _`Eden AI`: https://www.edenai.co/
.. _`DeepSeek's R1`: https://www.deepseek.com/
.. _`Amazon's Nova`: https://nova.amazon.com
.. _`Mistral's Mistral`: https://www.mistral.ai/
.. _`Qwen`: https://qwen.ai/
.. _`Gemma`: https://deepmind.google/models/gemma/
.. _`gpt-oss`: https://openai.com/open-models/
.. _`Albert API`: https://github.com/etalab-ia/albert-api
.. _`Albert`: https://alliance.numerique.gouv.fr/produit/produits-interminist%C3%A9rielles/albert-api/
.. _`Mistral`: https://www.mistral.ai/
.. _`MiniMax's Models`: https://platform.minimax.io/docs/guides/models-intro
.. _`MiniMax`: https://platform.minimax.io
.. _`Gemini Text Embeddings`: https://ai.google.dev/gemini-api/docs/embeddings
.. _`Vertex AI Gen AI`: https://cloud.google.com/vertex-ai/generative-ai/docs/model-reference/inference
.. _`Vertex AI Text Embeddings`: https://cloud.google.com/vertex-ai/generative-ai/docs/model-reference/text-embeddings-api
.. _`OpenAI's Text Embeddings`: https://platform.openai.com/docs/guides/embeddings/embedding-models
.. _`Voyage's Embeddings`: https://docs.voyageai.com/docs/embeddings
.. _`Voyage's Reranking`: https://docs.voyageai.com/docs/reranker
.. _`Voyage`: https://www.voyageai.com/
.. _`TypeSafe's Jev`: https://docs.typesafe.ai/models
.. _`TypeSafe`: https://typesafe.ai/
.. _`Mistral Embed`: https://www.mistral.ai/
.. _`OpenAI's GPT Image`: https://platform.openai.com/docs/guides/image-generation
.. _`OpenAI's Whisper`: https://platform.openai.com/docs/guides/speech-to-text
.. _`Mistral OCR`: https://docs.mistral.ai/api/endpoint/ocr
.. _`Mistral Moderation`: https://docs.mistral.ai/studio/safety-moderation
.. _`Mistral Voxtral TTS`: https://docs.mistral.ai/studio/audio/text-to-speech/overview
.. _`HuggingFace`: https://huggingface.co/
.. _`Mercure`: https://mercure.rocks/
.. _`Streaming Claude`: https://github.com/symfony/ai/blob/main/examples/anthropic/stream.php
.. _`Streaming GPT`: https://github.com/symfony/ai/blob/main/examples/openai/stream.php
.. _`Streaming Mistral`: https://github.com/symfony/ai/blob/main/examples/mistral/stream.php
.. _`Binary Image Input with GPT`: https://github.com/symfony/ai/blob/main/examples/openai/image-input-binary.php
.. _`Image URL Input with GPT`: https://github.com/symfony/ai/blob/main/examples/openai/image-input-url.php
.. _`Audio Input with GPT`: https://github.com/symfony/ai/blob/main/examples/openai/audio-input.php
.. _`Asynchronous Video Generation with MiniMax`: https://github.com/symfony/ai/blob/main/examples/minimax/text-to-video.php
.. _`Resuming a MiniMax Video Job`: https://github.com/symfony/ai/blob/main/examples/minimax/video-job-resume.php
.. _`Asynchronous Image Generation with Higgsfield`: https://github.com/symfony/ai/blob/main/examples/higgsfield/text-to-image.php
.. _`Asynchronous Video Generation with Venice`: https://github.com/symfony/ai/blob/main/examples/venice/text-to-video.php
.. _`Asynchronous Text Generation with Replicate`: https://github.com/symfony/ai/blob/main/examples/replicate/chat-llama.php
.. _`Batch Requests with GPT`: https://github.com/symfony/ai/blob/main/examples/openai/batch.php
.. _`Batch Requests with Gemini`: https://github.com/symfony/ai/blob/main/examples/gemini/batch.php
.. _`Batch Requests with Mistral`: https://github.com/symfony/ai/blob/main/examples/mistral/batch.php
.. _`Audio Output with GPT`: https://github.com/symfony/ai/blob/main/examples/openai/audio-output.php
.. _`Ollama Text-to-Speech`: https://github.com/symfony/ai/blob/main/examples/ollama/text-to-speech.php
.. _`Text-to-Speech with Mistral`: https://github.com/symfony/ai/blob/main/examples/mistral/text-to-speech.php
.. _`ElevenLabs Speech-to-Text with SRT`: https://github.com/symfony/ai/blob/main/examples/elevenlabs/speech-to-text-srt.php
.. _`Mistral Speech-to-Text with speakers`: https://github.com/symfony/ai/blob/main/examples/mistral/audio-transcript-verbose.php
.. _`PDF Input with GPT`: https://github.com/symfony/ai/blob/main/examples/openai/pdf-input-binary.php
.. _`PDF Input with Claude`: https://github.com/symfony/ai/blob/main/examples/anthropic/pdf-input-binary.php
.. _`OCR with Mistral (URL)`: https://github.com/symfony/ai/blob/main/examples/mistral/ocr-url.php
.. _`OCR with Mistral (binary)`: https://github.com/symfony/ai/blob/main/examples/mistral/ocr-binary.php
.. _`Moderation with Mistral`: https://github.com/symfony/ai/blob/main/examples/mistral/moderation.php
.. _`Embeddings with OpenAI`: https://github.com/symfony/ai/blob/main/examples/openai/embeddings.php
.. _`Embeddings with Voyage`: https://github.com/symfony/ai/blob/main/examples/voyage/text-embeddings.php
.. _`Multimodal embeddings with Voyage`: https://github.com/symfony/ai/blob/main/examples/voyage/multimodal-embeddings.php
.. _`Embeddings with Mistral`: https://github.com/symfony/ai/blob/main/examples/mistral/embeddings.php
.. _`Structured Output with PHP class`: https://github.com/symfony/ai/blob/main/examples/openai/structured-output-math.php
.. _`Structured Output with array`: https://github.com/symfony/ai/blob/main/examples/openai/structured-output-clock.php
.. _`Retrying invalid structured output`: https://github.com/symfony/ai/blob/main/examples/openai/structured-output-validation-retry.php
.. _`Populating existing objects`: https://github.com/symfony/ai/blob/main/examples/platform/structured-output-populate-object.php
.. _`Asking only for missing properties`: https://github.com/symfony/ai/blob/main/examples/platform/structured-output-missing-properties.php
.. _`Partial JSON streaming via DeferredResult`: https://github.com/symfony/ai/blob/main/examples/platform/partial-json-stream.php
.. _`Streaming Structured Output`: https://github.com/symfony/ai/blob/main/examples/platform/streaming-structured-output.php
.. _`Rate Limiter component`: https://symfony.com/doc/current/rate_limiter.html
.. _`Parallel GPT Calls`: https://github.com/symfony/ai/blob/main/examples/misc/parallel-chat-gpt.php
.. _`Parallel Embeddings Calls`: https://github.com/symfony/ai/blob/main/examples/misc/parallel-embeddings.php
.. _`LM Studio`: https://lmstudio.ai/
.. _`LM Studio Catalog`: https://lmstudio.ai/models
.. _`Cerebras Chat`: https://github.com/symfony/ai/blob/main/examples/cerebras/chat.php
.. _`Cerebras Streaming`: https://github.com/symfony/ai/blob/main/examples/cerebras/stream.php
.. _`Fireworks Chat`: https://github.com/symfony/ai/blob/main/examples/fireworks/chat.php
.. _`Fireworks Streaming`: https://github.com/symfony/ai/blob/main/examples/fireworks/stream.php
.. _`Fireworks Tool Call`: https://github.com/symfony/ai/blob/main/examples/fireworks/toolcall.php
.. _`Fireworks Structured Output`: https://github.com/symfony/ai/blob/main/examples/fireworks/structured-output-math.php
.. _`Fireworks Embeddings`: https://github.com/symfony/ai/blob/main/examples/fireworks/embeddings.php
.. _`Fireworks Rerank`: https://github.com/symfony/ai/blob/main/examples/fireworks/rerank.php
.. _`Voyage Rerank`: https://github.com/symfony/ai/blob/main/examples/voyage/rerank.php
.. _`Fireworks Token Metadata`: https://github.com/symfony/ai/blob/main/examples/fireworks/token-metadata.php
.. _`Together`: https://www.together.ai/
.. _`Together Chat`: https://github.com/symfony/ai/blob/main/examples/together/chat.php
.. _`Together Streaming`: https://github.com/symfony/ai/blob/main/examples/together/stream.php
.. _`Together Tool Call`: https://github.com/symfony/ai/blob/main/examples/together/toolcall.php
.. _`Together Structured Output`: https://github.com/symfony/ai/blob/main/examples/together/structured-output-math.php
.. _`Together Image`: https://github.com/symfony/ai/blob/main/examples/together/image.php
.. _`Higgsfield Text-to-Image`: https://github.com/symfony/ai/blob/main/examples/higgsfield/text-to-image.php
.. _`Higgsfield Image-to-Video`: https://github.com/symfony/ai/blob/main/examples/higgsfield/image-to-video.php
.. _`Together Text-to-Speech`: https://github.com/symfony/ai/blob/main/examples/together/text-to-speech.php
.. _`Together Speech-to-Text`: https://github.com/symfony/ai/blob/main/examples/together/speech-to-text.php
.. _`Venice`: https://venice.ai/
.. _`Venice's Models`: https://docs.venice.ai/api-reference/endpoint/chat-completions
.. _`Venice's Embeddings`: https://docs.venice.ai/api-reference/endpoint/generate-embeddings
.. _`Venice TTS`: https://docs.venice.ai/api-reference/endpoint/text-to-speech
.. _`Venice STT`: https://docs.venice.ai/api-reference/endpoint/audio-transcription
.. _`Venice T2I`: https://docs.venice.ai/api-reference/endpoint/generate-image
.. _`Venice T2V`: https://docs.venice.ai/api-reference/endpoint/queue-video-generation
.. _`Streaming Venice`: https://github.com/symfony/ai/blob/main/examples/venice/stream.php
.. _`Embeddings with Venice`: https://github.com/symfony/ai/blob/main/examples/venice/embeddings.php
