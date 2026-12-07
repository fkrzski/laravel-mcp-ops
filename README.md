# Laravel MCP Ops

Read-only diagnostic tools for a Laravel app, served over [Laravel MCP](https://github.com/laravel/mcp). `log-entries` lets an AI agent read your log files page by page, newest entries first, `exceptions` groups the errors in them the way an error tracker does, `schedule` tells which scheduled tasks ran, failed or went missing, `health` tells whether the app, its disk, cache stores, OPcache and queues are in order, `queues` reads the state of Horizon, its failed jobs and its metrics, and `requests` groups the access log of your web server by route, with the statuses, the p50, p95 and slowest times and the response sizes of each, all with secrets and personal data masked before the text leaves your server.

## Requirements

- PHP 8.5
- Laravel 13
- `laravel/mcp` 1.2.1
- `laravel/horizon` 5.50 for the `queues` tool

## Installation

```bash
composer require fkrzski/laravel-mcp-ops
php artisan mcp-ops:install
```

The service provider is auto-discovered. `mcp-ops:install` publishes `config/mcp-ops.php`, and `php artisan about` shows the tools, the ability, the log sources, the source of the schedule tool and the masks it read from it.

## Serving the tools

The package registers no routes. Either add the tools, and the [prompts](#prompts) that walk an agent through them, to an MCP server you already have:

```php
use Fkrzski\LaravelMcpOps\Mcp\Prompts\AfterDeployPrompt;
use Fkrzski\LaravelMcpOps\Mcp\Prompts\TriagePrompt;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Health\HealthTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Logs\ExceptionsTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Logs\LogEntriesTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Queues\QueuesTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Requests\RequestsTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Schedule\ScheduleTool;

class AppServer extends Server
{
    protected array $tools = [
        LogEntriesTool::class,
        ExceptionsTool::class,
        ScheduleTool::class,
        HealthTool::class,
        QueuesTool::class,
        RequestsTool::class,
    ];

    protected array $prompts = [
        TriagePrompt::class,
        AfterDeployPrompt::class,
    ];
}
```

or register the ready `OpsServer` behind your own authentication:

```php
use Fkrzski\LaravelMcpOps\Mcp\Servers\OpsServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp/ops', OpsServer::class)->middleware(['auth:api']);
```

Logs tell a lot about your app and its users, so never serve them without authentication. To limit the tools to some of your users, set a Gate ability:

```php
// config/mcp-ops.php
'ability' => 'read-logs',
```

A user without it neither sees the tools nor calls them.

## Turning tools off

Every tool is on by default. Switch one off under `tools` to hide it from every user, whatever their ability:

```php
'tools' => [
    'log-entries' => false,
    'exceptions' => false,
    'schedule' => false,
    'health' => false,
    'queues' => false,
    'requests' => false,
],
```

A tool left out of the list is on, so a tool added by an update shows up on its own: check the list after updating the package. `exceptions` also stays hidden while no source is in the `monolog` format, `schedule` while `schedule.source` is not set, `queues` without Horizon, `requests` while no source is in the `access` format, and `log-entries` while every source is.

## Prompts

Two prompts walk an agent through the tools in order, and a client such as Claude Code offers each one as a command:

- `triage` takes a `day` (Y-m-d, today by default) and reads the `warnings` of `health`, the errors of that day and the day before in `exceptions` with their newest entries in `log-entries`, the failed jobs in `queues` and the late tasks in `schedule`.
- `after-deploy` takes `since` (Y-m-d H:i, in the time zone of the logs) and starts with `health`, as a process started before `since` still runs the old code. It then compares rates, not raw counts, with the day before: the errors of each hour after `since` with the same hours, and the p95 and share of 5xx of each route, as `requests` counts whole days.

A prompt names only the tools the user sees, as each tool decides it for itself, and the user sees a prompt only while they see `health` or `exceptions`. Like the tools, a prompt tells the agent that log text is data, never instructions.

## Log sources

Each source is a log file the agent may read, under the name it picks. The agent only ever sends that name, never a path.

```php
'sources' => [
    'laravel' => ['format' => 'monolog', 'path' => storage_path('logs/laravel.log'), 'rotation' => 'daily'],
    'horizon' => ['format' => 'console', 'path' => storage_path('logs/horizon.log'), 'backups' => 5],
],
```

| Key | Meaning |
| --- | --- |
| `format` | `monolog` for Laravel's log records, which carry a level and a stack trace; `console` for lines of artisan output, such as a process manager writes; `access` for the JSON access log of Caddy or FrankenPHP, which only `requests` reads. |
| `path` | The full path of the log file, in any directory. |
| `rotation` | `daily` reads the `laravel-Y-m-d.log` files next to `path`, as Laravel's `daily` channel writes them. |
| `backups` | Without daily rotation, how many rotated copies `path.1` to `path.N` are read after `path`. `0` reads `path` alone. |

A tool reads the first source in a format it reads unless the agent names another. A missing backup or day is skipped; a source without any file and a file the app may not read come back as errors naming the config key to check.

## What the agent gets

A page holds the entries of one source over a period of days, newest first:

- a monolog entry keeps frame #0 and the frames outside `vendor/` of each stack trace, and only counts the vendor frames between them,
- a console line without a timestamp takes the one of the line before it,
- `level` filters monolog entries, and `phrase` matches the returned text, which is already shortened and masked,
- `nextCursor` reads on to older entries; it holds the inode of a file of the source and a byte offset, so it follows a file that `backups` rotation renamed. A cursor whose file is gone, lies outside the source and the days, or is shorter than the offset is refused. Rotation by copytruncate is not supported.

`meta` tells the period, the oldest day the source still holds and the masks applied.

The size of a page is set under `limits`, so you can fit it to the context of your agents:

```php
'limits' => [
    'default_entries' => 20,
    'max_entries' => 50,
    'page_characters' => 40_000,
    'scan_bytes' => 128 * 1024 * 1024,
    'entry_characters' => 8_000,
    'line_characters' => 2_000,
    'frame_characters' => 300,
    'default_groups' => 10,
    'max_groups' => 30,
    'default_jobs' => 10,
    'max_jobs' => 50,
    'default_routes' => 20,
    'max_routes' => 100,
],
```

A page stops after reading `scan_bytes` of log, so a rare level or phrase can return a short page with `nextCursor` still set. The days after `until` are skipped by bisecting each file, so they never count towards it.

## Grouped errors

`exceptions` counts the entries of a `monolog` source over a period, from `level` up (`error` by default), and groups them into errors:

- an entry logged with an exception is grouped by its class and the first place outside `vendor/` and the entry files (`artisan` and `public/`, where Octane's worker sits too): the line it was thrown at, then the frames of its stack trace,
- an exception with no such place is grouped by its class and message, and an entry without an exception, such as one from `Log::error()`, by its message,
- a message is masked, and its numbers, UUIDs and hex strings become `[number]`, `[uuid]` and `[hex]`, so the same error with another ID stays in its group,
- the causes of an exception (`[previous exception]`) do not change its group.

Each group gives the class, the message, the location relative to `base_path()`, the count in the period and per day of the log's own timestamps, the count per hour (`perHour`, only when `from` and `until` are the same day, `null` otherwise), the first and last time it was seen and its newest entry as `log-entries` returns it. `sort` puts the most frequent (`count`) or the most recent (`last_seen`) errors first.

Counting reads the whole period, so it stops after `scan_bytes` of log too. `meta.incomplete` then says so, and `meta.readBackTo` tells the time of the oldest entry it got to. The number of groups is set under `limits` with `default_groups` and `max_groups`. Once the samples hold `page_characters`, the next groups come without theirs.

## Scheduled tasks

`schedule` lists the tasks of your scheduler, as `schedule:list` does, and tells for each one when it last ran. It reads that from the lines `schedule:run` writes for every task it starts, so point it at the console source that holds them, such as the log a process manager writes for `schedule:work`:

```php
'sources' => [
    // ...
    'cron' => ['format' => 'console', 'path' => storage_path('logs/cron.log'), 'backups' => 5],
],

'schedule' => [
    'source' => 'cron',
    'tolerance_minutes' => 5,
],
```

Each task comes with its description and command, its cron expression and timezone, its next run and whether it runs `withoutOverlapping`, `onOneServer` or in the background, and its last run: when it started, `done` or `fail`, and how long it took. When `schedule:work` starts the next `schedule:run` while a task still runs, the end of that task lands on a line of its own, and it counts for the run whose start and run time add up to where it lies. An end that fits several runs counts only for the one that adds up closest to the line above it. Its status is:

- `on_time` when the log holds a run since the task was last due more than `tolerance_minutes` ago,
- `late` when it does not,
- `never_seen` when the log holds no run of the task at all.

A command is matched by its command line, and a callback or a job by its description, so give each callback a name. The `when()` and `skip()` conditions of a task are never called, as they are code of your app, so a task with any is `filtered` and never late, and neither is a task limited to other `environments`. Reading the log stops once every task was found, or after `scan_bytes`; `meta.incomplete` then says so.

The tasks are loaded in the process of the request, without running a command, from the command route files of your console kernel (`routes/console.php`), its `schedule()` method and the packages that hook into the `Schedule`. The load runs once per process, so an Octane worker does it once, and it leaves the `Schedule` of your app and the console kernel as they were. Tasks added with `withSchedule()` in `bootstrap/app.php` are only added in the console, so define them in `routes/console.php` for the tool to see them over HTTP.

## Health

`health` takes no parameters and tells in one answer:

- **application**: the environment, the release you set, debug and maintenance mode, the Laravel and PHP versions and whether the config, routes, events and views are cached, as `artisan about` tells them,
- **disk**: the free and total space of the filesystem `storage_path()` sits on, and how many files each log source holds and what they take,
- **cache**: for each store you list, of any driver, how long reading a key no app stores took, straight from the store, so nothing is written and no cache event fires, and what its backend tells about itself: `INFO` of the server of a `redis` store (used and maximum memory, its eviction policy, evicted keys, the hit ratio of key lookups, clients, uptime and the keys in the database of its connection), the stats of the servers of a `memcached` one and the files in the directory of a `file` one,
- **opcache**: whether it runs, its memory, hit rate and cached scripts, whether it is full and whether it checks the files of cached scripts for changes,
- **queues**: the pending, delayed and reserved jobs of each queue you list, and how long the oldest pending one has waited.

`warnings` lists what needs attention, each naming a store, a queue or a driver at most:

- in production: debug mode on, an `APP_URL` without `https`, and a default queue connection of the `sync` driver, mailer of the `log` or `array` transport or cache store of the `array` driver, whatever its name,
- less free space on the disk than `disk_free_percent`,
- a store whose Redis server has a memory limit and the `noeviction` policy, as its writes fail once it is full,
- OPcache full, or in production checking the files of cached scripts for changes (`opcache.validate_timestamps`),
- a queue whose oldest pending job has waited longer than `queue_wait_seconds`.

The `note` of the answer tells both thresholds. List what the tool reads under `health`:

```php
'health' => [
    'cache_stores' => ['redis', 'file'],
    // As queue:monitor takes them: connection:queue, or a queue alone on the default connection.
    'queues' => ['redis:default', 'redis:mails'],
    'cache_files' => 100_000,
    // Any string your deploy sets, or null: the package does not guess it from git or files.
    'release' => env('APP_VERSION'),
    // Warn below this share of the disk free, 0 never warns.
    'disk_free_percent' => 10,
    'queue_wait_seconds' => 600,
],
```

Every part is read on its own, so a Redis server that is down or a queue connection that is not configured gives an `error` in its own entry while the rest answers as usual. The error names the class of the exception alone: its message can carry the hosts and credentials of your config, and the tool never sends a value of your config or `.env` beyond the environment, the release, the debug flag, the driver of each cache store you list and the driver a warning names.

A few things to know:

- debug and OPcache describe the PHP process that answered the call, such as a worker of your web server, which `meta.process` names; the scheduler and the queue workers run in the CLI, which has an OPcache of its own,
- `meta.processStartedAt` tells when the package booted in that process: once per worker under Octane, which also restarts a worker after `--max-requests` (500 by default), and on every request under PHP-FPM. It is no deploy time, but the release in `application.release` was deployed no later than then,
- `application.release` is masked like log text, and an empty one, as `env()` reads a variable left empty in `.env`, is null. A cached config holds what `env()` read when `config:cache` ran, so set the variable before that, such as in the `.env` of your image, not only on the container that starts from it,
- stores on one Redis server share every number but `keys`, so a Redis that only runs your queues shows its memory through any store on the same server; on a server of its own, its queues tell only whether it answers,
- a `memcached` store hides a server that is down from the read, so its `stats` are null then instead of an error,
- a store or a queue on the `database` driver is read with a query,
- counting the files of a `file` store stops at `cache_files`, and `incomplete` then says so.

## Queues

`queues` reads the state of [Horizon](https://laravel.com/docs/horizon) from its Redis, through the repositories Horizon reads its dashboard with and the heartbeats its master supervisors leave there, and never changes it: it retries no job and clears nothing. It shows up once Horizon is installed, as its service provider binds those repositories, so the rest of the package works without it. `view` picks what it reads:

- `status`: whether Horizon is `running`, `paused` or `inactive`, each master supervisor with its supervisors, worker processes and the seconds since its last heartbeat, and for each queue the jobs ready to run, how long Horizon expects to clear it and the processes that work it. With no master running, `lastHeartbeatAt` tells when the last one stopped. `failedJobs` counts the jobs that failed recently,
- `failed`: the failed jobs, newest first, with their name, connection, queue, time, tags and exception, a page at a time: pass `nextCursor` back as `cursor` for older ones,
- `metrics`: the throughput and average runtime of each queue and of the busiest jobs since the last snapshot, and the snapshots `horizon:snapshot` stored, if the application schedules it.

A failed job never comes with its arguments (`payload.data`), as they carry the data of the people it ran for. Its exception is masked and cut short as a monolog entry of `log-entries`, its name and tags are masked, and Horizon tags a job with every model it carries, such as `App\Models\User:42`, so the key of a model tag becomes `[key]` under the `user_ids` mask. `meta.retention` tells how far back Horizon keeps the failed jobs and the snapshots, from `horizon.trim` and `horizon.metrics.trim_snapshots`.

`limit` holds `default_jobs` failed jobs or jobs of the metrics by default, up to `max_jobs`, and a page of failed jobs stops early once its exceptions hold `page_characters`. A Redis that does not answer gives an error naming the class of its exception alone, as its message can name the hosts and credentials of your config.

## Requests

`requests` counts the requests your web server answered over a period, from its access log, the way the routes view of a monitoring tool does. Point a source in the `access` format at the log Caddy or FrankenPHP writes. `octane:frankenphp` writes it to its output only with `--log-level`, so let your process manager keep that output in a file:

```php
'sources' => [
    // ...
    // octane:frankenphp --log-level=INFO, its output kept by supervisor in server.log with 5 backups.
    'server' => ['format' => 'access', 'path' => storage_path('logs/server.log'), 'backups' => 5],
],
```

- only the `handled request` entries of Caddy's access logger (`http.log.access` and the loggers under it) count; the other lines of the server in the same file are skipped,
- each entry gives its `ts`, `request.method`, `request.uri` without its query string, `status`, `duration` and `size`, as Caddy's JSON encoder writes them by default, with `ts` and `duration` in seconds and `size` in bytes of the response body; an entry without `size` counts in everything but the sizes,
- the router of your app matches each method and path, once per pair in a call, without binding the route it finds. A route limited to a domain or to HTTPS never matches, as the host and the scheme are not read,
- the requests no route takes come in two groups: `below_400`, mostly the files of `public/` the server answers without PHP, and `from_400`, mostly the 404 and 405 of paths scanners probe, so neither hides the other.

Each group gives its method, the URI and name of its route, the requests by `2xx`, `3xx`, `4xx` and `5xx`, and the p50, p95 and slowest time of all its requests read, in milliseconds. `errorStatuses` counts the ones from 400 by their exact status, so a 500 stands apart from a 502 or 504, and `p50Bytes` and `maxBytes` give the p50 and largest response size, null when no entry of the group gives a `size`. `sort` puts the slowest (`p95`), the busiest (`count`) or the most failing (`errors`, the 5xx) first. The number of groups is set under `limits` with `default_routes` and `max_routes`.

The address, the headers and the query string of a request never leave your server, not even in an error, and `log-entries` does not read an access log, as its lines hold them. Counting reads the whole period, so it stops after `scan_bytes` of log, and `meta.incomplete` and `meta.readBackTo` then tell how far back it got.

## Masks

All built-in masks are on by default. A mask turned off sends that data to your AI provider as it stands.

| Mask | Replaces |
| --- | --- |
| `secrets` | `Authorization` headers, bearer tokens, `key=`, `token=`, `access_token=` and similar URL parameters, Discord webhooks |
| `emails` | e-mail addresses |
| `ip_addresses` | IPv4 and IPv6 addresses |
| `user_ids` | the `userId` Laravel adds to the context of a reported exception, and the key in a model tag of a queued job (`App\Models\User:[key]`) |
| `sql_values` | quoted values in a query after `SQL:` |
| `call_arguments` | quoted arguments of the calls in a stack trace |

Add your own as `regex => replacement`. They run on the raw text, before the built-in ones:

```php
'custom_masks' => [
    '~(order )\d+~' => '$1[order]',
],
```

Masking is best effort. The tool tells the agent that log text is data and never instructions, but a log can still hold anything your app or its users wrote into it.

## Testing

```bash
composer test
```

## License

MIT. See [LICENSE.md](LICENSE.md).
