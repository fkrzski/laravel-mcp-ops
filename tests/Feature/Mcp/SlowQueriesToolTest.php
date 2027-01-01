<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Mcp\Servers\OpsServer;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Queries\SlowQueriesTool;
use Fkrzski\LaravelMcpOps\McpOpsServiceProvider;
use Fkrzski\LaravelMcpOps\Support\Locations;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;

mutates(SlowQueriesTool::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-21 12:00'));
    $this->logDirectory = logDirectory();

    config([
        'mcp-ops.sources' => [
            'laravel' => ['format' => 'monolog', 'path' => $this->logDirectory.'/laravel.log'],
            'slow-queries' => ['format' => 'monolog', 'path' => $this->logDirectory.'/slow-queries.log', 'rotation' => 'daily'],
            'cron' => ['format' => 'console', 'path' => $this->logDirectory.'/cron.log'],
        ],
        'mcp-ops.slow_queries.source' => 'slow-queries',
    ]);

    writeLogFile($this->logDirectory, 'slow-queries-2026-12-20.log', [
        slowQueryLogRecord('2026-12-20 09:00:00', ['ms' => 9_000.0, 'sql' => 'select * from `reports`']),
    ]);
    writeLogFile($this->logDirectory, 'slow-queries-2026-12-21.log', [
        slowQueryLogRecord('2026-12-21 09:00:00', ['sql' => 'select * from `orders` where `id` in (?, ?, ?)']),
        slowQueryLogRecord('2026-12-21 10:00:00', ['ms' => 2_000.0, 'sql' => 'select * from `orders` where `id` in (?)', 'origin' => 'artisan reports:send']),
        slowQueryLogRecord('2026-12-21 11:00:00', ['ms' => 1_200.0, 'sql' => 'select * from `users` where `email` = ?']),
    ]);
});

afterEach(function (): void {
    File::deleteDirectory($this->logDirectory);
});

it('groups the slow queries of today by their SQL, the ones that took the most time first', function (): void {
    OpsServer::tool(SlowQueriesTool::class)
        ->assertOk()
        ->assertSee([
            '{"meta":{"source":"slow-queries","from":"2026-12-21","until":"2026-12-21","oldestDay":"2026-12-20","masks":["secrets","emails","ip_addresses","user_ids","sql_values","call_arguments"],"customMasks":0,"incomplete":false,"readBackTo":null}',
            '"groups":[{"connection":"mysql","sql":"select * from `orders` where `id` in (?)","queries":2,"perDay":{"2026-12-21":2},"perHour":{"09":1,"10":1},"totalMs":3500,"p50Ms":1500,"p95Ms":2000,"maxMs":2000,"locations":{"app/Services/OrderService.php:88":2},"origins":{"artisan reports:send":1,"GET orders/{order}":1}}',
            '{"connection":"mysql","sql":"select * from `users` where `email` = ?","queries":1',
            '"totalGroups":2',
        ])
        ->assertDontSee('reports`');
});

/**
 * The arguments that are set, so a dataset can name only the ones it sends.
 *
 * @return array<string, string|int>
 */
function slowQueriesToolArguments(?string $from = null, ?string $until = null, ?string $sort = null, ?int $limit = null): array
{
    return array_filter(['from' => $from, 'until' => $until, 'sort' => $sort, 'limit' => $limit], static fn (string|int|null $value): bool => $value !== null);
}

it('groups the days, order and number of groups asked for', function (string $see, string $dontSee, ?string $from = null, ?string $until = null, ?string $sort = null, ?int $limit = null): void {
    OpsServer::tool(SlowQueriesTool::class, slowQueriesToolArguments($from, $until, $sort, $limit))
        ->assertOk()
        ->assertSee($see)
        ->assertDontSee($dontSee);
})->with([
    'a longer period' => ['see' => '"groups":[{"connection":"mysql","sql":"select * from `reports`","queries":1,"perDay":{"2026-12-20":1},"perHour":null', 'dontSee' => '"from":"2026-12-21"', 'from' => '2026-12-20'],
    'a part of a day' => ['see' => '"queries":1,"perDay":{"2026-12-21":1},"perHour":{"10":1}', 'dontSee' => '`users`', 'from' => '2026-12-21 09:30', 'until' => '2026-12-21 10:00:00'],
    'an earlier day' => ['see' => '"until":"2026-12-20"', 'dontSee' => '`orders`', 'from' => '2026-12-20', 'until' => '2026-12-20'],
    'the most frequent first' => ['see' => '"groups":[{"connection":"mysql","sql":"select * from `orders`', 'dontSee' => '"groups":[{"connection":"mysql","sql":"select * from `reports`', 'from' => '2026-12-20', 'sort' => 'count'],
    'the slowest first' => ['see' => '"groups":[{"connection":"mysql","sql":"select * from `reports`', 'dontSee' => '"groups":[{"connection":"mysql","sql":"select * from `orders`', 'from' => '2026-12-20', 'sort' => 'p95'],
    'the most time first' => ['see' => '"groups":[{"connection":"mysql","sql":"select * from `reports`', 'dontSee' => '"groups":[{"connection":"mysql","sql":"select * from `orders`', 'from' => '2026-12-20', 'sort' => 'total'],
    'fewer groups' => ['see' => '"totalGroups":2', 'dontSee' => 'users', 'limit' => 1],
]);

it('refuses what it cannot count', function (string $error, ?string $from = null, ?string $until = null, ?string $sort = null, ?int $limit = null): void {
    OpsServer::tool(SlowQueriesTool::class, slowQueriesToolArguments($from, $until, $sort, $limit))->assertHasErrors([$error]);
})->with([
    'a period that ends before it starts' => ['error' => 'The period cannot start after it ends.', 'from' => '2026-12-21', 'until' => '2026-12-20'],
    'a time to come' => ['error' => 'The until field must be a date before or equal to now.', 'until' => '2026-12-21 12:00:01'],
    'a time in another format' => ['error' => 'The from field must be a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s.', 'from' => '2026-12-21T09:00:00Z'],
    'a day to come' => ['error' => 'The until field must be a date before or equal to now.', 'until' => '2026-12-22'],
    'a first day to come' => ['error' => 'The from field must be a date before or equal to now.', 'from' => '2026-12-22'],
    'a day in another format' => ['error' => 'The from field must be a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s.', 'from' => '21.12.2026'],
    'a last day in another format' => ['error' => 'The until field must be a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s.', 'until' => '21.12.2026'],
    'an unknown order' => ['error' => 'The selected sort is invalid.', 'sort' => 'slowest'],
    'more groups than configured' => ['error' => 'The limit field must not be greater than 30.', 'limit' => 31],
    'no groups' => ['error' => 'The limit field must be at least 1.', 'limit' => 0],
]);

it('tells the agent which config key to check for records it cannot read', function (string $key, string $value, string $error): void {
    config([$key => $value]);

    OpsServer::tool(SlowQueriesTool::class)->assertHasErrors([$error]);
})->with([
    'a source in another format' => ['mcp-ops.slow_queries.source', 'cron', 'mcp-ops.slow_queries.source must name a source of mcp-ops.sources in the monolog format'],
    'a log without a file' => ['mcp-ops.sources.slow-queries.path', '/nonexistent/slow-queries.log', 'No log file of slow-queries exists yet. Check mcp-ops.sources.slow-queries.path.'],
]);

it('reads the records a channel wrote among the other records of a log', function (): void {
    config(['mcp-ops.slow_queries.source' => 'laravel']);
    writeLogFile($this->logDirectory, 'laravel.log', [
        monologLogRecord('2026-12-21 09:00:00', 'ERROR', 'Mail timed out', ['/app/app/Mail/Report.php(12): send()']),
        slowQueryLogRecord('2026-12-21 10:00:00'),
        monologLogRecord('2026-12-21 11:00:00', 'INFO', 'Orders synced'),
    ]);

    OpsServer::tool(SlowQueriesTool::class)
        ->assertOk()
        ->assertSee(['"source":"laravel"', '"sql":"select * from `orders` where `id` = ?","queries":1', '"totalGroups":1'])
        ->assertDontSee(['Mail timed out', 'Orders synced']);
});

it('reads the records the recorder wrote, whether or not it still records', function (): void {
    $this->travelBack();
    app()->useStoragePath($this->logDirectory);
    app()->instance(Locations::class, new Locations(dirname(__DIR__, 3)));
    config([
        'logging.default' => 'null',
        'mcp-ops.sources.slow-queries.path' => storage_path('logs/slow-queries.log'),
        'mcp-ops.slow_queries.record' => true,
    ]);
    new McpOpsServiceProvider(app())->boot();

    DB::connection()->logQuery("select *\nfrom `orders`\nwhere `id` in (1, 2, 3) and `email` = ?", ['jane@example.com'], 1_500.0);
    config(['mcp-ops.slow_queries.record' => false]);

    OpsServer::tool(SlowQueriesTool::class)
        ->assertOk()
        ->assertSee('"groups":[{"connection":"testing","sql":"select * from `orders` where `id` in (?) and `email` = ?","queries":1,"perDay":{"'.date('Y-m-d').'":1}')
        ->assertSee('"locations":{"tests/Feature/Mcp/SlowQueriesToolTest.php:')
        ->assertDontSee('jane@example.com');
});

it('takes the number of groups from the config', function (): void {
    config(['mcp-ops.limits.default_groups' => 1, 'mcp-ops.limits.max_groups' => 3]);

    OpsServer::tool(SlowQueriesTool::class)->assertSee('"totalGroups":2')->assertDontSee('users');
    OpsServer::tool(SlowQueriesTool::class, ['limit' => 4])->assertHasErrors(['The limit field must not be greater than 3.']);
});

it('shows the tool only to a user with the configured ability', function (int $id, bool $allowed): void {
    config(['mcp-ops.ability' => 'read-logs']);
    Gate::define('read-logs', static fn (GenericUser $user): bool => $user->getAuthIdentifier() === 1);

    if ($allowed) {
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tools()->assertRegistered(SlowQueriesTool::class);
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tool(SlowQueriesTool::class)->assertOk();
    } else {
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tools()->assertNotRegistered(SlowQueriesTool::class);
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tool(SlowQueriesTool::class)->assertNotRegistered();
    }
})->with([
    'allowed' => [1, true],
    'denied' => [2, false],
]);

it('hides the tool from every user once switched off', function (): void {
    config(['mcp-ops.tools.slow-queries' => false]);

    OpsServer::tools()->assertNotRegistered(SlowQueriesTool::class);
    OpsServer::tool(SlowQueriesTool::class)->assertNotRegistered();
});

it('hides the tool while no source holds the records', function (?string $source): void {
    config(['mcp-ops.slow_queries.source' => $source]);

    OpsServer::tools()->assertNotRegistered(SlowQueriesTool::class);
    OpsServer::tool(SlowQueriesTool::class)->assertNotRegistered();
})->with([
    'none' => null,
    'an empty name' => '',
]);

it('describes its parameters from the config', function (): void {
    config(['mcp-ops.limits.default_groups' => 5, 'mcp-ops.limits.max_groups' => 15, 'mcp-ops.limits.scan_bytes' => 1024 ** 3]);

    $schema = app(SlowQueriesTool::class)->toArray();

    expect(data_get($schema, 'inputSchema.properties.source'))->toBeNull()
        ->and(data_get($schema, 'inputSchema.properties.sort'))->toEqual(['type' => 'string', 'description' => 'total lists the groups whose queries took the most time together first, count the most frequent, p95 the slowest.', 'enum' => ['total', 'count', 'p95'], 'default' => 'total'])
        ->and(data_get($schema, 'inputSchema.properties.limit'))->toEqual(['type' => 'integer', 'description' => 'Most groups to list; totalGroups tells how many the period holds. Counting stops after reading 1024 MB of log, and meta.incomplete then says so.', 'default' => 5, 'minimum' => 1, 'maximum' => 15]);
});

it('describes itself without naming any application', function (): void {
    expect(app(SlowQueriesTool::class)->toArray())->toMatchSnapshot();
});
