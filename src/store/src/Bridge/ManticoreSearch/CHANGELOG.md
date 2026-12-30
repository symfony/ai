CHANGELOG
=========

1.0
---

 * [BC BREAK] Rename the `k` option of `Store::query()` to `limit`, which also sets the limit of the search
 * [BC BREAK] Rename the `similarity` argument of `Store` and `StoreFactory` to `metric`
 * Add `find` method
 * Add support for `SimilarQuery`

0.14
----

 * Add `count` method
 * Introduce a `StoreFactory`
 * [BC BREAK] Add support for `ScopingHttpClient` in `Store`
 * [BC BREAK] The `endpoint` parameter for `Store` has been removed

0.11
----

 * Normalize the `endpoint` URL and tolerate a trailing slash
 * [BC BREAK] Rename the `$host` constructor argument to `$endpoint`
 * [BC BREAK] Create the `uuid` column as a `STRING` attribute instead of a `TEXT` field so documents can be removed by id; existing tables must be recreated (`drop()` + `setup()`)

0.1
---

 * Add the bridge
