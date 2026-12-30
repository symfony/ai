CHANGELOG
=========

1.0
---

 * [BC BREAK] Rename the `topK` option of `Store::query()` and the `topK` argument of `Store` to `limit`
 * [BC BREAK] Replace the `dimension`, `distanceMetric`, `dataType`, `metadata`, `encryption` and `tags` options of `Store::setup()` by the `dimensions`, `metric`, `dataType`, `metadataConfiguration`, `kmsKeyId` and `tags` arguments of `Store`, the dimensions default to 1536
 * Add `find` method
 * Add support for `SimilarQuery`

0.14
----

 * Add `count` method

0.6
---

 * Add the bridge
