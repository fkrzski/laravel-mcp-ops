<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Mcp\Servers\OpsServer;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Requests\RequestsTool;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

mutates(RequestsTool::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00'));
    $this->logDirectory = logDirectory();

    // A monolog log comes first, so the tool has to pick the first access log.
    config(['mcp-ops.sources' => [
        'app' => ['format' => 'monolog', 'path' => $this->logDirectory.'/laravel.log'],
        'server' => ['format' => 'caddy', 'path' => $this->logDirectory.'/server.log', 'backups' => 1],
        'proxy' => ['format' => 'caddy', 'path' => $this->logDirectory.'/proxy.log'],
    ]]);

    Route::get('users/{user}', static fn (): string => 'user')->name('users.show');
    Route::get('reports', static fn (): string => 'reports');

    writeLogFile($this->logDirectory, 'server.log.1', [caddyLogLine('2026-11-04 09:00:00', uri: '/reports', status: 500, duration: 9)]);
    writeLogFile($this->logDirectory, 'server.log', [
        caddyLogLine('2026-11-05 09:00:00', uri: '/users/76561198000000001?tab=stats&token=SECRET123', duration: 0.2),
        caddyLogLine('2026-11-05 10:00:00', uri: '/reports', duration: 0.05),
        caddyLogLine('2026-11-05 10:01:00', uri: '/reports', duration: 0.05),
        caddyLogLine('2026-11-05 11:00:00', uri: '/wp-admin/install.php', status: 404, duration: 0.001),
    ]);
    writeLogFile($this->logDirectory, 'proxy.log', [caddyLogLine('2026-11-05 08:00:00', uri: '/proxied', status: 502)]);
});

afterEach(function (): void {
    File::deleteDirectory($this->logDirectory);
});

it('groups the requests of today in the first access log by route, slowest first, without anything of a request but its route', function (): void {
    OpsServer::tool(RequestsTool::class)
        ->assertOk()
        ->assertSee([
            '{"meta":{"source":"server","from":"2026-11-05","until":"2026-11-05","oldestDay":"2026-11-04","masks":["secrets","emails","ip_addresses","user_ids","sql_values","call_arguments"],"customMasks":0,"incomplete":false,"readBackTo":null}',
            '"groups":[{"method":"GET","route":"users/{user}","name":"users.show","unrouted":null,"requests":1,"statuses":{"2xx":1,"3xx":0,"4xx":0,"5xx":0},"errorStatuses":[],"p50Ms":200,"p95Ms":200,"maxMs":200,"p50Bytes":5120,"maxBytes":5120}',
            '{"method":"GET","route":"reports","name":null,"unrouted":null,"requests":2',
            '{"method":null,"route":null,"name":null,"unrouted":"from_400","requests":1',
            '"totalGroups":3',
        ])
        ->assertDontSee(['76561198000000001', 'tab=', 'SECRET123', 'wp-admin', '203.0.113.7', 'Mozilla', 'jane.example.org', 'example.com', 'proxied']);
});

/**
 * The arguments that are set, so a dataset can name only the ones it sends.
 *
 * @return array<string, string|int>
 */
function requestsToolArguments(?string $source = null, ?string $from = null, ?string $until = null, ?string $sort = null, ?int $limit = null): array
{
    return array_filter(['source' => $source, 'from' => $from, 'until' => $until, 'sort' => $sort, 'limit' => $limit], static fn (string|int|null $value): bool => $value !== null);
}

it('groups the source, days, order and number of groups asked for', function (string $see, string $dontSee, ?string $source = null, ?string $from = null, ?string $until = null, ?string $sort = null, ?int $limit = null): void {
    OpsServer::tool(RequestsTool::class, requestsToolArguments($source, $from, $until, $sort, $limit))
        ->assertOk()
        ->assertSee($see)
        ->assertDontSee($dontSee);
})->with([
    'another access log' => ['see' => '"source":"proxy"', 'dontSee' => 'users', 'source' => 'proxy'],
    'a longer period' => ['see' => '"route":"reports","name":null,"unrouted":null,"requests":3,"statuses":{"2xx":2,"3xx":0,"4xx":0,"5xx":1},"errorStatuses":{"500":1}', 'dontSee' => '"from":"2026-11-05"', 'from' => '2026-11-04'],
    'a part of a day' => ['see' => '"from":"2026-11-05 10:00:00","until":"2026-11-05 10:00:59"', 'dontSee' => '"requests":2', 'from' => '2026-11-05 10:00', 'until' => '2026-11-05 10:00'],
    'an earlier day' => ['see' => '"until":"2026-11-04"', 'dontSee' => 'users', 'from' => '2026-11-04', 'until' => '2026-11-04'],
    'the busiest first' => ['see' => '"groups":[{"method":"GET","route":"reports"', 'dontSee' => '"groups":[{"method":"GET","route":"users', 'sort' => 'count'],
    'the most failing first' => ['see' => '"groups":[{"method":"GET","route":"reports"', 'dontSee' => '"from":"2026-11-05"', 'from' => '2026-11-04', 'sort' => 'errors'],
    'the slowest first' => ['see' => '"groups":[{"method":"GET","route":"users', 'dontSee' => '"groups":[{"method":"GET","route":"reports"', 'sort' => 'p95'],
    'fewer groups' => ['see' => '"totalGroups":3', 'dontSee' => '"unrouted":"from_400"', 'limit' => 2],
]);

it('refuses what it cannot count', function (string $error, ?string $source = null, ?string $from = null, ?string $until = null, ?string $sort = null, ?int $limit = null): void {
    OpsServer::tool(RequestsTool::class, requestsToolArguments($source, $from, $until, $sort, $limit))->assertHasErrors([$error]);
})->with([
    'a period that ends before it starts' => ['error' => 'The period cannot start after it ends.', 'from' => '2026-11-05', 'until' => '2026-11-04'],
    'a time to come' => ['error' => 'The until field must be a date before or equal to now.', 'until' => '2026-11-05 12:00:01'],
    'a time in another format' => ['error' => 'The from field must be a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s.', 'from' => '2026-11-05T09:00:00Z'],
    'a day to come' => ['error' => 'The until field must be a date before or equal to now.', 'until' => '2026-11-06'],
    'a first day to come' => ['error' => 'The from field must be a date before or equal to now.', 'from' => '2026-11-06'],
    'a day in another format' => ['error' => 'The from field must be a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s.', 'from' => '05.11.2026'],
    'a last day in another format' => ['error' => 'The until field must be a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s.', 'until' => '05.11.2026'],
    'an unknown order' => ['error' => 'The selected sort is invalid.', 'sort' => 'slowest'],
    'more groups than configured' => ['error' => 'The limit field must not be greater than 100.', 'limit' => 101],
    'no groups' => ['error' => 'The limit field must be at least 1.', 'limit' => 0],
]);

it('says which config key to check for a log without a file', function (): void {
    File::delete($this->logDirectory.'/proxy.log');

    OpsServer::tool(RequestsTool::class, ['source' => 'proxy'])
        ->assertHasErrors(['No log file of proxy exists yet. Check mcp-ops.sources.proxy.path.']);
});

it('takes the number of groups from the config', function (): void {
    config(['mcp-ops.limits.default_routes' => 1, 'mcp-ops.limits.max_routes' => 3]);

    OpsServer::tool(RequestsTool::class)->assertSee('"totalGroups":3')->assertDontSee('reports');
    OpsServer::tool(RequestsTool::class, ['limit' => 4])->assertHasErrors(['The limit field must not be greater than 3.']);
});

it('shows the tool only to a user with the configured ability', function (int $id, bool $allowed): void {
    config(['mcp-ops.ability' => 'read-logs']);
    Gate::define('read-logs', static fn (GenericUser $user): bool => $user->getAuthIdentifier() === 1);

    if ($allowed) {
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tools()->assertRegistered(RequestsTool::class);
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tool(RequestsTool::class)->assertOk();
    } else {
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tools()->assertNotRegistered(RequestsTool::class);
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tool(RequestsTool::class)->assertNotRegistered();
    }
})->with([
    'allowed' => [1, true],
    'denied' => [2, false],
]);

it('hides the tool from every user once switched off', function (): void {
    config(['mcp-ops.tools.requests' => false]);

    OpsServer::tools()->assertNotRegistered(RequestsTool::class);
    OpsServer::tool(RequestsTool::class)->assertNotRegistered();
});

it('groups a combined log of nginx, without times where its lines hold none', function (): void {
    config(['mcp-ops.sources.edge' => ['format' => 'combined', 'path' => $this->logDirectory.'/access.log']]);
    writeLogFile($this->logDirectory, 'access.log', [combinedLogLine('2026-11-05 09:30:00', uri: '/reports?token=SECRET123')]);

    OpsServer::tool(RequestsTool::class, ['source' => 'edge'])
        ->assertOk()
        ->assertSee('"groups":[{"method":"GET","route":"reports","name":null,"unrouted":null,"requests":1,"statuses":{"2xx":1,"3xx":0,"4xx":0,"5xx":0},"errorStatuses":[],"p50Ms":null,"p95Ms":null,"maxMs":null,"p50Bytes":5120,"maxBytes":5120}]')
        ->assertDontSee(['SECRET123', '203.0.113.7', 'jane', 'Mozilla']);
});

it('reads only the sources in its formats and hides itself without one', function (): void {
    OpsServer::tool(RequestsTool::class, ['source' => 'app'])->assertHasErrors(['The selected source is invalid.']);

    config(['mcp-ops.sources' => ['app' => ['format' => 'monolog', 'path' => $this->logDirectory.'/laravel.log']]]);

    OpsServer::tools()->assertNotRegistered(RequestsTool::class);
    OpsServer::tool(RequestsTool::class)->assertNotRegistered();
});

it('describes its parameters from the config', function (): void {
    config(['mcp-ops.limits.default_routes' => 5, 'mcp-ops.limits.max_routes' => 15, 'mcp-ops.limits.scan_bytes' => 1024 ** 3]);

    $schema = app(RequestsTool::class)->toArray();

    expect(data_get($schema, 'inputSchema.properties.source'))->toEqual(['type' => 'string', 'description' => 'Which access log to read.', 'enum' => ['server', 'proxy'], 'default' => 'server'])
        ->and(data_get($schema, 'inputSchema.properties.sort.enum'))->toBe(['p95', 'count', 'errors'])
        ->and(data_get($schema, 'inputSchema.properties.limit'))->toEqual(['type' => 'integer', 'description' => 'Most groups to list; totalGroups tells how many the period holds. Counting stops after reading 1024 MB of log, and meta.incomplete then says so.', 'default' => 5, 'minimum' => 1, 'maximum' => 15]);
});

it('describes itself without naming any application', function (): void {
    expect(app(RequestsTool::class)->toArray())->toMatchSnapshot();
});
