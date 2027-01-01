<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Mcp\Servers\OpsServer;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Schedule\ScheduleTool;
use Fkrzski\LaravelMcpOps\McpOpsServiceProvider;
use Fkrzski\LaravelMcpOps\Services\Schedule\ScheduleService;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleSource;
use Illuminate\Auth\GenericUser;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Request;

mutates(ScheduleTool::class, ScheduleSource::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:05:00'));
    $this->logDirectory = logDirectory();

    config([
        'mcp-ops.sources' => [
            'schedule-runs' => ['format' => 'monolog', 'path' => $this->logDirectory.'/schedule-runs.log', 'rotation' => 'daily'],
            'server' => ['format' => 'caddy', 'path' => $this->logDirectory.'/server.log'],
            'cron' => ['format' => 'console', 'path' => $this->logDirectory.'/cron.log'],
        ],
        'mcp-ops.schedule.source' => 'cron',
    ]);

    scheduleRoutes($this->logDirectory, <<<'PHP'
        Schedule::command('horizon:snapshot')->hourly()->description('Snapshot the queues');
        Schedule::exec('curl https://api.example.com/reports?token=SECRET123')->hourly()->description('Send the reports to jane@example.com');
        Schedule::command('carts:prune')->daily();
        PHP);

    writeLogFile($this->logDirectory, 'cron.log', [
        scheduleRunLine('2026-11-05 11:00:03', 'curl https://api.example.com/reports?token=SECRET123', 'FAIL', '1s'),
        scheduleRunLine('2026-11-05 12:00:02', artisanLogKey('horizon:snapshot')),
    ]);
});

afterEach(function (): void {
    File::deleteDirectory($this->logDirectory);
});

it('lists the tasks of the route files with their runs and marks the late ones', function (): void {
    OpsServer::tool(ScheduleTool::class)
        ->assertOk()
        ->assertSee([
            '{"meta":{"source":"cron","timezone":"UTC","from":null,"until":null,"oldestDay":"2026-11-05","masks":["secrets","emails","ip_addresses","user_ids","sql_values","call_arguments"],"customMasks":0,"incomplete":false,"readBackTo":null}',
            '"description":"Snapshot the queues","command":"php artisan horizon:snapshot","expression":"0 * * * *","timezone":"UTC","nextRun":"2026-11-05 13:00:00","withoutOverlapping":false,"onOneServer":false,"inBackground":false,"environments":[],"filtered":false,"otherEnvironment":false,"lastRun":{"startedAt":"2026-11-05 12:00:02","result":"done","duration":"638.44ms"},"lastSkip":null,"status":"on_time","history":null',
            '"description":"Send the reports to [email]"',
            '"lastRun":{"startedAt":"2026-11-05 11:00:03","result":"fail","duration":"1s"},"lastSkip":null,"status":"late"',
            '"description":null,"command":"php artisan carts:prune"',
            '"lastRun":null,"lastSkip":null,"status":"never_seen"',
        ])
        ->assertDontSee(['SECRET123', 'jane@example.com']);
});

it('sees the tasks in an HTTP request, which never loaded the route files, and lists each once however often it is called', function (): void {
    Mcp::web('mcp/ops', OpsServer::class);
    $call = function (): array {
        /** @var string $text */
        $text = $this->postJson('mcp/ops', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'schedule', 'arguments' => []]])
            ->assertOk()
            ->json('result.content.0.text');

        /** @var array{tasks: list<array{description: string|null, status: string}>} $schedule */
        $schedule = json_decode($text, true, flags: JSON_THROW_ON_ERROR);

        return $schedule['tasks'];
    };

    expect(app(Schedule::class)->events())->toBeEmpty()
        ->and(array_column($call(), 'description'))->toBe(['Snapshot the queues', 'Send the reports to [email]', null])
        ->and(array_column($call(), 'status'))->toBe(['on_time', 'late', 'never_seen'])
        ->and(app(Schedule::class)->events())->toBeEmpty();
});

it('tells the agent what it cannot read', function (string $key, string $value, string $error): void {
    config([$key => $value]);

    OpsServer::tool(ScheduleTool::class)->assertHasErrors([$error]);
})->with([
    'an access log' => ['mcp-ops.schedule.source', 'server', 'mcp-ops.schedule.source must name a source of mcp-ops.sources in the monolog format, which holds the records of the run recorder, or in the console format'],
    'a log without a file' => ['mcp-ops.sources.cron.path', '/nonexistent/cron.log', 'No log file of cron exists yet. Check mcp-ops.sources.cron.path.'],
]);

it('shows the tool only to a user with the configured ability', function (int $id, bool $allowed): void {
    config(['mcp-ops.ability' => 'read-logs']);
    Gate::define('read-logs', static fn (GenericUser $user): bool => $user->getAuthIdentifier() === 1);

    if ($allowed) {
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tools()->assertRegistered(ScheduleTool::class);
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tool(ScheduleTool::class)->assertOk();
    } else {
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tools()->assertNotRegistered(ScheduleTool::class);
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tool(ScheduleTool::class)->assertNotRegistered();
    }
})->with([
    'allowed' => [1, true],
    'denied' => [2, false],
]);

it('hides the tool from every user once switched off', function (): void {
    config(['mcp-ops.tools.schedule' => false]);

    OpsServer::tools()->assertNotRegistered(ScheduleTool::class);
    OpsServer::tool(ScheduleTool::class)->assertNotRegistered();
});

it('hides the tool while no source holds the output of the scheduler', function (?string $source): void {
    config(['mcp-ops.schedule.source' => $source]);

    OpsServer::tools()->assertNotRegistered(ScheduleTool::class);
    OpsServer::tool(ScheduleTool::class)->assertNotRegistered();
})->with([
    'none' => null,
    'an empty name' => '',
]);

it('sums up the runs of a period where the source holds the records of the recorder', function (): void {
    config(['mcp-ops.schedule.source' => 'schedule-runs']);
    writeLogFile($this->logDirectory, 'schedule-runs-2026-11-04.log', [
        recordedRun('2026-11-04 11:00:00', artisanLogKey('horizon:snapshot'), 512, 'failed'),
        recordedRun('2026-11-04 12:00:00', 'curl https://api.example.com/reports?token=SECRET123'),
    ]);
    writeLogFile($this->logDirectory, 'schedule-runs-2026-11-05.log', [
        recordedRun('2026-11-05 00:00:00', artisanLogKey('carts:prune')),
        scheduleRunRecord('2026-11-05 11:59:00', artisanLogKey('horizon:snapshot'), 'skipped', ['reason' => 'paused']),
    ]);

    OpsServer::tool(ScheduleTool::class, ['from' => '2026-11-04', 'until' => '2026-11-04'])
        ->assertOk()
        ->assertSee([
            '"from":"2026-11-04","until":"2026-11-04"',
            '"lastRun":{"startedAt":"2026-11-04 11:00:00","result":"fail","duration":"512.00ms"},"lastSkip":{"at":"2026-11-05 11:59:00","reason":"paused"},"status":"late","history":{"runs":1,"failed":1,"skipped":0,"unfinished":0,"p50Ms":512,"maxMs":512,"lastFailedAt":"2026-11-04 11:00:00"}',
            '"lastRun":{"startedAt":"2026-11-04 12:00:00","result":"done","duration":"1,000.00ms"}',
        ])
        ->assertDontSee(['SECRET123', 'jane@example.com']);
});

it('takes from alone up to today, and until alone from the start of its day', function (?string $from, ?string $until, string $period): void {
    config(['mcp-ops.schedule.source' => 'schedule-runs']);
    writeLogFile($this->logDirectory, 'schedule-runs-2026-11-04.log', [recordedRun('2026-11-04 11:00:00', artisanLogKey('horizon:snapshot'))]);

    OpsServer::tool(ScheduleTool::class, array_filter(['from' => $from, 'until' => $until]))->assertOk()->assertSee($period);
})->with([
    'from' => ['2026-11-03', null, '"from":"2026-11-03","until":"2026-11-05"'],
    'until' => [null, '2026-11-04', '"from":"2026-11-04","until":"2026-11-04"'],
    'from with a time' => ['2026-11-04 11:00', null, '"from":"2026-11-04 11:00:00","until":"2026-11-05"'],
    'until with a time' => [null, '2026-11-04 11:00', '"from":"2026-11-04","until":"2026-11-04 11:00:59"'],
    'neither' => [null, null, '"from":null,"until":null'],
]);

it('refuses a period it cannot count', function (?string $from, ?string $until, string $error): void {
    config(['mcp-ops.schedule.source' => 'schedule-runs']);

    OpsServer::tool(ScheduleTool::class, array_filter(['from' => $from, 'until' => $until]))->assertHasErrors([$error]);
})->with([
    'no day' => ['yesterday', null, 'The from field must be a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s.'],
    'a day to come' => [null, '2026-11-06', 'The until field must be a date before or equal to now.'],
    'a time to come' => [null, '2026-11-05 12:06', 'The until field must be a date before or equal to now.'],
    'a time in another format' => ['2026-11-05T09:00:00Z', null, 'The from field must be a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s.'],
    'a start after its end' => ['2026-11-05', '2026-11-04', 'The period cannot start after it ends.'],
]);

it('takes no period over the output of schedule:run', function (): void {
    OpsServer::tool(ScheduleTool::class, ['from' => 'yesterday'])->assertOk()->assertSee('"from":null,"until":null');
});

it('reads back what the recorder wrote for a run of the scheduler', function (): void {
    $this->travelBack();
    Exceptions::fake();
    app()->useStoragePath($this->logDirectory);
    config([
        'mcp-ops.schedule' => ['record' => true, 'channel' => null, 'source' => 'schedule-runs', 'tolerance_minutes' => 5],
        'mcp-ops.sources.schedule-runs.path' => storage_path('logs/schedule-runs.log'),
    ]);
    new McpOpsServiceProvider(app())->boot();
    // The console loads the route files of the application before schedule:run, which the tests leave out.
    require scheduleRoutes($this->logDirectory, <<<'PHP'
        Schedule::exec('exit 3')->description('Export the orders');
        Schedule::call(static fn (): null => null)->name('Remind of orders');
        Schedule::call(static fn (): null => null)->name('Bill the orders')->skip(true);
        PHP);
    $today = date('Y-m-d');

    Artisan::call('schedule:run');

    /** @var string $text */
    $text = app(ScheduleTool::class)->handle(new Request(['from' => $today]), app(ScheduleService::class))->content()->toArray()['text'];

    /** @var array{tasks: list<array<string, mixed>>} $schedule */
    $schedule = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
    $tasks = array_slice($schedule['tasks'], -3);

    expect(array_column($tasks, 'status'))->toBe(['on_time', 'on_time', 'on_time'])
        ->and(array_column(array_filter(array_column($tasks, 'lastRun')), 'result'))->toBe(['fail', 'done'])
        ->and(data_get($tasks, '2.lastSkip.reason'))->toBe('condition_not_met')
        ->and(data_get($tasks, '*.history.failed'))->toBe([1, 0, 0]);
});

it('describes the period it takes where the source holds the records of the recorder', function (): void {
    config(['mcp-ops.schedule.source' => 'schedule-runs']);

    expect(app(ScheduleTool::class)->toArray())->toMatchSnapshot();
});

it('describes itself without naming any application', function (): void {
    expect(app(ScheduleTool::class)->toArray())->toMatchSnapshot();
});
