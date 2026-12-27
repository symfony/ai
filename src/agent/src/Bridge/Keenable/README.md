Keenable AI Tool
================

Provides [Keenable](https://keenable.ai/) integration for Symfony AI Agent, with the two tools
`keenable_search` and `keenable_fetch`.

Both tools work without an API key, limited per IP address:

```php
use Symfony\AI\Agent\Bridge\Keenable\Keenable;

$keenable = new Keenable($httpClient);
```

With an API key, the limits and the balance of your organization apply:

```php
$keenable = new Keenable($httpClient, $apiKey);
```

Keenable Documentation
----------------------

 * [API reference](https://docs.keenable.ai/api-reference)
 * [Search](https://docs.keenable.ai/api-reference/search)
 * [Fetch](https://docs.keenable.ai/api-reference/fetch-post)
 * [Authentication](https://docs.keenable.ai/authentication)
 * [Errors](https://docs.keenable.ai/errors)
 * [Rate limits](https://docs.keenable.ai/rate-limits)

Resources
---------

 * [Contributing](https://symfony.com/doc/current/contributing/index.html)
 * [Report issues](https://github.com/symfony/ai/issues) and
   [send Pull Requests](https://github.com/symfony/ai/pulls)
   in the [main Symfony AI repository](https://github.com/symfony/ai)
