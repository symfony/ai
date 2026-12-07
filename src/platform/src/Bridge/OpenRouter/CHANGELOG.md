CHANGELOG
=========

1.0
---

 * Add support for the video output modality to `ModelApiCatalog`, mapped to `Capability::OUTPUT_VIDEO`
 * Add experimental decision model support through the alpha Decisions API (`DecisionModel`, `Decision\ModelClient`, `Decision\ResultConverter` and `Decision\DecisionModelCatalog`), requiring `symfony/ai-decision-platform`
 * Add decision models to `ModelApiCatalog`, loaded from `/v1/models?output_modalities=decisions`
 * Add `Factory::createModelCatalog()` to build the API-based catalog on its own, e.g. to wrap it in a `CachedModelCatalog`

0.13
----

 * Add configurable `$baseUrl` constructor parameter to `ModelApiCatalog`

0.11
----

 * Throw `ServerException` on server errors (HTTP 5xx) instead of a generic `RuntimeException`
 * Add a `baseUrl` argument to the factory to target OpenRouter-compatible endpoints

0.10
----

 * Throw `IncompleteStreamException` when a stream ends before a finish reason
 * Throw `ModelNotFoundException` when a 404 response reports a missing model

0.9
---

 * Add rerank capabilities
 * Add text-to-speech capabilities
 * Update Static model list

0.8
---

 * [BC BREAK] Rename `PlatformFactory` to `Factory` with explicit `createProvider()` and `createPlatform()` methods

0.7
---

 * Add support for `openrouter/free`

0.3
---

 * Add support for `openrouter/bodybuilder`

0.2
---

 * Add support for structured output via ModelApiCatalog

0.1
---

 * Add the bridge
