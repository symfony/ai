CHANGELOG
=========

1.0
---

 * Declare the search, scrape and map tools as read-only with `Effect::ReadOnly`
 * Add `firecrawl_search` tool backed by the v2 search endpoint and make `Firecrawl` implement `HasSourcesInterface`
 * Add `limit` argument to `Firecrawl::crawl()` to cap the number of crawled pages
 * Add `$formats` argument to the `Firecrawl` constructor to choose between the `markdown` and `html` of scraped and crawled pages

0.1
---

 * Add the bridge
