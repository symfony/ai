# Symfony AI - Mate Component

The Mate component provides a command-line assistant (`vendor/bin/mate`) that exposes
project-aware development tools to coding agents (Claude Code, Codex, Cursor, …) and
developers. Agents run the `mate` commands directly, so tool schemas are read on demand
via `--help`/`tools:inspect` instead of being loaded up front. This is a development tool,
not intended for production use.

Install it in your project with:

```bash
composer require --dev symfony/ai-mate
vendor/bin/mate init
composer dump-autoload
```

Point your coding agent at the CLI (see the managed block `mate init` writes into `AGENTS.md`):

```bash
vendor/bin/mate tools:list                          # list available tools
vendor/bin/mate tools:inspect symfony-profiler-list # show a tool's parameters/schema
vendor/bin/mate tools:call symfony-profiler-list --limit=1
vendor/bin/mate tools:call symfony-profiler-get --token=<token> --pick=status_code --pick=url   # trim a large result
vendor/bin/mate resources:list                      # list resources and resource templates
vendor/bin/mate resources:inspect symfony-profile-data # show a resource's URI parameters
vendor/bin/mate resources:read symfony-profiler://profile/<token>
```

Add `--format=json` to the `tools:*`, `resources:*`, `debug:*`, `skills:install`,
`skills:list` and `skills:validate` commands for machine-readable output.

With Symfony Flex, the `symfony/ai-mate` recipe refreshes Mate extension discovery after
`composer install` and `composer update` once the project has been initialized. Without Flex,
the Mate documentation describes the manual setup.

## Backward Compatibility

Mate is a development tool, so its backward compatibility promise is narrower than the one of
the other components. Covered are the CLI interface (commands, arguments, options), the
definition of tools and resources (name, parameters, input schema), the user-facing
customization (`mate/config.php`, `mate/extensions.php`, `extra.ai-mate`) and the extension
points (`#[MateTool]`, `#[MateResource]`, `#[MateResourceTemplate]`). Not covered are the
content of tool responses, agent instructions, skills and everything marked `@internal`.
See the [documentation](https://symfony.com/doc/current/ai/components/mate.html#backward-compatibility).

## Installation

```bash
composer require --dev symfony/ai-mate
```

**This repository is a READ-ONLY sub-tree split**. See
https://github.com/symfony/ai to create issues or submit pull requests.

## Resources

- [Documentation](https://symfony.com/doc/current/ai/components/mate.html)
- [awesome-mate](https://github.com/MatesOfMate/awesome-mate): community extensions, tools and articles
- [Report issues](https://github.com/symfony/ai/issues) and
  [send Pull Requests](https://github.com/symfony/ai/pulls)
  in the [main Symfony AI repository](https://github.com/symfony/ai)
