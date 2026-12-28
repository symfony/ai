CHANGELOG
=========

1.0
---

 * [BC BREAK] Rename the `k` option of `Store::query()` to `limit`, which also sets `per_page` and can't exceed 250
 * [BC BREAK] Rename the `embeddingsDimension` argument of `Store` and `StoreFactory` to `dimensions`
 * Add `find` method
 * Add support for `SimilarQuery`

0.14
----

 * Add `count` method

0.11
----

 * Normalize the `endpoint` URL and tolerate a missing trailing slash on path-prefixed endpoints
 * Introduce a `StoreFactory`
 * [BC BREAK] Add support for `ScopingHttpClient` in `Store`
 * [BC BREAK] The `endpointUrl` parameter for `Store` has been removed
 * [BC BREAK] The `apiKey` parameter for `Store` has been removed

0.1
---

 * Add the bridge
