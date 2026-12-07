<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Mcp\Servers\OpsServer;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Health\HealthTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Logs\LogEntriesTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Queues\QueuesTool;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\HorizonServiceProvider;
use Mockery\MockInterface;

mutates(QueuesTool::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00:00'));
});

it('stays hidden without Horizon, while the other tools answer', function (): void {
    OpsServer::tools()
        ->assertNotRegistered(QueuesTool::class)
        ->assertRegistered([LogEntriesTool::class, HealthTool::class]);
    OpsServer::tool(QueuesTool::class)->assertNotRegistered();
});

it('shows up once Horizon is installed', function (): void {
    app()->register(HorizonServiceProvider::class);

    OpsServer::tools()->assertRegistered(QueuesTool::class);
});

it('tells the status of Horizon by default', function (): void {
    fakeHorizon(
        masters: [masterRecord('web-a')],
        supervisors: [supervisorRecord('web-a', 'tracking', ['redis:tracking' => 2])],
        workload: [['name' => 'tracking', 'length' => 12, 'wait' => 34.0, 'processes' => 2, 'split_queues' => null]],
        heartbeats: ['web-a' => 1793879999],
        jobs: failedJobs([], recentlyFailed: 3),
    );

    OpsServer::tool(QueuesTool::class)
        ->assertOk()
        ->assertSee([
            '"meta":{"view":"status","checkedAt":"2026-11-05 12:00:00","timezone":"UTC","retention":{"failedMinutes":10080,"recentFailedMinutes":10080,"jobSnapshots":24,"queueSnapshots":24}',
            '"status":"running","lastHeartbeatAt":"2026-11-05 11:59:59","failedJobs":3',
            '"masters":[{"name":"web-a","environment":"production","status":"running","processes":2,"secondsSinceHeartbeat":1,"supervisors":[{"name":"web-a:tracking","status":"running","processes":{"redis:tracking":2}}]}]',
            '"workload":[{"queue":"tracking","length":12,"waitSeconds":34,"processes":2,"splitQueues":null}]',
        ]);
});

it('pages through the failed jobs without their arguments or the keys of their models', function (): void {
    fakeHorizon(jobs: failedJobs(array_map(failedJobRecord(...), range(0, 2)), failed: 3));

    OpsServer::tool(QueuesTool::class, ['view' => 'failed', 'limit' => 2])
        ->assertOk()
        ->assertSee([
            '"view":"failed"',
            '"total":3',
            '{"id":"job-0","name":"App\\\\Jobs\\\\SendReportJob","connection":"redis","queue":"mails","failedAt":"2026-11-05 12:00:00","tags":["App\\\\Models\\\\User:[key]","steam:76561198000000001"]',
            'RuntimeException: Report failed in /app/app/Jobs/SendReportJob.php:31',
            '"nextCursor":1',
        ])
        ->assertDontSee(['job-2', 'jane@example.com', 'O:22', 'User:42']);

    OpsServer::tool(QueuesTool::class, ['view' => 'failed', 'limit' => 2, 'cursor' => 1])
        ->assertOk()
        ->assertSee(['"id":"job-2"', '"nextCursor":null'])
        ->assertDontSee('"id":"job-1"');
});

it('reads the default number of failed jobs from the limits', function (): void {
    config(['mcp-ops.limits.default_jobs' => 1]);
    fakeHorizon(jobs: failedJobs(array_map(failedJobRecord(...), range(0, 2))));

    OpsServer::tool(QueuesTool::class, ['view' => 'failed'])
        ->assertOk()
        ->assertSee(['"id":"job-0"', '"nextCursor":0'])
        ->assertDontSee('"id":"job-1"');
});

it('tells the metrics of the queues and of the busiest jobs', function (): void {
    fakeHorizon(metrics: horizonMetrics(
        queues: ['mails' => [3, 812.456, [metricsSnapshot('2026-11-05 11:00', '4', '700.5', 2.0)]]],
        jobs: ['App\\Jobs\\A' => [1, 10.0, []], 'App\\Jobs\\B' => [5, 2.5, []]],
    ));

    OpsServer::tool(QueuesTool::class, ['view' => 'metrics', 'limit' => 1])
        ->assertOk()
        ->assertSee([
            '"view":"metrics"',
            '"lastSnapshotAt":"2026-11-05 11:00:00"',
            '"queues":[{"name":"mails","throughput":3,"runtimeMs":812.46,"snapshots":[{"time":"2026-11-05 11:00:00","throughput":4,"runtimeMs":700.5,"waitSeconds":2}]}]',
            '"jobs":[{"name":"App\\\\Jobs\\\\B","throughput":5,"runtimeMs":2.5,"snapshots":[]}],"totalJobs":2',
        ]);
});

it('refuses what it cannot read', function (string $error, ?string $view = null, ?int $limit = null, ?int $cursor = null): void {
    fakeHorizon();
    $arguments = array_filter(['view' => $view, 'limit' => $limit, 'cursor' => $cursor], static fn (string|int|null $value): bool => $value !== null);

    OpsServer::tool(QueuesTool::class, $arguments)->assertHasErrors([$error]);
})->with([
    'an unknown view' => ['error' => 'The selected view is invalid.', 'view' => 'pending'],
    'a limit over the most' => ['error' => 'The limit field must not be greater than 50.', 'view' => 'failed', 'limit' => 51],
    'no jobs' => ['error' => 'The limit field must be at least 1.', 'view' => 'metrics', 'limit' => 0],
    'a cursor for the status' => ['error' => 'The cursor field is prohibited unless view is in failed.', 'cursor' => 3],
    'a cursor for the metrics' => ['error' => 'The cursor field is prohibited unless view is in failed.', 'view' => 'metrics', 'cursor' => 3],
    'a negative cursor' => ['error' => 'The cursor field must be at least 0.', 'view' => 'failed', 'cursor' => -1],
]);

it('names only the class of the exception when Redis does not answer', function (): void {
    fakeHorizon();
    $this->mock(MasterSupervisorRepository::class, static fn (MockInterface $mock): mixed => $mock->shouldReceive('all')->andThrow(new RuntimeException('Connection refused [tcp://redis-secret-host:6379]')));

    OpsServer::tool(QueuesTool::class)
        ->assertHasErrors(['Horizon could not be read from Redis: RuntimeException.'])
        ->assertDontSee(['redis-secret-host', 'Connection refused']);
});

it('shows the tool only to a user with the configured ability', function (int $id, bool $allowed): void {
    fakeHorizon();
    config(['mcp-ops.ability' => 'read-logs']);
    Gate::define('read-logs', static fn (GenericUser $user): bool => $user->getAuthIdentifier() === 1);

    if ($allowed) {
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tools()->assertRegistered(QueuesTool::class);
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tool(QueuesTool::class)->assertOk();
    } else {
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tools()->assertNotRegistered(QueuesTool::class);
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tool(QueuesTool::class)->assertNotRegistered();
    }
})->with([
    'allowed' => [1, true],
    'denied' => [2, false],
]);

it('hides the tool from every user once switched off', function (): void {
    fakeHorizon();
    config(['mcp-ops.tools.queues' => false]);

    OpsServer::tools()->assertNotRegistered(QueuesTool::class);
    OpsServer::tool(QueuesTool::class)->assertNotRegistered();
});

it('describes itself without naming any application', function (): void {
    expect(app(QueuesTool::class)->toArray())->toMatchSnapshot();
});
