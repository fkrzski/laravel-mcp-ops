<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Mcp\Servers\OpsServer;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Health\HealthTool;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Gate;
use Mockery\MockInterface;

mutates(HealthTool::class);

beforeEach(function (): void {
    $this->freezeTime();

    /** @var Connection&MockInterface $cache */
    $cache = Mockery::mock(Connection::class);
    $cache->shouldReceive('command')->with('info')->andReturn(['used_memory' => '4194304', 'maxmemory' => '0', 'keyspace_hits' => '3', 'keyspace_misses' => '1']);
    $cache->shouldReceive('command')->with('dbsize')->andReturn(42);
    $cache->shouldReceive('get')->andReturnNull();

    /** @var RedisFactory&MockInterface $redis */
    $redis = Mockery::mock(RedisFactory::class);
    $redis->shouldReceive('connection')->with('default')->andThrow(new RuntimeException('Connection refused [tcp://redis-secret-host:6379]'));
    $redis->shouldReceive('connection')->with('cache')->andReturn($cache);
    // The cache and queue managers reach Redis through the redis binding, which the contract aliases.
    app()->instance('redis', $redis);

    useDeployDatabase();
    recordDeployFiles('migrations', 'migration', []);

    config([
        'queue.default' => 'sync',
        'cache.stores.array' => ['driver' => 'array'],
        'cache.stores.redis' => ['driver' => 'redis', 'connection' => 'cache'],
        'queue.connections.redis' => ['driver' => 'redis', 'connection' => 'default', 'queue' => 'default'],
        // A disk of the tests may be nearly full.
        'mcp-ops.health' => ['cache_stores' => ['redis', 'array', 'missing'], 'queues' => ['tracking', 'redis:syp', 'missing:mails'], 'release' => 'v5.6.1', 'disk_free_percent' => 0, 'deploy_steps' => [
            'migrations' => ['table' => 'migrations', 'column' => 'migration', 'paths' => [database_path('no-migrations')]],
            'operations' => ['table' => 'operations', 'column' => 'operation', 'paths' => [base_path('operations')], 'connection' => 'missing'],
        ]],
    ]);
});

it('tells every part of the application, a failing one with its error alone', function (): void {
    OpsServer::tool(HealthTool::class)
        ->assertOk()
        ->assertSee([
            '"meta":{"process":"cli","processStartedAt":"',
            '"warnings":[]',
            '"application":{"environment":"testing","release":"v5.6.1","debug":false',
            '"disk":{"freeBytes":',
            '"cache":[{"store":"redis","driver":"redis","latencyMs":0,"stats":{"usedMemory":4194304,"maxMemory":null,"maxMemoryPolicy":null,"evictedKeys":null,"hitRatio":0.75,"clients":null,"uptimeSeconds":null,"keys":42},"error":null}',
            '{"store":"array","driver":"array","latencyMs":0,"stats":null,"error":null}',
            '{"store":"missing","driver":null,"latencyMs":null,"stats":null,"error":"InvalidArgumentException"}',
            '"opcache":{"enabled":',
            '"queues":[{"connection":"sync","queue":"tracking","size":0,"pending":0,"delayed":0,"reserved":0,"oldestPendingSeconds":null,"error":null}',
            '{"connection":"redis","queue":"syp","size":null,"pending":null,"delayed":null,"reserved":null,"oldestPendingSeconds":null,"error":"RuntimeException"}',
            '{"connection":"missing","queue":"mails","size":null,"pending":null,"delayed":null,"reserved":null,"oldestPendingSeconds":null,"error":"InvalidArgumentException"}',
            '"deploySteps":[{"step":"migrations","pending":0,"pendingNames":[],"skipped":0,"everyRun":0,"error":null}',
            '{"step":"operations","pending":null,"pendingNames":null,"skipped":null,"everyRun":null,"error":"InvalidArgumentException"}]',
            'the message is left out, as it can name the hosts and credentials of the config',
        ])
        ->assertDontSee(['redis-secret-host', 'Connection refused']);
});

it('warns about debug mode in production', function (): void {
    app()->detectEnvironment(static fn (): string => 'production');
    config(['app.debug' => true]);

    OpsServer::tool(HealthTool::class)
        ->assertOk()
        ->assertSee('"warnings":["Debug mode is on in production');
});

it('sends no value of the config or the environment beyond the ones it names', function (): void {
    // In production, where the config of the tests warns about APP_URL and the default drivers.
    app()->detectEnvironment(static fn (): string => 'production');
    config([
        'app.key' => 'base64:c2VjcmV0LWtleS10aGF0LW11c3Qtbm90LWxlYWs=',
        'app.url' => 'http://internal.example.com',
        'database.redis.default.password' => 'redis-password',
    ]);

    OpsServer::tool(HealthTool::class)
        ->assertOk()
        ->assertSee(['APP_URL does not use https', 'uses the sync driver', 'uses the log transport', 'uses the array driver'])
        ->assertDontSee(['c2VjcmV0LWtleS10aGF0LW11c3Qtbm90LWxlYWs', 'internal.example.com', 'redis-password', base_path()]);
});

it('shows the tool only to a user with the configured ability', function (int $id, bool $allowed): void {
    config(['mcp-ops.ability' => 'read-logs']);
    Gate::define('read-logs', static fn (GenericUser $user): bool => $user->getAuthIdentifier() === 1);

    if ($allowed) {
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tools()->assertRegistered(HealthTool::class);
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tool(HealthTool::class)->assertOk();
    } else {
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tools()->assertNotRegistered(HealthTool::class);
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tool(HealthTool::class)->assertNotRegistered();
    }
})->with([
    'allowed' => [1, true],
    'denied' => [2, false],
]);

it('hides the tool from every user once switched off', function (): void {
    config(['mcp-ops.tools.health' => false]);

    OpsServer::tools()->assertNotRegistered(HealthTool::class);
    OpsServer::tool(HealthTool::class)->assertNotRegistered();
});

it('describes itself without naming any application', function (): void {
    expect(app(HealthTool::class)->toArray())->toMatchSnapshot();
});
