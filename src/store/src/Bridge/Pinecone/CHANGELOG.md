CHANGELOG
=========

1.0
---

 * Use Pinecone API version `2026-07`, `Store::setup()` creates the index with a `schema` and a `deployment`
 * [BC BREAK] Rename the `topK` option of `Store::query()` and the `topK` argument of `Store` to `limit`
 * [BC BREAK] Replace `probots-io/pinecone-php` by the HTTP client: `Store` takes an `HttpClientInterface` and the API key instead of a `Probots\Pinecone\Client`, and the `indexHost` and `controlPlaneUrl` arguments
 * [BC BREAK] Replace the `dimension`, `metric`, `cloud` and `region` options of `Store::setup()` by the `dimensions`, `metric`, `cloud` and `region` arguments of `Store`, the dimensions default to 1536
 * Add `find` method
 * Add support for `SimilarQuery`

0.14
----

 * Add `count` method

0.7
---

 * Add support for `includeMetadata` and `includeValues` options

0.1
---

 * Add the bridge
