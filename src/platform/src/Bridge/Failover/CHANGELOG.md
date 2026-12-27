CHANGELOG
=========

1.0
---

 * [BC BREAK] Remove `FailoverPlatform` and `FailoverPlatformFactory` in favor of the `FailoverModelRouter`
 * Add `FailoverModelRouter` for a `Platform` with several providers, trying the other providers of the requested model and then its fallback models when a provider fails
 * Add `FailoverProvider`, asking a list of providers in order until one of them answers, and skipping failing ones with a rate limiter

0.2
---

 * Add the bridge
