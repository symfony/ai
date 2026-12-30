CHANGELOG
=========

1.0
---

 * Change `symfony-profiler-compare` to reduce several runs per side to their median, list runs far from the median under `outliers`, and report an `inconclusive` verdict when the leading metric has one
 * Add `symfony-profiler-triage` answering query count, duplicates, the most expensive statements, duration, exception state and logger counts for one request in a single call
 * Add `symfony-profiler-compare` tool that diffs the collector summary of two profiler profiles and returns a delta and a verdict
 * Add `RouterCollectorFormatter` to report redirects, redirecting route names, target hosts and paths without URL credentials, query strings or fragments
 * Add a config profiler collector formatter exposing PHP and Symfony versions, environment, debug mode and runtime diagnostics
 * Add `HttpClientCollectorFormatter` to list traced outbound calls of the `http_client` profiler collector without headers, bodies or secret-looking URL parts
 * Add a "When the profile does not explain it" section to the `symfony-profiler-debugging` skill, so the Monolog tools are reached when a profile does not explain the symptom
 * Add an investigation loop with an explicit stop condition for slow requests to the `symfony-profiler-debugging` skill, replacing the reading order that read as a menu of single lookups
 * Add `total` and `truncated` to `symfony-profiler-list`, ahead of the `profiles`; `limit` is capped at 500 (also for `limit=0`) and a negative `limit` is rejected
 * Add the `symfony-profiler-summary` tool: counts the latest top-level requests (500 by default, sub-requests and console commands skipped), reports how many failed (status 400 or above) and groups the failures by `METHOD STATUS path` without the query string, most frequent first, at most 20 groups, with `failing_requests_truncated`, so "what fails most" no longer takes paging through `symfony-profiler-list`. `truncated` says whether older requests were left out; `limit=0` looks at all of them
 * Add `symfony-messenger-failed` tool and `symfony-messenger-failures` skill: lists the messages in the Messenger failure transports grouped by cause (exception class, message pattern, failing application frame), with counts, sample messages, trace, retry counts and first/last failure time, so a rare real bug is not hidden behind a flood of one transient failure. Reads Doctrine transports (PHP serializer or Symfony Serializer) directly and read-only, without booting the kernel, and never instantiates a stored class (`unserialize()` with `allowed_classes => false`); other transports report an error pointing at `messenger:failed:show`
 * Add `FormCollectorFormatter` to list the forms of the `form` profiler collector with their failing fields and message templates, instead of the raw form data

0.14
----

 * Add constructor arguments to `symfony-service-detail`: the compiled container dump carries them but they were never read, so the services wired into a definition, such as the middleware list of a messenger bus, were invisible. Parameter names come from reflecting the constructor or factory method; scalar values are redacted when the name looks like a secret, including a DSN or URL, and also when the parameter cannot be identified at all
 * Add `symfony-dotenv-check` tool and `symfony-dotenv-diagnostics` skill: reports which `.env*` file declares each variable and whether it resolves at runtime, without ever returning a raw value (only a masked length + first/last-character preview), as a safe replacement for `bin/console debug:dotenv`, which prints fully resolved secrets in clear text. Requires `symfony/dotenv`
 * Add the definition flags `debug:container <id>` reports (`public`, `synthetic`, `lazy`, `shared`, `abstract`, `autowired`, `autoconfigured`) to `symfony-service-detail`

0.13
----

 * Add the `symfony-profiler-debugging`, `symfony-request-triage` and `symfony-service-inspection` skills, which used to ship from `symfony/ai-mate` itself and were therefore installed into projects that do not have this extension and cannot run the tools they describe
 * Mark the output of `symfony-profiler-list`, `symfony-profiler-get`, `symfony-services`, `symfony-service-detail` and the profiler resources as untrusted data, since request/response payloads, SQL queries and container metadata are frequently controlled by end users or third-party packages
 * Allow `ai_mate_symfony.cache_dir` to be a map of context name to cache directory, so a single Mate server can introspect the containers of multi-kernel (`APP_ID`) applications. `symfony-services` then returns the services grouped per context, `symfony-service-detail` reports the context a service was found in, and both accept an optional `context` filter parameter

0.7
---

 * Merge `symfony-profiler-search` into `symfony-profiler-list` with `from` and `to` date filter parameters
 * Remove `symfony-profiler-latest` tool (use `symfony-profiler-list` with `limit: 1` instead)
 * Add `query` parameter to `symfony-services` for filtering by service ID or class name
 * Add `@param` docblocks to all tool methods for AI-readable parameter descriptions
 * Add automatic detection of compiled container XML for kernels with custom class names
 * Add `DoctrineCollectorFormatter` to expose Doctrine DBAL query data (query count, execution times, SQL, duplicate detection) to AI via the profiler
 * Add optional TOON format encoding for `ServiceTool`, `ProfilerTool`, and `ProfilerResourceTemplate` to reduce token consumption

0.6
---

 * Add `MailerCollectorFormatter` to expose Symfony Mailer data (recipients, body preview, links, attachments, transport) to AI via the profiler
 * Add `TranslationCollectorFormatter` to expose Symfony Translation data (locale, fallback locales, message states) to AI via the profiler

0.3
---

 * Add profiler data access capabilities
 * Add `INSTRUCTIONS.md` with AI agent guidance for container introspection tools

0.1
---

 * Add bridge
