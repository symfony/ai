CHANGELOG
=========

1.0
---

 * [BC BREAK] Remove `HasSourcesInterface` and `HasSourcesTrait`; require `SourceCollection $sources` in `Scraper::__invoke()` instead
 * Declare the tool as read-only and open-world with `Effect`
 * Make the HTTP client of `Scraper` optional, defaulting to a client that cannot reach private networks and stops a request after 30 seconds
 * Add the `$maxReadSize` argument to `Scraper`, rejecting pages larger than 10 MiB by default

0.1
---

 * Add the bridge
