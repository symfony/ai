Context.dev AI Tool
===================

Provides [Context.dev](https://context.dev/) web search integration for Symfony AI Agent.
The `context_search` tool requests Highlights by default and returns their passages
as each result's description, preserving titles and URLs for source attribution.

```php
use Symfony\AI\Agent\Bridge\ContextDev\ContextDev;

$context = new ContextDev($httpClient, $_ENV['CONTEXT_DEV_API_KEY']);
$results = $context('Symfony Messenger documentation');
```

Set `CONTEXT_DEV_API_KEY` to your Context.dev API key. Calls consume your account's
API credits. Results explicitly label unavailable Highlights; incomplete searches
and API errors raise an exception.

Context.dev Documentation
-------------------------

 * [Web Search API](https://docs.context.dev/api-reference/web-scraping/search)
 * [Search guide](https://docs.context.dev/search/overview)

Resources
---------

 * [Contributing](https://symfony.com/doc/current/contributing/index.html)
 * [Report issues](https://github.com/symfony/ai/issues) and
   [send Pull Requests](https://github.com/symfony/ai/pulls)
   in the [main Symfony AI repository](https://github.com/symfony/ai)
