<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Mcp\Servers\OpsServer;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Schedule\ScheduleTool;
use Illuminate\Auth\GenericUser;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Facades\Mcp;

mutates(ScheduleTool::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:05:00'));
    $this->logDirectory = logDirectory();

    config([
        'mcp-ops.sources' => [
            'laravel' => ['format' => 'monolog', 'path' => $this->logDirectory.'/laravel.log'],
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
            '{"meta":{"source":"cron","timezone":"UTC","oldestDay":"2026-11-05","masks":["secrets","emails","ip_addresses","user_ids","sql_values","call_arguments"],"customMasks":0,"incomplete":false,"readBackTo":null}',
            '"description":"Snapshot the queues","command":"php artisan horizon:snapshot","expression":"0 * * * *","timezone":"UTC","nextRun":"2026-11-05 13:00:00","withoutOverlapping":false,"onOneServer":false,"inBackground":false,"environments":[],"filtered":false,"otherEnvironment":false,"lastRun":{"startedAt":"2026-11-05 12:00:02","result":"done","duration":"638.44ms"},"status":"on_time"',
            '"description":"Send the reports to [email]"',
            '"lastRun":{"startedAt":"2026-11-05 11:00:03","result":"fail","duration":"1s"},"status":"late"',
            '"description":null,"command":"php artisan carts:prune"',
            '"lastRun":null,"status":"never_seen"',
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
    'a source with levels' => ['mcp-ops.schedule.source', 'laravel', 'mcp-ops.schedule.source must name a source of mcp-ops.sources in the console format'],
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

it('describes itself without naming any application', function (): void {
    expect(app(ScheduleTool::class)->toArray())->toMatchSnapshot();
});
