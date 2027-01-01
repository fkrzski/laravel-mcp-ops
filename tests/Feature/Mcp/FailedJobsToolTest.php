<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Mcp\Servers\OpsServer;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Queues\FailedJobsTool;
use Fkrzski\LaravelMcpOps\Services\Logs\MonologRecordService;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\FailingJob;

mutates(FailedJobsTool::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00'));
    useFailedJobsTable();
    storeFailedJob('2026-12-30 09:00:00', 'App\Jobs\SendInvoices', printedException('LogicException', 'No address', '/app/app/Jobs/SendInvoices.php:12'));
    storeFailedJob('2026-12-31 09:00:00', uuid: '0b8e3f0a-6f0e-4d5e-9a55-0f6f2c1f7a11');
    storeFailedJob('2026-12-31 10:00:00', queue: 'sync', uuid: '1c9f4a1b-7a1f-4e6f-8b66-1a7a3d2a8b22');
    storeFailedJob('2026-12-31 11:00:00', 'App\Jobs\PruneCarts');
});

it('groups the jobs that failed today, without their arguments', function (): void {
    app()->instance(MonologRecordService::class, monologRecordService());

    OpsServer::tool(FailedJobsTool::class)
        ->assertOk()
        ->assertSee([
            '{"meta":{"driver":"database-uuids","from":"2026-12-31","until":"2026-12-31","oldestDay":"2026-12-30","masks":["secrets","emails","ip_addresses","user_ids","sql_values","call_arguments"],"customMasks":0,"incomplete":false,"readBackTo":null}',
            '"groups":[{"job":"App\\\\Jobs\\\\SyncOrders","class":"RuntimeException","message":"Orders timed out","location":"app/Services/OrderClient.php:41","count":2,"perDay":{"2026-12-31":2},"perHour":{"09":1,"10":1},"firstSeen":"2026-12-31 09:00:00","lastSeen":"2026-12-31 10:00:00","queues":{"redis:sync":1,"redis:default":1},"newestIds":["1c9f4a1b-7a1f-4e6f-8b66-1a7a3d2a8b22","0b8e3f0a-6f0e-4d5e-9a55-0f6f2c1f7a11"],"sample":"RuntimeException: Orders timed out in /app/app/Services/OrderClient.php:41\nStack trace:"}',
            '"totalGroups":2',
        ])
        ->assertDontSee(['jane@example.com', 'SendInvoices']);
});

it('reads the file driver too', function (): void {
    $directory = logDirectory();
    config(['queue.failed' => ['driver' => 'file', 'path' => $directory.'/failed-jobs.json']]);
    storeFailedJob('2026-12-31 09:00:00', 'App\Jobs\SendInvoices');

    OpsServer::tool(FailedJobsTool::class)
        ->assertOk()
        ->assertSee(['"driver":"file"', '"job":"App\\\\Jobs\\\\SendInvoices"', '"totalGroups":1'])
        ->assertDontSee('jane@example.com');

    File::deleteDirectory($directory);
});

it('reads a job a queue worker of Laravel gave up on', function (): void {
    config(['queue.connections.database' => ['driver' => 'database', 'connection' => 'failed', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]]);
    Schema::connection('failed')->create('jobs', static function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->string('queue');
        $blueprint->longText('payload');
        $blueprint->unsignedTinyInteger('attempts');
        $blueprint->unsignedInteger('reserved_at')->nullable();
        $blueprint->unsignedInteger('available_at');
        $blueprint->unsignedInteger('created_at');
    });
    app()->instance(MonologRecordService::class, monologRecordService(basePath: dirname(__DIR__, 3)));

    dispatch(new FailingJob('Jane Doe'))->onConnection('database')->onQueue('sync');
    Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'sync', '--once' => true, '--tries' => 1]);

    OpsServer::tool(FailedJobsTool::class, ['sort' => 'last_seen', 'limit' => 1])
        ->assertOk()
        ->assertSee([
            '"groups":[{"job":"Tests\\\\Fixtures\\\\FailingJob","class":"RuntimeException","message":"Sync failed after [number] tries","location":"tests/Fixtures/FailingJob.php:',
            '"queues":{"database:sync":1}',
            '"sample":"LogicException: No route in ',
        ])
        ->assertDontSee('Jane Doe');
});

/**
 * The arguments that are set, so a dataset can name only the ones it sends.
 *
 * @return array<string, string|int>
 */
function failedJobsToolArguments(?string $from = null, ?string $until = null, ?string $sort = null, ?int $limit = null): array
{
    return array_filter(['from' => $from, 'until' => $until, 'sort' => $sort, 'limit' => $limit], static fn (string|int|null $value): bool => $value !== null);
}

it('groups the days, order and number of groups asked for', function (string $see, string $dontSee, ?string $from = null, ?string $until = null, ?string $sort = null, ?int $limit = null): void {
    OpsServer::tool(FailedJobsTool::class, failedJobsToolArguments($from, $until, $sort, $limit))
        ->assertOk()
        ->assertSee($see)
        ->assertDontSee($dontSee);
})->with([
    'a longer period' => ['see' => '"totalGroups":3', 'dontSee' => '"perHour":{', 'from' => '2026-12-30'],
    'a part of a day' => ['see' => '"count":1,"perDay":{"2026-12-31":1},"perHour":{"10":1}', 'dontSee' => 'PruneCarts', 'from' => '2026-12-31 09:30', 'until' => '2026-12-31 10:00'],
    'an earlier day' => ['see' => 'SendInvoices', 'dontSee' => 'SyncOrders', 'from' => '2026-12-30', 'until' => '2026-12-30'],
    'the most frequent first' => ['see' => '"groups":[{"job":"App\\\\Jobs\\\\SyncOrders"', 'dontSee' => '"groups":[{"job":"App\\\\Jobs\\\\PruneCarts"', 'sort' => 'count'],
    'the most recent first' => ['see' => '"groups":[{"job":"App\\\\Jobs\\\\PruneCarts"', 'dontSee' => '"groups":[{"job":"App\\\\Jobs\\\\SyncOrders"', 'sort' => 'last_seen'],
    'fewer groups' => ['see' => '"totalGroups":2', 'dontSee' => 'PruneCarts', 'limit' => 1],
]);

it('refuses what it cannot count', function (string $error, ?string $from = null, ?string $until = null, ?string $sort = null, ?int $limit = null): void {
    OpsServer::tool(FailedJobsTool::class, failedJobsToolArguments($from, $until, $sort, $limit))->assertHasErrors([$error]);
})->with([
    'a period that ends before it starts' => ['error' => 'The period cannot start after it ends.', 'from' => '2026-12-31', 'until' => '2026-12-30'],
    'a time to come' => ['error' => 'The until field must be a date before or equal to now.', 'until' => '2026-12-31 12:00:01'],
    'a time in another format' => ['error' => 'The from field must be a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s.', 'from' => '2026-12-31T09:00:00Z'],
    'a day to come' => ['error' => 'The until field must be a date before or equal to now.', 'until' => '2027-01-01'],
    'a first day to come' => ['error' => 'The from field must be a date before or equal to now.', 'from' => '2027-01-01'],
    'a day in another format' => ['error' => 'The from field must be a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s.', 'from' => '31.12.2026'],
    'a last day in another format' => ['error' => 'The until field must be a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s.', 'until' => '31.12.2026'],
    'an unknown order' => ['error' => 'The selected sort is invalid.', 'sort' => 'oldest'],
    'more groups than configured' => ['error' => 'The limit field must not be greater than 30.', 'limit' => 31],
    'no groups' => ['error' => 'The limit field must be at least 1.', 'limit' => 0],
]);

it('names the class alone of an error of the store', function (string $key, string $value, string $class): void {
    config([$key => $value]);

    OpsServer::tool(FailedJobsTool::class)
        ->assertHasErrors(['The failed jobs could not be read from the store in queue.failed: '.$class.'. The message is left out, as it can name the hosts and credentials of the config.'])
        ->assertDontSee(['failures', 'secret-host']);
})->with([
    'a missing table' => ['queue.failed.table', 'failures', QueryException::class],
    'a connection that is not set up' => ['queue.failed.database', 'secret-host', InvalidArgumentException::class],
]);

it('takes the number of groups from the config', function (): void {
    config(['mcp-ops.limits.default_groups' => 1, 'mcp-ops.limits.max_groups' => 3]);

    OpsServer::tool(FailedJobsTool::class)->assertSee('"totalGroups":2')->assertDontSee('PruneCarts');
    OpsServer::tool(FailedJobsTool::class, ['limit' => 4])->assertHasErrors(['The limit field must not be greater than 3.']);
});

it('shows the tool only to a user with the configured ability', function (int $id, bool $allowed): void {
    config(['mcp-ops.ability' => 'read-logs']);
    Gate::define('read-logs', static fn (GenericUser $user): bool => $user->getAuthIdentifier() === 1);

    if ($allowed) {
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tools()->assertRegistered(FailedJobsTool::class);
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tool(FailedJobsTool::class)->assertOk();
    } else {
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tools()->assertNotRegistered(FailedJobsTool::class);
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tool(FailedJobsTool::class)->assertNotRegistered();
    }
})->with([
    'allowed' => [1, true],
    'denied' => [2, false],
]);

it('hides the tool from every user once switched off', function (): void {
    config(['mcp-ops.tools.failed-jobs' => false]);

    OpsServer::tools()->assertNotRegistered(FailedJobsTool::class);
    OpsServer::tool(FailedJobsTool::class)->assertNotRegistered();
});

it('shows the tool with a config published before it existed', function (): void {
    config(['mcp-ops.tools' => ['log-entries' => true]]);

    OpsServer::tools()->assertRegistered(FailedJobsTool::class);
});

it('hides the tool for a store it cannot read', function (?array $failed): void {
    config(['queue.failed' => $failed]);

    OpsServer::tools()->assertNotRegistered(FailedJobsTool::class);
    OpsServer::tool(FailedJobsTool::class)->assertNotRegistered();
})->with([
    'null' => [['driver' => 'null']],
    'dynamodb' => [['driver' => 'dynamodb', 'region' => 'eu-west-1', 'table' => 'failed_jobs']],
    'none' => [[]],
]);

it('describes its parameters from the config', function (): void {
    config(['mcp-ops.limits.default_groups' => 5, 'mcp-ops.limits.max_groups' => 15, 'mcp-ops.limits.scan_bytes' => 1024 ** 3]);

    $schema = app(FailedJobsTool::class)->toArray();

    expect(data_get($schema, 'inputSchema.properties.sort'))->toEqual(['type' => 'string', 'description' => 'count lists the jobs that failed most often first, last_seen the ones that failed most recently.', 'enum' => ['count', 'last_seen'], 'default' => 'count'])
        ->and(data_get($schema, 'inputSchema.properties.limit'))->toEqual(['type' => 'integer', 'description' => 'Most groups to list; totalGroups tells how many the period holds. Counting stops after reading 1024 MB of jobs, and meta.incomplete then says so.', 'default' => 5, 'minimum' => 1, 'maximum' => 15]);
});

it('describes itself without naming any application', function (): void {
    expect(app(FailedJobsTool::class)->toArray())->toMatchSnapshot();
});
