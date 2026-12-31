CHANGELOG
=========

1.0
---

 * [BC BREAK] Cache every call when the `$cacheKey` argument of `CachePlatform` is set, instead of only the calls with the `prompt_cache_key` option; an empty `prompt_cache_key` opts out a single call
 * [BC BREAK] Send inputs that no `CacheKeyGenerator` supports to the platform without caching them, instead of throwing an exception
 * [BC BREAK] Return the result of a call that isn't cached yet without waiting for the provider, and store it when it is read
 * [BC BREAK] Remove the `prompt_cache_key` and `prompt_cache_ttl` options from calls that aren't cached, instead of sending them to the provider

0.11
----

 * Add `CacheKeyGenerator` strategy and a default set (`MessageBag`, `DocumentUrl`, `ImageUrl`, `File`/`Audio`), so `CachePlatform` can cache document, OCR and audio-transcription tasks, not just `string`/`array`/`MessageBag` inputs; custom input types can be supported by registering an additional generator

0.3
---

 * Add the bridge
