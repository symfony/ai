CHANGELOG
=========

1.0
---

 * Add the `limit` option to `Store::query()`
 * [BC BREAK] Rename the `embeddingsDimension` and `embeddingsDistance` arguments of `Store` and `StoreFactory` to `dimensions` and `metric`
 * Add `find` method
 * Add support for `SimilarQuery`

0.14
----

 * Add `count` method
 * Introduce a `StoreFactory`
 * [BC BREAK] Add support for `ScopingHttpClient` in `Store`
 * [BC BREAK] The `endpointUrl`, `username` and `password` parameters for `Store` have been removed

0.1
---

 * Add the bridge
