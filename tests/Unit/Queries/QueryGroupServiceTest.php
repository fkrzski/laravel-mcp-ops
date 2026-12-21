<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Dto\Logs\LogPeriodMetaDto;
use Fkrzski\LaravelMcpOps\Dto\Queries\QueryGroupDto;
use Fkrzski\LaravelMcpOps\Dto\Queries\QueryGroupsDto;
use Fkrzski\LaravelMcpOps\Dto\Queries\SlowQueryQueryDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\MaskEnum;
use Fkrzski\LaravelMcpOps\Enums\Queries\QuerySortEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;
use Fkrzski\LaravelMcpOps\Services\Logs\LogReaderService;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Services\Queries\QueryGroupService;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\Support\Logs\LogSources;
use Fkrzski\LaravelMcpOps\Support\Percentiles;
use Fkrzski\LaravelMcpOps\Support\Queries\SlowQueryConfig;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;
use Illuminate\Support\Facades\File;

mutates(QueryGroupService::class, Percentiles::class);

beforeEach(function (): void {
    $this->logDirectory = logDirectory();
});

afterEach(function (): void {
    File::deleteDirectory($this->logDirectory);
});

/**
 * The groups of the slow queries in slow-queries.log, which is in the monolog format, while cron.log is not.
 */
function groupSlowQueries(
    string $from = '2026-12-21',
    ?string $until = null,
    QuerySortEnum $sort = QuerySortEnum::Total,
    int $limit = 10,
    ?LogLimits $limits = null,
    ?LogRedactionService $redaction = null,
    ?string $source = 'slow-queries',
): QueryGroupsDto {
    $limits ??= logLimits();
    $redaction ??= new LogRedactionService(MaskEnum::cases(), []);
    $directory = test()->logDirectory;
    $sources = new LogSources([
        new LogSource('slow-queries', LogFormatEnum::Monolog, $directory.'/slow-queries.log'),
        new LogSource('cron', LogFormatEnum::Console, $directory.'/cron.log'),
    ]);

    return new QueryGroupService(new LogReaderService($limits), monologRecordService($limits, $redaction), $redaction, $sources, $limits, new SlowQueryConfig(false, 1000, null, $source))->groups(new SlowQueryQueryDto(
        period: LogPeriod::fromInput($from, $until ?? $from),
        sort: $sort,
        limit: $limit,
    ));
}

/**
 * @param  list<string>  $records
 */
function writeSlowQueries(array $records): void
{
    writeLogFile(test()->logDirectory, 'slow-queries.log', $records);
}

/**
 * @return list<string>
 */
function slowQuerySqls(QueryGroupsDto $groups): array
{
    return array_map(static fn (QueryGroupDto $group): string => $group->sql, $groups->groups);
}

it('groups the slow queries of the period by connection and SQL', function (): void {
    writeSlowQueries([
        slowQueryLogRecord('2026-12-19 23:00:00'),
        slowQueryLogRecord('2026-12-20 09:00:00', ['ms' => 1_200.5]),
        slowQueryLogRecord('2026-12-21 10:00:00', ['ms' => 3_000.25, 'location' => 'app/Jobs/SyncOrders.php:31', 'origin' => 'App\\Jobs\\SyncOrders']),
        slowQueryLogRecord('2026-12-21 10:05:00', ['ms' => 1_800.0, 'connection' => 'pgsql']),
        slowQueryLogRecord('2026-12-21 10:10:00', ['ms' => 2_000, 'sql' => 'select count(*) from `users`'], without: ['location'], extra: ['traceId' => 'a1b2']),
    ]);

    $groups = groupSlowQueries(from: '2026-12-20', until: '2026-12-21');

    expect($groups->meta)->toEqual(new LogPeriodMetaDto('slow-queries', '2026-12-20', '2026-12-21', oldestDay: '2026-12-19', masks: array_column(MaskEnum::cases(), 'value'), customMasks: 0, incomplete: false, readBackTo: null))
        ->and($groups->groups)->toEqual([
            new QueryGroupDto('mysql', 'select * from `orders` where `id` = ?', 2, ['2026-12-20' => 1, '2026-12-21' => 1], null, 4_200.75, 1_200.5, 3_000.25, 3_000.25, ['app/Jobs/SyncOrders.php:31' => 1, 'app/Services/OrderService.php:88' => 1], ['App\\Jobs\\SyncOrders' => 1, 'GET orders/{order}' => 1]),
            new QueryGroupDto('mysql', 'select count(*) from `users`', 1, ['2026-12-21' => 1], null, 2_000.0, 2_000.0, 2_000.0, 2_000.0, [], ['GET orders/{order}' => 1]),
            new QueryGroupDto('pgsql', 'select * from `orders` where `id` = ?', 1, ['2026-12-21' => 1], null, 1_800.0, 1_800.0, 1_800.0, 1_800.0, ['app/Services/OrderService.php:88' => 1], ['GET orders/{order}' => 1]),
        ])
        ->and($groups->totalGroups)->toBe(3);
});

it('counts the queries of a single day per hour as well, oldest first', function (): void {
    writeSlowQueries([
        slowQueryLogRecord('2026-12-20 23:00:00'),
        slowQueryLogRecord('2026-12-21 00:10:00'),
        slowQueryLogRecord('2026-12-21 09:10:00'),
        slowQueryLogRecord('2026-12-21 14:10:00'),
        slowQueryLogRecord('2026-12-21 14:20:00'),
    ]);

    expect(groupSlowQueries()->groups[0])
        ->perDay->toBe(['2026-12-21' => 4])
        ->perHour->toBe(['00' => 1, '09' => 1, '14' => 2])
        ->and(groupSlowQueries(from: '2026-12-20', until: '2026-12-21')->groups[0])
        ->perDay->toBe(['2026-12-20' => 1, '2026-12-21' => 4])
        ->perHour->toBeNull();
});

it('tells the times at the nearest rank of every query of a group', function (int $queries, int $p50, int $p95): void {
    // Written out of order, as concurrent queries end.
    $ranks = range(1, $queries);
    shuffle($ranks);
    writeSlowQueries(array_map(static fn (int $rank): string => slowQueryLogRecord('2026-12-21 10:00:00', ['ms' => 1_000.0 + $rank]), $ranks));

    expect(groupSlowQueries()->groups[0])->toHaveProperties([
        'queries' => $queries,
        'p50Ms' => 1_000.0 + $p50,
        'p95Ms' => 1_000.0 + $p95,
        'maxMs' => 1_000.0 + $queries,
    ]);
})->with([
    'one' => [1, 1, 1],
    'three' => [3, 2, 3],
    'twenty' => [20, 10, 19],
    'twenty one' => [21, 11, 20],
    'a hundred, where each percentile is a rank of its own' => [100, 50, 95],
]);

it('adds up the times of a group to two decimals', function (): void {
    writeSlowQueries([
        slowQueryLogRecord('2026-12-21 10:00:00', ['ms' => 1_000.004]),
        slowQueryLogRecord('2026-12-21 10:01:00', ['ms' => 1_000.004]),
    ]);

    expect(groupSlowQueries()->groups[0]->totalMs)->toBe(2_000.01);
});

it('puts queries whose SQL differs only in its placeholder lists, insert rows or whitespace in one group', function (string $first, string $second, string $sql): void {
    writeSlowQueries([
        slowQueryLogRecord('2026-12-21 10:00:00', ['sql' => $first]),
        slowQueryLogRecord('2026-12-21 10:01:00', ['sql' => $second]),
    ]);

    $groups = groupSlowQueries()->groups;

    expect($groups)->toHaveCount(1)
        ->and($groups[0])->toHaveProperties(['sql' => $sql, 'queries' => 2]);
})->with([
    'a longer list' => ['select * from `orders` where `id` in (?, ?, ?)', 'select * from `orders` where `id` in (?)', 'select * from `orders` where `id` in (?)'],
    'a list without spaces' => ['select * from `orders` where `id` not in (?,?)', 'select * from `orders` where `id` not in ( ? , ? , ? )', 'select * from `orders` where `id` not in (?)'],
    'a list in capitals' => ['SELECT * FROM orders WHERE id IN (?, ?)', 'SELECT * FROM orders WHERE id IN (?, ?, ?, ?)', 'SELECT * FROM orders WHERE id IN (?)'],
    'more rows' => ['insert into `orders` (`id`, `total`) values (?, ?), (?, ?), (?, ?)', 'insert into `orders` (`id`, `total`) values (?, ?)', 'insert into `orders` (`id`, `total`) values (?, ?)'],
    'rows with a call' => ['insert into `logs` (`id`, `at`) values (?, now()), (?, now())', 'insert into `logs` (`id`, `at`) values (?, now())', 'insert into `logs` (`id`, `at`) values (?, now())'],
    'line breaks' => ["select *\n  from `orders`\n  where `id` = ?", "  select * from\t`orders` where `id` = ? ", 'select * from `orders` where `id` = ?'],
]);

it('keeps apart what only looks alike', function (string $first, string $second): void {
    writeSlowQueries([
        slowQueryLogRecord('2026-12-21 10:00:00', ['sql' => $first]),
        slowQueryLogRecord('2026-12-21 10:01:00', ['sql' => $second]),
    ]);

    expect(slowQuerySqls(groupSlowQueries()))->toBe([$second, $first]);
})->with([
    'a list with a column' => ['select * from `orders` where `id` in (?)', 'select * from `orders` where `id` in (?, `parent_id`)'],
    'rows that differ' => ['insert into `logs` (`id`, `at`) values (?, ?), (?, now())', 'insert into `logs` (`id`, `at`) values (?, ?)'],
    'a call whose name ends in in' => ['select * from `places` where ST_Within(?, ?)', 'select * from `places` where ST_Within(?)'],
]);

it('reads only the Slow query records with a time and SQL', function (string $record): void {
    writeSlowQueries([
        $record,
        slowQueryLogRecord('2026-12-21 10:00:00'),
    ]);

    expect(groupSlowQueries()->groups)->toHaveCount(1)
        ->and(groupSlowQueries()->groups[0]->queries)->toBe(1);
})->with([
    'another record' => slowQueryLogRecord('2026-12-21 09:00:00', message: 'Order synced'),
    'a longer message' => slowQueryLogRecord('2026-12-21 09:00:00', message: 'Slow query log rotated'),
    'a message ending in it' => slowQueryLogRecord('2026-12-21 09:00:00', message: 'Fixed a Slow query'),
    'a reported exception' => exceptionLogRecord('2026-12-21 09:00:00', 'RuntimeException', 'Slow query', '/app/app/Services/OrderService.php:12', ['/app/app/Services/OrderService.php(12): run()']),
    'no time' => slowQueryLogRecord('2026-12-21 09:00:00', without: ['ms']),
    'a time in text' => slowQueryLogRecord('2026-12-21 09:00:00', ['ms' => '1500']),
    'no SQL' => slowQueryLogRecord('2026-12-21 09:00:00', without: ['sql']),
    'SQL that is no text' => slowQueryLogRecord('2026-12-21 09:00:00', ['sql' => ['select 1']]),
    'no context' => "[2026-12-21 09:00:00] production.WARNING: Slow query\n",
    'a context cut short' => "[2026-12-21 09:00:00] production.WARNING: Slow query {\"ms\":1500.0,\"sql\":\"select\n",
    'a context that is no JSON' => "[2026-12-21 09:00:00] production.WARNING: Slow query {ms: 1500}\n",
]);

it('leaves a connection, location or origin that is no text out', function (): void {
    writeSlowQueries([slowQueryLogRecord('2026-12-21 10:00:00', ['connection' => 3, 'location' => null, 'origin' => ['GET orders']])]);

    expect(groupSlowQueries()->groups[0])->toHaveProperties(['connection' => null, 'queries' => 1, 'locations' => [], 'origins' => []]);
});

it('lists the five places and origins that ran the most queries, the one that ran last first on a tie', function (): void {
    $records = [];

    foreach (['a' => 1, 'b' => 3, 'c' => 1, 'd' => 2, 'e' => 1, 'f' => 1, 'g' => 4] as $name => $queries) {
        for ($query = 0; $query < $queries; $query++) {
            $records[] = slowQueryLogRecord('2026-12-21 10:00:00', ['location' => "app/{$name}.php:1", 'origin' => "artisan {$name}"]);
        }
    }

    writeSlowQueries($records);

    expect(groupSlowQueries()->groups[0])
        ->queries->toBe(13)
        ->locations->toBe(['app/g.php:1' => 4, 'app/b.php:1' => 3, 'app/d.php:1' => 2, 'app/f.php:1' => 1, 'app/e.php:1' => 1])
        ->origins->toBe(['artisan g' => 4, 'artisan b' => 3, 'artisan d' => 2, 'artisan f' => 1, 'artisan e' => 1]);
});

it('masks the SQL, the places and the origins, counting together two a mask makes the same', function (): void {
    writeSlowQueries([
        slowQueryLogRecord('2026-12-21 10:00:00', ['sql' => 'select * from `jane@example.com`', 'location' => 'app/Reports/Jane.php:12', 'origin' => 'artisan reports:jane']),
        slowQueryLogRecord('2026-12-21 10:01:00', ['sql' => 'select * from `jane@example.com`', 'location' => 'app/Reports/Jane.php:40', 'origin' => 'artisan reports:jane']),
    ]);

    expect(groupSlowQueries(redaction: new LogRedactionService([MaskEnum::Emails], ['~Jane\.php:\d+~' => 'Jane.php:[line]', '~jane$~' => '[name]']))->groups[0])->toHaveProperties([
        'sql' => 'select * from `[email]`',
        'locations' => ['app/Reports/Jane.php:[line]' => 2],
        'origins' => ['artisan reports:[name]' => 2],
    ]);
});

it('cuts the SQL short once masked', function (): void {
    writeSlowQueries([slowQueryLogRecord('2026-12-21 10:00:00', ['sql' => 'select * from `jane@example.com` where `id` = ?'])]);

    expect(groupSlowQueries(limits: logLimits(lineCharacters: 22))->groups[0]->sql)->toBe('select * from `[email]…');
});

it('lists the groups that took the most time, the most frequent or the slowest first, the one that ran last first on a tie', function (QuerySortEnum $sort, array $sqls): void {
    writeSlowQueries([
        slowQueryLogRecord('2026-12-21 09:00:00', ['sql' => 'select 1', 'ms' => 9_000.0]),
        slowQueryLogRecord('2026-12-21 09:01:00', ['sql' => 'select 2', 'ms' => 3_000.0]),
        slowQueryLogRecord('2026-12-21 09:02:00', ['sql' => 'select 2', 'ms' => 3_000.0]),
        slowQueryLogRecord('2026-12-21 09:03:00', ['sql' => 'select 2', 'ms' => 3_000.0]),
        slowQueryLogRecord('2026-12-21 09:04:00', ['sql' => 'select 2', 'ms' => 3_000.0]),
        slowQueryLogRecord('2026-12-21 09:05:00', ['sql' => 'select 3', 'ms' => 1_100.0]),
        slowQueryLogRecord('2026-12-21 09:06:00', ['sql' => 'select 4', 'ms' => 1_100.0]),
    ]);

    expect(slowQuerySqls(groupSlowQueries(sort: $sort)))->toBe($sqls);
})->with([
    'the most time' => [QuerySortEnum::Total, ['select 2', 'select 1', 'select 4', 'select 3']],
    'the most frequent' => [QuerySortEnum::Count, ['select 2', 'select 4', 'select 3', 'select 1']],
    'the slowest' => [QuerySortEnum::P95, ['select 1', 'select 2', 'select 4', 'select 3']],
]);

it('lists at most limit groups and counts every one', function (): void {
    writeSlowQueries([
        slowQueryLogRecord('2026-12-21 09:00:00', ['sql' => 'select 1', 'ms' => 1_100.0]),
        slowQueryLogRecord('2026-12-21 09:01:00', ['sql' => 'select 2', 'ms' => 2_100.0]),
    ]);

    $groups = groupSlowQueries(limit: 1);

    expect(slowQuerySqls($groups))->toBe(['select 2'])
        ->and($groups->totalGroups)->toBe(2);
});

it('tells how far back it counted once the scan budget ran out', function (): void {
    writeSlowQueries([
        slowQueryLogRecord('2026-12-20 09:00:00'),
        ...array_fill(0, 3, slowQueryLogRecord('2026-12-21 09:00:00')),
    ]);

    $groups = groupSlowQueries(from: '2026-12-20', until: '2026-12-21', limits: logLimits(scanBytes: 2 * strlen(slowQueryLogRecord('2026-12-21 09:00:00'))));

    expect($groups->meta)->toHaveProperties(['incomplete' => true, 'readBackTo' => '2026-12-21 09:00:00'])
        ->and($groups->groups[0]->queries)->toBe(2);
});

it('tells the masks of the application', function (): void {
    writeSlowQueries([slowQueryLogRecord('2026-12-21 09:00:00')]);

    expect(groupSlowQueries(redaction: new LogRedactionService([MaskEnum::Secrets], ['~a~' => 'b']))->meta)
        ->toHaveProperties(['masks' => ['secrets'], 'customMasks' => 1]);
});

it('returns no groups for a period without slow queries', function (): void {
    writeSlowQueries([slowQueryLogRecord('2026-12-20 09:00:00')]);

    $groups = groupSlowQueries();

    expect($groups->groups)->toBeEmpty()
        ->and($groups->totalGroups)->toBe(0);
});

it('names the configured limits in its note', function (): void {
    writeSlowQueries([slowQueryLogRecord('2026-12-21 09:00:00')]);

    expect(groupSlowQueries(limits: logLimits(scanBytes: 1024 ** 3, lineCharacters: 1_234))->note)
        ->toContain('sql is masked and cut at 1,234 characters')
        ->toContain('stops after 1024 MB of log')
        ->toContain('the records never carry the bindings or the literals of a query');
});

it('names the config key of a source it cannot read the records from', function (?string $source): void {
    groupSlowQueries(source: $source);
})->with([
    'none' => null,
    'one that is not there' => 'missing',
    'one in another format' => 'cron',
])->throws(InvalidLogConfigException::class, 'mcp-ops.slow_queries.source must name a source of mcp-ops.sources in the monolog format, which holds the records of the slow query recorder.');
