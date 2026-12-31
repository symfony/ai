CHANGELOG
=========

1.0
---

 * [BC BREAK] Remove `HasSourcesInterface` and `HasSourcesTrait`; require `SourceCollection $sources` in `Brave::__invoke()` (before `$count` and `$offset`) instead
 * Declare the tool as read-only and open-world with `Effect`

0.1
---

 * Add the bridge