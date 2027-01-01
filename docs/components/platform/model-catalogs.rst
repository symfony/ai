Working with Model Catalogs
===========================

Every Symfony AI platform resolves a model name like ``gpt-6-luna`` into a
:class:`Symfony\\AI\\Platform\\Model` object — a model name, its
:class:`Symfony\\AI\\Platform\\Capability` set, and default options. The component that
performs this lookup is the **model catalog**. Each bridge ships its own catalog, hand-curated
for the models that provider was known to offer when the bridge was released.

That works well until a provider ships a model your installed bridge has never heard of. Because
the catalog is bundled with the bridge, its **lifecycle is tied to the Symfony AI release cycle**:
a freshly released model — or a local model served by Ollama or LM Studio — is simply not in the
catalog yet, and invoking it fails. This page describes the ways to deal with that, from a
one-off per-call override to a catalog that refreshes on its own schedule.

Understanding the Catalog Lifecycle
-----------------------------------

A model catalog is just an implementation of
:class:`Symfony\\AI\\Platform\\ModelCatalog\\ModelCatalogInterface`. When you call
``$platform->invoke('gpt-6-luna', $messages)``, the platform asks its catalog for the model
matching that name and uses the capabilities and options the catalog returns.

There is no single "right" way to keep that catalog current — it depends on how much you want to
own. The approaches below trade off control against convenience:

#. **Configure it yourself** — add or override individual models, or pass a fully defined model per
   call and skip the catalog entirely. Best when you have a handful of custom or local models, or
   want to source model definitions from somewhere else (a database, a feature flag, ...).
#. **Use a continuously updated catalog** — back the catalog with the community
   `models.dev`_ registry, shipped as a Composer package you update independently of the
   framework. Best when you want broad, fresh coverage without curating models by hand.

You can mix them: a models.dev-backed catalog for the long tail, plus a per-call override or a
bundle entry for the one model that is not in any registry yet.

Backward Compatibility of Model Names
-------------------------------------

Bundled catalogs follow the model lifecycle of the providers. That's why model names and their
capabilities are not covered by the backward compatibility promise.

A minor release can remove models that the provider has shut down. Calls to these models would
usually fail anyway, because the provider doesn't accept them anymore. Patch releases don't remove
models, but they can correct the capabilities of a model.

If your application stores model names (e.g. in a database), catch the
:class:`Symfony\\AI\\Platform\\Exception\\ModelNotFoundException` that is thrown for an unknown name.
You can also define the models you rely on yourself, with one of the first two approaches below.
These definitions don't change when you update Symfony AI.

Or use a catalog that doesn't depend on the release cycle of Symfony AI: the API-based catalog of the
bridge, if it has one, or ``symfony/models-dev`` (see Approach 3), which only removes models in a new
major version.

Approach 1: Pass a Model Instance Per Call
------------------------------------------

The most direct escape hatch is to hand a fully defined model instance to
``Platform::invoke()`` instead of a name. This bypasses the catalog lookup completely, so the
model never has to exist in any catalog::

    use Symfony\AI\Platform\Bridge\OpenAi\Gpt;
    use Symfony\AI\Platform\Capability;
    use Symfony\AI\Platform\Message\Message;
    use Symfony\AI\Platform\Message\MessageBag;

    $model = new Gpt('gpt-newest', [
        Capability::INPUT_MESSAGES,
        Capability::OUTPUT_TEXT,
        Capability::TOOL_CALLING,
    ], ['temperature' => 0.5]);

    $result = $platform->invoke($model, new MessageBag(
        Message::ofUser('What is the Symfony framework?'),
    ));

A ``string`` keeps the usual catalog-based routing; a ``Model`` instance bypasses it. This is the
foundation for decoupling from the catalog entirely — if your model definitions live in a
database or are toggled by configuration, build the instance from that source and pass it in.

.. note::

    You must pass a **bridge-specific** model subclass (``Gpt``, ``Claude``, ``Gemini``, ...), not
    the base :class:`Symfony\\AI\\Platform\\Model`. Model clients, result converters, and contract
    normalizers dispatch on the concrete class, so a bare ``Model`` has no client to handle it. The
    platform routes the instance to the first provider whose model clients accept it.

Approach 2: Add Models via the AI Bundle Configuration
------------------------------------------------------

In a Symfony application using the AI Bundle, you can extend a platform's catalog with the
``models`` option of its ``model_catalog``. You don't need a per-call override or a custom catalog
service. This fits local models (`LM Studio`_, `Ollama`_) or a model that has not been added to
the bridge yet:

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        platform:
            lmstudio:
                host_url: '%env(LMSTUDIO_HOST_URL)%'
                model_catalog:
                    models:
                        qwen3-coder-next:
                            class: 'Symfony\AI\Platform\Bridge\Generic\CompletionsModel'
                            capabilities:
                                - !php/const Symfony\AI\Platform\Capability::INPUT_MESSAGES
                                - !php/const Symfony\AI\Platform\Capability::OUTPUT_TEXT
                                - !php/const Symfony\AI\Platform\Capability::OUTPUT_STREAMING
                                - !php/const Symfony\AI\Platform\Capability::TOOL_CALLING

        agent:
            coder:
                platform: 'ai.platform.lmstudio'
                model: 'qwen3-coder-next'

For each model you provide the model ``class`` (it must extend
:class:`Symfony\\AI\\Platform\\Model`; for generic OpenAI-compatible platforms use
:class:`Symfony\\AI\\Platform\\Bridge\\Generic\\CompletionsModel` for chat models or
:class:`Symfony\\AI\\Platform\\Bridge\\Generic\\EmbeddingsModel` for embeddings) and the list of
``capabilities`` it supports.

The configured models take precedence over models with the same name in the platform's catalog,
so the same key also lets you override the capabilities of an existing model. This works with
every catalog, also with a custom one or one that fetches its models from the provider API.

In both approaches, the capabilities you list come from the
:class:`Symfony\\AI\\Platform\\Capability` enum: input/output modalities, ``TOOL_CALLING``,
``EMBEDDINGS``, ``RERANKING``, ``THINKING``, and the voice/image/video variants. List the ones the
model actually has, since they drive routing and ``$model->supports(...)`` checks.

Approach 3: Use a Continuously Updated Catalog
----------------------------------------------

Configuring models one by one does not scale if you want broad, always-current coverage. The
models.dev bridge solves this by replacing a bridge's bundled catalog with one sourced from the
community `models.dev`_ registry, shipped as the standalone ``symfony/models-dev`` Composer
package — a daily snapshot of providers, models, capabilities, and pricing.

The key benefit is that the **catalog lifecycle is decoupled from the framework release cycle**.
Newly released models arrive with ``composer update symfony/models-dev``, without bumping
``symfony/ai-platform`` or editing any catalog by hand.

Install the bridge and the data package::

    composer require symfony/ai-models-dev-platform symfony/models-dev

The bridge provides a ``ModelCatalog`` that reads the models.dev data for a given provider and
drops into the matching bridge in place of its bundled catalog. For any OpenAI-compatible
provider, pair it with the Generic bridge::

    use Symfony\AI\Platform\Bridge\Generic\Factory as GenericFactory;
    use Symfony\AI\Platform\Bridge\ModelsDev\ModelCatalog;

    $platform = GenericFactory::createPlatform(
        baseUrl: 'https://api.deepseek.com',
        apiKey: $_ENV['DEEPSEEK_API_KEY'],
        modelCatalog: new ModelCatalog('deepseek'),
    );

    $result = $platform->invoke('deepseek-chat', $messages);

For a provider that needs a specialized bridge, pair the catalog with that bridge. The catalog
already carries the model class that bridge expects (e.g. ``Claude`` for Anthropic), based on the
provider's models.dev entry::

    use Symfony\AI\Platform\Bridge\Anthropic\Factory as AnthropicFactory;
    use Symfony\AI\Platform\Bridge\ModelsDev\ModelCatalog;

    $platform = AnthropicFactory::createPlatform(
        apiKey: $_ENV['ANTHROPIC_API_KEY'],
        modelCatalog: new ModelCatalog('anthropic'),
    );

The :doc:`models-dev` reference covers the bridge in full, including embeddings, streaming and
bundle configuration.

Combining Providers in One Platform
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Because each provider is just a regular bridge backed by a models.dev catalog, you can compose
several into a single ``Platform`` and let it route by model name. ``ProviderRegistry`` resolves
the API base URL for OpenAI-compatible providers, including ones models.dev does not publish
directly::

    use Symfony\AI\Platform\Bridge\Anthropic\Factory as AnthropicFactory;
    use Symfony\AI\Platform\Bridge\Generic\Factory as GenericFactory;
    use Symfony\AI\Platform\Bridge\ModelsDev\ModelCatalog;
    use Symfony\AI\Platform\Bridge\ModelsDev\ProviderRegistry;
    use Symfony\AI\Platform\Platform;

    $registry = new ProviderRegistry();

    $platform = new Platform([
        GenericFactory::createProvider(
            baseUrl: $registry->getApiBaseUrl('deepseek'),
            apiKey: $_ENV['DEEPSEEK_API_KEY'],
            modelCatalog: new ModelCatalog('deepseek'),
            name: 'deepseek',
        ),
        AnthropicFactory::createProvider(
            apiKey: $_ENV['ANTHROPIC_API_KEY'],
            modelCatalog: new ModelCatalog('anthropic'),
        ),
    ]);

    $platform->invoke('deepseek-chat', $messages);     // → deepseek
    $platform->invoke('claude-haiku-4-5', $messages);  // → anthropic

A model id resolves to the first provider (in array order) whose catalog knows it. When several
providers expose the *same* id, order the array so the preferred one comes first.

Showing Models to Users
-----------------------

A model name like ``qwen3-coder-next`` is made for the API of the provider, not for a select box. Give
the model a ``label`` to show a human-readable name instead:

.. code-block:: yaml

    # config/packages/ai.yaml
    ai:
        platform:
            lmstudio:
                model_catalog:
                    models:
                        qwen3-coder-next:
                            label: 'Qwen3 Coder Next'
                            class: 'Symfony\AI\Platform\Bridge\Generic\CompletionsModel'
                            capabilities:
                                - !php/const Symfony\AI\Platform\Capability::INPUT_MESSAGES
                                - !php/const Symfony\AI\Platform\Capability::OUTPUT_TEXT

The label is optional. ``Model::getLabel()`` returns the model name for a model without a label. The
catalogs of Symfony AI do the same in ``getModels()``, but a custom catalog can leave the ``label`` out, so
fall back to the name::

    foreach ($platform->getModelCatalog()->getModels() as $name => $model) {
        $choices[$name] = $model['label'] ?? $name;
    }

The catalog of the :doc:`models-dev` bridge comes with labels for all models. Two models can have the same
label, so always use the model name to identify a model, for example as the array key.

Combining Catalogs Explicitly
-----------------------------

A provider holds one catalog, but that catalog can be a composition.
:class:`Symfony\\AI\\Platform\\ModelCatalog\\CompositeModelCatalog` merges several catalogs and
resolves against them in order — first match wins. It is the plain-PHP way to keep a bridge's
bundled catalog *and* add your own models on top::

    use Symfony\AI\Platform\Bridge\OpenAi\Factory as OpenAiFactory;
    use Symfony\AI\Platform\Bridge\OpenAi\ModelCatalog as OpenAiCatalog;
    use Symfony\AI\Platform\ModelCatalog\CompositeModelCatalog;

    $platform = OpenAiFactory::createPlatform(
        apiKey: $_ENV['OPENAI_API_KEY'],
        modelCatalog: new CompositeModelCatalog([
            new MyCustomCatalog(), // checked first, so it overrides/extends...
            new OpenAiCatalog(),   // ...the bridge's curated catalog
        ]),
    );

For a single extra model on one bridge, pass an ``additionalModels`` array to that bridge's
``ModelCatalog`` constructor instead; reach for ``CompositeModelCatalog`` to combine whole catalogs.

Writing a Custom Catalog
------------------------

A catalog implements :class:`Symfony\\AI\\Platform\\ModelCatalog\\ModelCatalogInterface`:
``getModel(string $name): Model`` and ``getModels(): array``. Extend
:class:`Symfony\\AI\\Platform\\ModelCatalog\\AbstractModelCatalog` and fill its ``$models`` map for a
static list (it parses ``model?temperature=0.5`` options and ``model:size`` variants for you), or
implement the interface directly to source models from a database, feature flags, or a registry::

    final class DatabaseModelCatalog implements ModelCatalogInterface
    {
        public function __construct(private readonly ModelRepository $repository)
        {
        }

        public function getModel(string $modelName): Model
        {
            $row = $this->repository->find($modelName)
                ?? throw new ModelNotFoundException(\sprintf('Model "%s" is not registered.', $modelName));

            return new Gpt($row->name, $row->capabilities);
        }

        public function getModels(): array
        {
            // [name => ['class' => Gpt::class, 'capabilities' => [...]], ...]
        }
    }

Throw :class:`Symfony\\AI\\Platform\\Exception\\ModelNotFoundException` for unknown names — that is
the signal ``CompositeModelCatalog`` uses to fall through to the next catalog. For a provider that
serves arbitrary models, return them with the full capability set instead; see
:class:`Symfony\\AI\\Platform\\ModelCatalog\\FallbackModelCatalog`.

If your catalog calls an API, convert the exceptions of the HTTP client with the
:class:`Symfony\\AI\\Platform\\ModelCatalog\\ApiExceptionConverter`::

    use Symfony\AI\Platform\ModelCatalog\ApiExceptionConverter;
    use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

    try {
        $models = $this->httpClient->request('GET', 'https://api.example.com/models')->toArray();
    } catch (ExceptionInterface $e) {
        // the second argument is the name of the provider in the message
        throw (new ApiExceptionConverter())->convert($e, 'Acme');
    }

See :ref:`platform-error-handling` for how your application can handle the converted exceptions.

Caching an API-Based Catalog
----------------------------

Some catalogs resolve a model by calling the provider's API (e.g. the Ollama bridge queries
``api/show`` per model). Wrap any catalog in
:class:`Symfony\\AI\\Platform\\ModelCatalog\\CachedModelCatalog` to resolve each model once and
serve the rest from a cache pool implementing the Symfony Cache Contracts
(:class:`Symfony\\Contracts\\Cache\\CacheInterface`, e.g. any adapter of the Cache component),
persisting across requests::

    use Symfony\AI\Platform\Bridge\Ollama\Factory as OllamaFactory;
    use Symfony\AI\Platform\Bridge\Ollama\ModelCatalog as OllamaCatalog;
    use Symfony\AI\Platform\ModelCatalog\CachedModelCatalog;
    use Symfony\Component\Cache\Adapter\FilesystemAdapter;
    use Symfony\Component\HttpClient\HttpClient;
    use Symfony\Component\HttpClient\ScopingHttpClient;

    $endpoint = 'http://localhost:11434';
    $catalog = new OllamaCatalog(ScopingHttpClient::forBaseUri(HttpClient::create(), $endpoint));

    $platform = OllamaFactory::createPlatform(
        $endpoint,
        modelCatalog: new CachedModelCatalog($catalog, new FilesystemAdapter(), ttl: 3600),
    );

Failed lookups (``ModelNotFoundException``) are not cached, so a model pulled after the first lookup
resolves on the next call. The list returned by ``getModels()`` is cached as a whole, though: it only
shows newly pulled models once its ``ttl`` expires or the pool is cleared.

The cache keys are derived from the class of the wrapped catalog, so catalogs of different bridges
can share one pool. To wrap two catalogs of the same class, e.g. two Ollama servers, pass a distinct
``namespace`` to each::

    $local = new CachedModelCatalog($localCatalog, $cache, namespace: 'ollama_local');
    $remote = new CachedModelCatalog($remoteCatalog, $cache, namespace: 'ollama_remote');

In the AI Bundle, enable the ``cache`` option of the platform's ``model_catalog`` instead, see
:ref:`ai-bundle-model-catalog`.

Note that ``$platform->getModelCatalog()->getModels()`` queries *every* provider's catalog,
triggering a live request per API-based provider — cache those if you call it on a hot path.

Choosing an Approach
--------------------

There is deliberately no single default; pick the smallest tool that covers your case:

* **One or two custom/local models** — Approach 2 (bundle config) keeps everything declarative, or
  Approach 1 if you are not using the bundle.
* **Model definitions from an external source** (database, feature flags, an admin UI) — Approach 1,
  building the ``Model`` instance from that source and bypassing the catalog.
* **Broad, always-current coverage across many providers** — Approach 3, refreshed on its own
  cadence with ``composer update symfony/models-dev``.

These compose: a models.dev-backed catalog handles the long tail while a bundle entry or per-call
instance covers the one model no registry has yet.

See Also
--------

* :doc:`../platform` - Platform component, model catalogs, and passing model instances
* :doc:`models-dev` - models.dev bridge reference
* :doc:`../../bundles/ai-bundle` - AI Bundle configuration, including adding models to a catalog
* `models.dev`_ - The community model registry behind the bridge

.. _`models.dev`: https://models.dev/
.. _`LM Studio`: https://lmstudio.ai/
.. _`Ollama`: https://ollama.com/
