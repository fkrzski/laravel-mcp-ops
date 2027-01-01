# Changelog

All notable changes to `laravel-mcp-ops` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- `ScheduleRunRecorder` logs each run of a scheduled task as `info` records `Scheduled task` with its state, start and time, and each skip with its reason, to `storage/logs/schedule-runs.log` or to the `channel` named. It stays off until `mcp-ops.schedule.record` turns it on, and `php artisan about` shows where it writes ([#34](https://github.com/fkrzski/laravel-mcp-ops/issues/34)).
- `schedule` (`ScheduleTool`) reads those records when `mcp-ops.schedule.source` names a `monolog` source: `lastSkip` tells when and why a task was skipped, and `from` and `until` sum up its runs in `history`. A task with a `when()` or `skip()` can then be `late` too ([#34](https://github.com/fkrzski/laravel-mcp-ops/issues/34)).
- `failed-jobs` (`FailedJobsTool`) groups the failed jobs in the store of `queue.failed` over a period by job, exception class and location, with or without Horizon and never with their arguments. It is on by default for the `database`, `database-uuids` and `file` drivers, and `tools.failed-jobs` turns it off ([#33](https://github.com/fkrzski/laravel-mcp-ops/issues/33)).
- `from` and `until` of `exceptions`, `failed-jobs`, `log-entries`, `requests`, `schedule` and `slow-queries` take a time as well as a day, `Y-m-d H:i` or `Y-m-d H:i:s`, and each covers all it names. `meta.readBackTo` goes into `until` as it is, to read on where a call stopped at `scan_bytes` ([#31](https://github.com/fkrzski/laravel-mcp-ops/issues/31)).

### Changed

- `after-deploy` compares the time since the deploy with the same hours before it, moved back by whole days, rather than whole days that mix in the hours before the deploy ([#31](https://github.com/fkrzski/laravel-mcp-ops/issues/31)).
- `perHour` counts any period within one day, whole or not ([#31](https://github.com/fkrzski/laravel-mcp-ops/issues/31)).
- `triage` calls `failed-jobs` when the user sees it, and `queues` otherwise. A server with a tool list of its own needs `FailedJobsTool` in it, as the prompt names the tool either way ([#33](https://github.com/fkrzski/laravel-mcp-ops/issues/33)).
- `schedule` answers `lastSkip`, `history`, `meta.from` and `meta.until` with `null` while its source holds the output of `schedule:run` ([#34](https://github.com/fkrzski/laravel-mcp-ops/issues/34)).
- **BC break.** `ScheduleConfig`, `ScheduleService`, `ScheduleTool`, `SlowQueryRecorder`, `ScheduledTaskDto` and `ScheduleMetaDto` take other constructor arguments. Code that builds one itself rather than through the container must pass them ([#34](https://github.com/fkrzski/laravel-mcp-ops/issues/34)).
- **BC break.** `LogFormat::time()` replaces `day()` and tells the time of a line, `Y-m-d H:i:s`. `LogPeriod` holds its first and last second, and `LogPeriod::wholeLog()` takes the oldest day, so code that calls them must follow ([#31](https://github.com/fkrzski/laravel-mcp-ops/issues/31)).

### Fixed

- A log record up to five minutes out of order, such as a request Apache logs once it is answered, counts at both ends of a period, where reading stopped at the first older one ([#31](https://github.com/fkrzski/laravel-mcp-ops/issues/31)).

## [0.4.0] - 2026-12-30

### Added

- `health` (`HealthTool`) tells for each step of `mcp-ops.health.deploy_steps` which files its table does not record and warns about them, and `after-deploy` names them as a likely cause of new errors. Migrations are read by default, also with a config published before, and the operations of `laravel-deploy-operations` are in the config to uncomment ([#29](https://github.com/fkrzski/laravel-mcp-ops/issues/29)).

### Fixed

- `SlowQueryRecorder` writes a string in double quotes as `?` on MySQL and MariaDB, where it took it for a name and logged its value. Under `ANSI_QUOTES` the names in double quotes become `?` too, and the records already written keep their values.
- `SlowQueryRecorder` takes a backslash for an escape only when the session of the query does, and before a line break too. A string such as `'C:\'` on PostgreSQL and SQLite no longer lets the next value through.
- `SlowQueryRecorder` writes a comment as `/*?*/`, but keeps an optimizer hint, and a `$$…$$` string of PostgreSQL as `?`. A quote in a comment, or in a name in brackets on SQLite and SQL Server, no longer lets the next value through.
- `sql_values` (`LogRedactionService`) replaces a string in double quotes in a query of MySQL or MariaDB, where it kept a single word as a name. It tells them by the driver of the connection the error names, or by the backticks in the query when the config does not hold that connection.
- `sql_values` replaces the whole of a value a database driver names, where a quote, a bracket or a line break in it let the rest through. The query PostgreSQL repeats after `LINE 1:` and what a database could not read after `near` go too.
- `sql_values` replaces the strings of a JSON binding on PostgreSQL, SQLite and SQL Server, and a word before a `(` that is no common function, such as the end of `Jane Doe(admin)`. The functions of an application become `?` with it.

## [0.3.0] - 2026-12-21

### Added

- `SlowQueryRecorder` logs each query slower than `mcp-ops.slow_queries.threshold_ms` as a `warning` record `Slow query` with its time, connection, SQL without values, location and origin, to `storage/logs/slow-queries.log` or to the `channel` named. It stays off until `record` turns it on, and `php artisan about` shows its threshold and channel ([#22](https://github.com/fkrzski/laravel-mcp-ops/issues/22)).
- `slow-queries` (`SlowQueriesTool`) groups the `Slow query` records of the source named in `mcp-ops.slow_queries.source` by connection and SQL, with their count per day, their total, p50, p95 and slowest times, and the five places and origins that ran the most of them. A list of placeholders, the rows of an insert and a run of whitespace each count as one, so a query that takes more ids lands in the same group ([#23](https://github.com/fkrzski/laravel-mcp-ops/issues/23)).

## [0.2.0] - 2026-12-16

### Added

- `rotation` `caddy` (`LogSource`) reads, after `path`, the files Caddy's own `output file` rolls next to it, newest first, and opens only those that can hold a day of the period ([#11](https://github.com/fkrzski/laravel-mcp-ops/issues/11)).
- `LogReaderService` reads a gzipped file of a source as the file it was, such as `path.N.gz` as `path.N`, and ends the read as incomplete at one that inflates to more than `scan_bytes`. It needs `ext-zlib`, now in `suggest` ([#11](https://github.com/fkrzski/laravel-mcp-ops/issues/11)).
- `health` (`HealthTool`) counts the rolls of Caddy and the gzipped files of each source in `disk.logs`, at what they take on disk ([#11](https://github.com/fkrzski/laravel-mcp-ops/issues/11)).
- The `combined` format (`CombinedFormat`) reads the access log of nginx or Apache for `requests`, and with it `common`, nginx's `main` and Apache's `combinedio`, which start as it does. `duration_unit` (`s`, `ms` or `us`) names the unit of the time the server took that ends each line, without which its requests have no times ([#17](https://github.com/fkrzski/laravel-mcp-ops/issues/17)).

### Changed

- **BC break.** `LogSource` takes a `LogRotationEnum` as `rotation` in place of `daily`, and `fileNames()` is `periodFiles()`, which lists only the files that exist. Code that builds a `LogSource` itself rather than through `mcp-ops.sources` must pass `rotation` ([#11](https://github.com/fkrzski/laravel-mcp-ops/issues/11)).
- **BC break.** The `access` format is `caddy`, and `LogFormatEnum::Access` is `LogFormatEnum::Caddy`. `access` in `mcp-ops.sources` still reads as `caddy`, so only code that names the case must update ([#17](https://github.com/fkrzski/laravel-mcp-ops/issues/17)).
- `requests` (`RequestsTool`) answers `p50Ms`, `p95Ms` and `maxMs` with `null` for a group the log gives no time for, as `HandledRequestDto::duration` is then `null` ([#17](https://github.com/fkrzski/laravel-mcp-ops/issues/17)).

## [0.1.2] - 2026-12-13

### Fixed

- `health` (`HealthTool`) answers `opcache.usedMemory` with `null` when PHP reports it below zero, as PHP 8.5.9 and older do in the threads of a ZTS build such as FrankenPHP ([#8](https://github.com/fkrzski/laravel-mcp-ops/issues/8)).
- `sql_values` (`LogRedactionService`) keeps only the keywords, functions, operators and quoted names of a query after `SQL:`, where Laravel writes the bindings without quotes, and masks the values a database driver names in its message, such as MySQL's `Duplicate entry '?'` and PostgreSQL's `Key (email)=(?)`. The quoted names of keys and columns in a line with `SQLSTATE[` go with them ([#9](https://github.com/fkrzski/laravel-mcp-ops/issues/9)).

## [0.1.1] - 2026-12-10

### Changed

- `OpsServer` answers `initialize` with the version of the package Composer installed, such as `dev-master` for an install from a branch. It reads it through `composer-runtime-api` `^2.2`, so the package needs Composer 2.2 or newer ([#4](https://github.com/fkrzski/laravel-mcp-ops/issues/4)).

### Fixed

- `LogReaderService` reads each 1 MB block of a log file whole when a stream wrapper serves the file, as vfsStream or `dg/bypass-finals` do in the tests of an app, where one `fread()` returns 8 KB. A file that gets shorter while it is read, as copytruncate leaves it, ends in `UnreadableLogException` instead of wrong records ([#5](https://github.com/fkrzski/laravel-mcp-ops/issues/5)).

## [0.1.0] - 2026-12-07

### Added

- `log-entries` (`LogEntriesTool`) pages through the `monolog` and `console` log sources newest first, by period, level and phrase, with stack traces cut to the app's own frames. A `nextCursor` picks up where a page stopped.
- `exceptions` (`ExceptionsTool`) groups the errors of a `monolog` source by exception class and first frame outside `vendor/`, counted per day, or per hour over a single day, with the newest entry of each group.
- Stack traces logged on Windows read like any other: their paths come with slashes and relative to the application, and their vendor frames are cut.
- `schedule` (`ScheduleTool`) lists the scheduled tasks with their next run and their last run in the log of `schedule:run`, and marks those that are `late` or `never_seen`.
- `health` (`HealthTool`) tells whether the app, its disk, cache stores, OPcache and queues are in order, and warns about what is not, such as debug mode in production or a job waiting too long.
- `queues` (`QueuesTool`) reads the status of Horizon, its failed jobs and its metrics, never the arguments of a job.
- `requests` (`RequestsTool`) groups the access log of Caddy or FrankenPHP by route, with statuses, p50, p95 and slowest times and response sizes. It never returns the addresses, headers or query strings of the requests.
- `triage` (`TriagePrompt`) and `after-deploy` (`AfterDeployPrompt`) walk an agent through the tools it may call, for one day or since a deploy.
- `OpsServer` serves every tool and prompt. The package registers no routes, so the app serves it behind its own authentication.
- Every tool masks secrets, e-mail addresses, IP addresses, user IDs, SQL values and call arguments in what it returns. `mcp-ops.masks` turns a mask off and `mcp-ops.custom_masks` adds regexes of your own.
- `mcp-ops.ability` limits the tools to a Gate ability, `mcp-ops.tools` turns single tools off and `mcp-ops.limits` caps the size of every answer.
- `mcp-ops:install` publishes `config/mcp-ops.php`, and `php artisan about` shows what the package sees in an `Mcp Ops` section.

[Unreleased]: https://github.com/fkrzski/laravel-mcp-ops/compare/0.4.0...HEAD
[0.4.0]: https://github.com/fkrzski/laravel-mcp-ops/compare/0.3.0...0.4.0
[0.3.0]: https://github.com/fkrzski/laravel-mcp-ops/compare/0.2.0...0.3.0
[0.2.0]: https://github.com/fkrzski/laravel-mcp-ops/compare/0.1.2...0.2.0
[0.1.2]: https://github.com/fkrzski/laravel-mcp-ops/compare/0.1.1...0.1.2
[0.1.1]: https://github.com/fkrzski/laravel-mcp-ops/compare/0.1.0...0.1.1
[0.1.0]: https://github.com/fkrzski/laravel-mcp-ops/releases/tag/0.1.0
