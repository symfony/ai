CHANGELOG
=========

1.0
---

 * [BC BREAK] Remove the `max_items` option of `Store::query()`, use `limit` instead
 * [BC BREAK] Rename the `vectorDimension` argument of `Store` and `StoreFactory` to `dimensions`
 * Add `find` method
 * Add support for `SimilarQuery`

0.14
----

 * Add `count` method
 * Introduce a `StoreFactory`
 * [BC BREAK] Add support for `ScopingHttpClient` in `Store`
 * [BC BREAK] The `endpoint` and `apiKey` parameters for `Store` have been removed

0.11
----

 * Normalize the `endpoint` URL and tolerate a trailing slash
 * [BC BREAK] Rename the `$url` constructor/factory argument to `$endpoint`

0.7
---

 * Add support for `Store::remove()` method

0.1
---

 * Add the bridge
