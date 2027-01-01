# Laravel MCP Ops

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="art/banner-dark.svg">
  <img src="art/banner-light.svg" alt="Laravel MCP Ops — composer require fkrzski/laravel-mcp-ops">
</picture>

[![License](https://img.shields.io/packagist/l/fkrzski/laravel-mcp-ops.svg?style=for-the-badge)](https://packagist.org/packages/fkrzski/laravel-mcp-ops)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/fkrzski/laravel-mcp-ops.svg?style=for-the-badge)](https://packagist.org/packages/fkrzski/laravel-mcp-ops)
[![Total Downloads](https://img.shields.io/packagist/dt/fkrzski/laravel-mcp-ops.svg?style=for-the-badge)](https://packagist.org/packages/fkrzski/laravel-mcp-ops)
[![Tests](https://img.shields.io/github/actions/workflow/status/fkrzski/laravel-mcp-ops/tests.yml?branch=master&label=tests&style=for-the-badge)](https://github.com/fkrzski/laravel-mcp-ops/actions/workflows/tests.yml)

Read-only diagnostic tools for a Laravel app, served over [Laravel MCP](https://github.com/laravel/mcp): an AI agent reads your logs and the errors in them, your scheduled tasks, the health of the app, its Horizon queues and failed jobs, the requests your web server answered and its slow queries, with secrets and personal data masked before the text leaves your server.

It powers the production diagnostics of [Dead by Stats](https://deadbystats.eu).

- `log-entries` pages through your log files, newest entries first, with stack traces cut to your own frames.
- `exceptions` groups the errors in them the way an error tracker does, per day and per hour.
- `schedule` tells which scheduled tasks ran, failed, were skipped or went missing, and how often over a period.
- `health` tells whether the app, its disk, cache stores, OPcache and queues are in order and the migrations of the last deploy ran, and warns about what is not.
- `queues` reads the state of Horizon, its failed jobs and its metrics, never their arguments.
- `failed-jobs` groups the jobs in Laravel's own store of failed jobs by job, exception and place, per day and per hour, with or without Horizon.
- `requests` groups the access log of Caddy or FrankenPHP by route, with statuses, p50, p95 and slowest times.
- `slow-queries` groups the slow queries the recorder logged by their SQL, with their total, p50, p95 and slowest times and where they ran.
- `triage` and `after-deploy` prompts walk an agent through the tools in order.
- Every tool only reads, sizes its answers to limits you set, and can be limited to a Gate ability.
- Two opt-in recorders log each run of a scheduled task, and each slow query with its SQL but none of its values, where it ran and what ran it. They are the parts of the package that write, and only once you turn them on.

## Requirements

- PHP **8.5+**
- Laravel **13+**
- `laravel/mcp` **1.2.1+**
- `laravel/horizon` **5.50+** for the `queues` tool

## Installation

```bash
composer require fkrzski/laravel-mcp-ops
php artisan mcp-ops:install
```

The service provider is auto-discovered. `mcp-ops:install` publishes `config/mcp-ops.php`, where you set the log files the tools may read, and `php artisan about --only=mcp_ops` shows what the package sees.

## Quick start

The package registers no routes. Serve the ready `OpsServer` behind your own authentication, or add the tools and prompts to an MCP server you already have:

```php
use Fkrzski\LaravelMcpOps\Mcp\Servers\OpsServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp/ops', OpsServer::class)->middleware(['auth:api']);
```

Logs tell a lot about your app and its users, so never serve them without authentication.

## Documentation

Full documentation lives at **[docs.fkrzski.dev/laravel-mcp-ops](https://docs.fkrzski.dev/laravel-mcp-ops)**:

- [Configuration](https://docs.fkrzski.dev/laravel-mcp-ops/configuration) — serving the tools, the Gate ability, turning tools off, log sources and limits.
- [Logs and errors](https://docs.fkrzski.dev/laravel-mcp-ops/logs) — how `log-entries` pages through a log and how `exceptions` groups its errors.
- [Scheduled tasks](https://docs.fkrzski.dev/laravel-mcp-ops/schedule) — the recorder of scheduled runs, and how `schedule` tells late, failed and skipped tasks.
- [Health](https://docs.fkrzski.dev/laravel-mcp-ops/health) — what `health` reads and the warnings it raises.
- [Queues](https://docs.fkrzski.dev/laravel-mcp-ops/queues) — the views of `queues` over Horizon.
- [Failed jobs](https://docs.fkrzski.dev/laravel-mcp-ops/failed-jobs) — how `failed-jobs` groups the jobs Laravel gave up on.
- [Requests](https://docs.fkrzski.dev/laravel-mcp-ops/requests) — how `requests` groups an access log by route.
- [Slow queries](https://docs.fkrzski.dev/laravel-mcp-ops/slow-queries) — the recorder of slow queries, what a record holds and how `slow-queries` groups the records.
- [Prompts](https://docs.fkrzski.dev/laravel-mcp-ops/prompts) — `triage` and `after-deploy`.
- [Masking](https://docs.fkrzski.dev/laravel-mcp-ops/masking) — the built-in masks, masks of your own, and where masking stops.
- [API reference](https://docs.fkrzski.dev/laravel-mcp-ops/api-reference) — every tool and prompt with its arguments, the install command and the errors.

## License

MIT. See [LICENSE.md](LICENSE.md).
