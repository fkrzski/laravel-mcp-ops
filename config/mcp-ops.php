<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Ability
    |--------------------------------------------------------------------------
    |
    | A Gate ability the authenticated user needs to see and call the tools.
    | Null leaves access to whatever guards the route of the MCP server.
    |
    */

    'ability' => null,

    /*
    |--------------------------------------------------------------------------
    | Tools
    |--------------------------------------------------------------------------
    |
    | Turn a tool off to hide it from every user. A tool left out of this
    | list is on, so a tool added by an update shows up on its own.
    |
    */

    'tools' => [
        'log-entries' => true,
        // Needs a source in the monolog format.
        'exceptions' => true,
        // Needs schedule.source.
        'schedule' => true,
        'health' => true,
        // Needs Horizon.
        'queues' => true,
        // Needs a source in the caddy or combined format.
        'requests' => true,
        // Needs slow_queries.source.
        'slow-queries' => true,
        // Needs queue.failed with a database driver or the file one.
        'failed-jobs' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Log sources
    |--------------------------------------------------------------------------
    |
    | The log files the tools read, keyed by the name the model picks. The
    | model only ever sends that name, never a path.
    |
    | - format: "monolog" (Laravel's log records), "console" (lines of
    |   artisan output, which carry no level), "caddy" (the JSON access log
    |   of Caddy or FrankenPHP) or "combined" (the access log of nginx or
    |   Apache). Only the requests tool counts the last two, as their lines
    |   hold the addresses and headers of the clients. "access" still reads
    |   as "caddy", as it did in 0.1.
    | - path: the full path of the log file, in any directory.
    | - rotation: "daily" reads the {name}-Y-m-d files next to path, as
    |   Laravel's daily channel writes them; "caddy", in the caddy format,
    |   the files Caddy's own output file rolls next to path.
    | - backups: without a rotation, how many rotated copies path.1 to
    |   path.N are read after path. 0 reads path alone.
    | - duration_unit: in the combined format, the unit of the time the
    |   server took that ends each line: "s", "ms" or "us". Left out, the
    |   requests have no times.
    |
    | Every file but path may be gzipped, such as path.1.gz, which takes
    | the zlib extension of PHP to read.
    |
    */

    'sources' => [
        'laravel' => [
            'format' => 'monolog',
            'path' => storage_path('logs/laravel.log'),
            'backups' => 0,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Schedule
    |--------------------------------------------------------------------------
    |
    | The schedule tool lists the tasks of your scheduler and reads when each
    | one last ran from a log source above. The recorder writes that log: a
    | "Scheduled task" record as each run starts, ends or is skipped. It and
    | the one of slow queries are the parts of the package that write, and
    | only once turned on.
    |
    | - record: turns the recorder on. Off, it listens to no task.
    | - channel: null writes storage/logs/schedule-runs.log, rotated daily and
    |   kept 14 days, and no channel of config/logging.php. A channel named
    |   here gets the records instead, if it takes the info level.
    | - source: the monolog source that holds the records, such as one at
    |   storage/logs/schedule-runs.log with the daily rotation, or a console
    |   source that holds the output of schedule:run, which tells the last
    |   run alone. Null hides the tool.
    | - tolerance_minutes: how long after its due time a run may start
    |   before the task counts as late.
    |
    */

    'schedule' => [
        'record' => false,
        'channel' => null,
        'source' => null,
        'tolerance_minutes' => 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Health
    |--------------------------------------------------------------------------
    |
    | The health tool tells the state of the application, its disk and
    | OPcache, and of the cache stores, queues and deploy steps listed here.
    | It only reads: a store or a queue of the database driver and the table
    | of a deploy step are read with a query.
    |
    | - cache_stores: stores of cache.stores it reads a key of, of any
    |   driver, such as ['redis', 'file']. A redis, memcached or file store
    |   comes with the stats of its servers or directory.
    | - queues: the queues it counts the jobs of, as queue:monitor takes them:
    |   connection:queue, or a queue alone on the default connection, such as
    |   ['redis:default'].
    | - cache_files: the most files of a file store it counts.
    | - release: the version of the application it tells, any string set by
    |   your deploy, such as env('APP_VERSION'), or null. The package does
    |   not guess it from git or files.
    | - disk_free_percent: warn once the disk storage_path() sits on has
    |   less free space than this share of it. 0 never warns.
    | - queue_wait_seconds: warn once the oldest pending job of a queue
    |   above has waited longer than this.
    | - deploy_steps: what your deploy runs once per file and records in a
    |   table, by a name of your choice. It warns about files the table does
    |   not hold. An empty list reads no table.
    |
    | A deploy step takes:
    |
    | - table and column: where the names of the files that ran are.
    | - paths: the directories of the files. List those of your packages and
    |   modules too: it finds none on its own.
    | - connection: the connection of the table, left out the default one.
    | - nested: true reads the subdirectories too, and the column then holds
    |   paths relative to the directory, such as 2026/12/fill_regions.
    |   Otherwise it holds file names, and only names with a _ count, as
    |   with migrations.
    | - exclude: passes over files whose relative path contains one of these.
    | - load: true loads a file that has not run and asks the object it
    |   returns its shouldOnce() and shouldRun(): one that answers false is
    |   not pending. Leave it out for plain scripts, as loading runs them.
    |
    */

    'health' => [
        'cache_stores' => [],
        'queues' => [],
        'cache_files' => 100_000,
        'release' => null,
        'disk_free_percent' => 10,
        'queue_wait_seconds' => 600,
        'deploy_steps' => [
            'migrations' => [
                'table' => 'migrations',
                'column' => 'migration',
                'paths' => [database_path('migrations')],
                'load' => true,
            ],

            // dragon-code/laravel-deploy-operations, with the table and path of config/deploy-operations.php.
            // 'operations' => [
            //     'table' => 'operations',
            //     'column' => 'operation',
            //     'paths' => [base_path('operations')],
            //     'nested' => true,
            //     'load' => true,
            // ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Slow queries
    |--------------------------------------------------------------------------
    |
    | This recorder logs each query slower than the threshold as a "Slow
    | query" warning, with its SQL but never the values in it, where in the
    | application it ran and what ran it. It and the one of the schedule are
    | the parts of the package that write, and only once turned on.
    |
    | - record: turns it on. Off, it listens to no query.
    | - threshold_ms: a query that takes longer than this is logged.
    | - channel: null writes storage/logs/slow-queries.log, rotated daily and
    |   kept 14 days, and no channel of config/logging.php. A channel named
    |   here, such as the one of laravel.log, gets the records instead.
    | - source: the monolog source above the slow-queries tool reads the
    |   records from, such as one at storage/logs/slow-queries.log with the
    |   daily rotation, whether or not record is on. Null hides the tool.
    |
    */

    'slow_queries' => [
        'record' => false,
        'threshold_ms' => 1000,
        'channel' => null,
        'source' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Masks
    |--------------------------------------------------------------------------
    |
    | Built-in masks applied before log text leaves the application. A mask
    | turned off sends that data to your AI provider as it stands.
    |
    */

    'masks' => [
        // Authorization headers, bearer tokens, key=, token= and similar URL parameters, Discord webhooks.
        'secrets' => true,
        'emails' => true,
        // IPv4 and IPv6.
        'ip_addresses' => true,
        // The "userId" Laravel adds to the context of a reported exception, and the key in a model tag of a queued job.
        'user_ids' => true,
        // Values in a database error: all of a query after "SQL:" but its shape, and the values its driver names.
        'sql_values' => true,
        // Quoted arguments of the calls in a stack trace.
        'call_arguments' => true,
    ],

    // Your own masks as regex => replacement, applied to the raw text before the built-in ones.
    'custom_masks' => [],

    /*
    |--------------------------------------------------------------------------
    | Limits
    |--------------------------------------------------------------------------
    |
    | How much one answer of a tool may hold. Fit them to the context of the
    | agents that read the logs.
    |
    */

    'limits' => [
        'default_entries' => 20,
        'max_entries' => 50,
        // The text of a page of log entries, of the samples of the exceptions and failed-jobs tools and of the exceptions of the queues tool.
        'page_characters' => 40_000,
        // A level or phrase that rarely matches would otherwise read a whole file of several GB in one call.
        // The exceptions, requests, slow-queries and failed-jobs tools read the whole period, so they count only as far back as this lets them.
        'scan_bytes' => 128 * 1024 * 1024,
        // One entry with its stack trace.
        'entry_characters' => 8_000,
        // One line of an entry, the message of an exceptions or failed-jobs group and the SQL of a slow-queries group.
        'line_characters' => 2_000,
        // One stack frame.
        'frame_characters' => 300,
        // Groups of the exceptions, slow-queries and failed-jobs tools.
        'default_groups' => 10,
        'max_groups' => 30,
        // Failed jobs on a page of the queues tool, and the jobs its metrics list.
        'default_jobs' => 10,
        'max_jobs' => 50,
        // Groups of the requests tool: one per route and method.
        'default_routes' => 20,
        'max_routes' => 100,
    ],

];
