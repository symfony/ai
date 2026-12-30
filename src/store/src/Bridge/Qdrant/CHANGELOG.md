CHANGELOG
=========

1.0
---

 * [BC BREAK] Rename the `embeddingsDimension` and `embeddingsDistance` arguments of `Store` and `StoreFactory` to `dimensions` and `metric`
 * Add `find` method
 * Add support for `SimilarQuery`

0.14
----

 * Add `count` method

0.11
----

 * Normalize the `endpoint` URL and tolerate a missing trailing slash on path-prefixed endpoints

0.6
---

 * [BC BREAK] The `endpointUrl` parameter for `Store` has been removed
 * [BC BREAK] The `apiKey` parameter for `Store` has been removed

0.1
---

 * Add the bridge
