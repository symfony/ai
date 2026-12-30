CHANGELOG
=========

1.0
---

 * Add the `limit` option to `Store::query()`
 * Add the `retrieveVectors` option to `Store::query()`
 * [BC BREAK] Rename the `embeddingsDimension` argument of `Store` and `StoreFactory` to `dimensions`
 * Add `find` method
 * Add support for `SimilarQuery`

0.14
----

 * Add `count` method

0.11
----

 * Normalize the `endpoint` URL and tolerate a missing trailing slash on path-prefixed endpoints

0.9
---

 * Add `HybridQuery` support to `Store`
 * Introduce a `StoreFactory`
 * [BC BREAK] Add support for `ScopingHttpClient` in `Store`
 * [BC BREAK] The `endpointUrl` parameter for `Store` has been removed
 * [BC BREAK] The `apiKey` parameter for `Store` has been removed
 * [BC BREAK] `Store::query()` no longer reads `$options['q']`; use `HybridQuery` to combine vector and full-text search

0.1
---

 * Add the bridge
