<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Contracts\Queues\HorizonHeartbeats;
use Fkrzski\LaravelMcpOps\Dto\Logs\ExceptionQueryDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\ExceptionSortEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\MaskEnum;
use Fkrzski\LaravelMcpOps\McpOpsServiceProvider;
use Fkrzski\LaravelMcpOps\Services\Health\HealthService;
use Fkrzski\LaravelMcpOps\Services\Logs\ExceptionGroupService;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Services\Schedule\ScheduleService;
use Fkrzski\LaravelMcpOps\Support\Health\HealthConfig;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\Support\Logs\LogSources;
use Fkrzski\LaravelMcpOps\Support\Logs\MessageSummary;
use Fkrzski\LaravelMcpOps\Support\Queries\SlowQueryConfig;
use Fkrzski\LaravelMcpOps\Support\Queues\FailedJobConfig;
use Fkrzski\LaravelMcpOps\Support\Queues\RedisHorizonHeartbeats;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleConfig;
use Fkrzski\LaravelMcpOps\ValueObjects\Health\DeployStep;
use Fkrzski\LaravelMcpOps\ValueObjects\Health\MonitoredQueue;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;
use Monolog\Level;

mutates(McpOpsServiceProvider::class);

it('reads the single Laravel log by default', function (): void {
    expect(app(LogSources::class)->all())->toEqual([new LogSource('laravel', LogFormatEnum::Monolog, storage_path('logs/laravel.log'))]);
});

it('builds the limits from the config', function (): void {
    config(['mcp-ops.limits' => [
        'default_entries' => 1,
        'max_entries' => 2,
        'page_characters' => 3,
        'scan_bytes' => 4,
        'entry_characters' => 5,
        'line_characters' => 6,
        'frame_characters' => 7,
        'default_groups' => 8,
        'max_groups' => 9,
        'default_jobs' => 10,
        'max_jobs' => 11,
        'default_routes' => 12,
        'max_routes' => 13,
    ]]);

    expect(app(LogLimits::class))->toEqual(new LogLimits(1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13));
});

it('keeps the default limits', function (): void {
    expect(app(LogLimits::class))->toEqual(new LogLimits(20, 50, 40_000, 128 * 1024 * 1024, 8_000, 2_000, 300, 10, 30, 10, 50, 20, 100));
});

it('keeps the default of a limit missing from an older published config', function (): void {
    config(['mcp-ops.limits' => array_diff_key(config()->array('mcp-ops.limits'), array_flip(['default_groups', 'max_groups', 'default_jobs', 'max_jobs', 'default_routes', 'max_routes']))]);

    expect(app(LogLimits::class))->toHaveProperties(['defaultGroups' => 10, 'maxGroups' => 30, 'defaultJobs' => 10, 'maxJobs' => 50, 'defaultRoutes' => 20, 'maxRoutes' => 100]);
});

it('makes the locations of the exceptions tool relative to the application', function (): void {
    $directory = logDirectory();
    writeLogFile($directory, 'laravel.log', [exceptionLogRecord('2026-11-05 10:00:00', 'RuntimeException', 'Mail timed out', base_path('app/Services/MailService.php').':12')]);

    $result = app(ExceptionGroupService::class)->groups(new ExceptionQueryDto(new LogSource('laravel', LogFormatEnum::Monolog, $directory.'/laravel.log'), LogPeriod::fromInput('2026-11-05', '2026-11-05'), Level::Error, ExceptionSortEnum::Count, limit: 10));
    File::deleteDirectory($directory);

    expect($result->groups[0]->location)->toBe('app/Services/MailService.php:12');
});

it('leaves the schedule tool without a source by default', function (): void {
    expect(app(ScheduleConfig::class))->toEqual(new ScheduleConfig(record: false, channel: null, source: null, toleranceMinutes: 5));
});

it('reads the recorder, the source and the tolerance of the schedule tool from the config', function (): void {
    config(['mcp-ops.schedule' => ['record' => true, 'channel' => 'stack', 'source' => 'cron', 'tolerance_minutes' => 15]]);

    expect(app(ScheduleConfig::class))->toEqual(new ScheduleConfig(record: true, channel: 'stack', source: 'cron', toleranceMinutes: 15));
});

it('keeps the schedule tool hidden with a config published before it existed', function (): void {
    config(['mcp-ops.schedule' => null]);

    expect(app(ScheduleConfig::class))->toEqual(new ScheduleConfig(record: false, channel: null, source: null, toleranceMinutes: 5));
});

it('tells the schedule tool the environment of the application', function (): void {
    app()->detectEnvironment(static fn (): string => 'staging');
    $directory = logDirectory();
    config([
        'mcp-ops.sources' => ['cron' => ['format' => 'console', 'path' => $directory.'/cron.log']],
        'mcp-ops.schedule.source' => 'cron',
    ]);
    scheduleRoutes($directory, "Schedule::command('reports:send')->environments(['production']);");
    writeLogFile($directory, 'cron.log', ['  2026-11-05 10:00:00 Running ['.artisanLogKey('carts:prune')."] 1s DONE\n"]);

    $task = app(ScheduleService::class)->schedule()->tasks[0];
    File::deleteDirectory($directory);

    expect($task->otherEnvironment)->toBeTrue();
});

it('reads neither a cache store, a queue nor a release by default, with the default thresholds', function (): void {
    expect(app(HealthConfig::class))->toEqual(new HealthConfig(cacheStores: [], queues: [], cacheFiles: 100_000, release: null, diskFreePercent: 10, queueWaitSeconds: 600, deploySteps: [DeployStep::migrations(database_path('migrations'))]));
});

it('reads the cache stores, the queues, the release and the thresholds of the health tool from the config', function (): void {
    config([
        'queue.default' => 'redis',
        'mcp-ops.health' => ['cache_stores' => ['redis', 'file'], 'queues' => ['tracking', 'sqs:reports'], 'cache_files' => 500, 'release' => 'v5.6.1', 'disk_free_percent' => 5, 'queue_wait_seconds' => 300, 'deploy_steps' => ['scripts' => ['table' => 'scripts', 'column' => 'name', 'paths' => ['/app/scripts']]]],
    ]);

    expect(app(HealthConfig::class))->toEqual(new HealthConfig(['redis', 'file'], [new MonitoredQueue('redis', 'tracking'), new MonitoredQueue('sqs', 'reports')], 500, 'v5.6.1', 5, 300, [new DeployStep('scripts', 'scripts', 'name', ['/app/scripts'])]));
});

it('reads neither a cache store, a queue nor a release with a config published before the health tool existed', function (): void {
    config(['mcp-ops.health' => null]);

    expect(app(HealthConfig::class))->toEqual(new HealthConfig(cacheStores: [], queues: [], cacheFiles: 100_000, release: null, diskFreePercent: 10, queueWaitSeconds: 600, deploySteps: [DeployStep::migrations(database_path('migrations'))]));
});

it('reads no deploy step with an empty list', function (): void {
    config(['mcp-ops.health.deploy_steps' => []]);

    expect(app(HealthConfig::class)->deploySteps)->toBeEmpty();
});

it('names a deploy step without a name by its position', function (): void {
    config(['mcp-ops.health.deploy_steps' => [['table' => 'scripts', 'column' => 'name', 'paths' => ['/app/scripts']]]]);

    expect(app(HealthConfig::class)->deploySteps)->toEqual([new DeployStep('0', 'scripts', 'name', ['/app/scripts'])]);
});

it('ships the operations of laravel-deploy-operations ready to uncomment', function (): void {
    $directory = logDirectory();
    File::put($directory.'/mcp-ops.php', (string) preg_replace('~^( +)// (?=[ \'\]])~m', '$1', File::get(__DIR__.'/../../config/mcp-ops.php')));

    config(['mcp-ops' => File::getRequire($directory.'/mcp-ops.php')]);
    File::deleteDirectory($directory);

    expect(app(HealthConfig::class)->deploySteps)->toEqual([
        DeployStep::migrations(database_path('migrations')),
        new DeployStep('operations', 'operations', 'operation', [base_path('operations')], nested: true, load: true),
    ]);
});

it('names no release with an empty one, as env() reads a variable left empty', function (): void {
    config(['mcp-ops.health.release' => '']);

    expect(app(HealthConfig::class)->release)->toBeNull();
});

it('tells the health tool when the package registered in the process, however many calls later', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 10:00:00'));
    // As an Octane worker registers the package once, before the calls it answers.
    new McpOpsServiceProvider(app())->register();

    $this->travel(5)->minutes();
    $first = app(HealthService::class)->health()->meta;
    $this->travel(5)->minutes();
    $second = app(HealthService::class)->health()->meta;

    expect([$first->processStartedAt, $first->checkedAt, $second->processStartedAt, $second->checkedAt])
        ->toBe(['2026-11-05 10:00:00', '2026-11-05 10:05:00', '2026-11-05 10:00:00', '2026-11-05 10:10:00']);
});

it('reads the OPcache of the process for the health tool', function (): void {
    $status = opcache_get_status(false);

    expect(app(HealthService::class)->health()->opcache->enabled)->toBe(is_array($status) && $status['opcache_enabled'] === true);
});

it('reads the heartbeats of Horizon from its Redis', function (): void {
    expect(app(HorizonHeartbeats::class))->toBeInstanceOf(RedisHorizonHeartbeats::class);
});

/**
 * How many listeners each event the slow query recorder listens to has.
 *
 * @return array<class-string, int>
 */
function slowQueryListeners(): array
{
    $events = [QueryExecuted::class, RouteMatched::class, RequestHandled::class, JobProcessing::class, JobAttempted::class, CommandStarting::class, CommandFinished::class];

    return array_combine($events, array_map(static fn (string $event): int => count(app('events')->getListeners($event)), $events));
}

it('records no slow query by default', function (): void {
    expect(app(SlowQueryConfig::class))->toEqual(new SlowQueryConfig(record: false, thresholdMs: 1000, channel: null, source: null));
});

it('reads the threshold, the channel and the source of slow queries from the config', function (): void {
    config(['mcp-ops.slow_queries' => ['record' => true, 'threshold_ms' => 250, 'channel' => 'stack', 'source' => 'slow-queries']]);

    expect(app(SlowQueryConfig::class))->toEqual(new SlowQueryConfig(record: true, thresholdMs: 250, channel: 'stack', source: 'slow-queries'));
});

it('writes slow queries to a file of their own with an empty channel, as env() reads a variable left empty', function (): void {
    config(['mcp-ops.slow_queries.channel' => '']);

    expect(app(SlowQueryConfig::class)->channel)->toBeNull();
});

it('hides the slow-queries tool with an empty source, as env() reads a variable left empty', function (): void {
    config(['mcp-ops.slow_queries.source' => '']);

    expect(app(SlowQueryConfig::class)->source)->toBeNull();
});

it('listens to the queries and to what runs them once slow queries are recorded', function (): void {
    $before = slowQueryListeners();
    config(['mcp-ops.slow_queries.record' => true]);

    new McpOpsServiceProvider(app())->boot();

    expect(slowQueryListeners())->toBe(array_map(static fn (int $listeners): int => $listeners + 1, $before));
});

it('registers no listener while slow queries are not recorded', function (?array $slowQueries): void {
    $before = slowQueryListeners();
    config(['mcp-ops.slow_queries' => $slowQueries]);

    new McpOpsServiceProvider(app())->boot();

    expect(slowQueryListeners())->toBe($before);
})->with([
    'turned off' => [['record' => false, 'threshold_ms' => 1000, 'channel' => null]],
    'a config published before it existed' => [null],
]);

/**
 * How many listeners each event the run recorder listens to has.
 *
 * @return array<class-string, int>
 */
function scheduleRunListeners(): array
{
    $events = [ScheduledTaskStarting::class, ScheduledTaskFinished::class, ScheduledTaskFailed::class, ScheduledBackgroundTaskFinished::class, ScheduledTaskSkipped::class];

    return array_combine($events, array_map(static fn (string $event): int => count(app('events')->getListeners($event)), $events));
}

it('writes the runs of the tasks to a file of their own with an empty channel, as env() reads a variable left empty', function (): void {
    config(['mcp-ops.schedule.channel' => '']);

    expect(app(ScheduleConfig::class)->channel)->toBeNull();
});

it('listens to the tasks of the scheduler once their runs are recorded', function (): void {
    $before = scheduleRunListeners();
    config(['mcp-ops.schedule.record' => true]);

    new McpOpsServiceProvider(app())->boot();

    expect(scheduleRunListeners())->toBe(array_map(static fn (int $listeners): int => $listeners + 1, $before));
});

it('registers no listener while the runs of the tasks are not recorded', function (?array $schedule): void {
    $before = scheduleRunListeners();
    config(['mcp-ops.schedule' => $schedule]);

    new McpOpsServiceProvider(app())->boot();

    expect(scheduleRunListeners())->toBe($before);
})->with([
    'turned off' => [['record' => false, 'channel' => null, 'source' => 'cron', 'tolerance_minutes' => 5]],
    'a config published before the recorder existed' => [['source' => 'cron', 'tolerance_minutes' => 5]],
    'a config published before the schedule tool existed' => [null],
]);

it('applies every built-in mask by default', function (): void {
    config(['database.connections' => []]);

    expect(app(LogRedactionService::class))->toEqual(new LogRedactionService(MaskEnum::cases(), []));
});

it('turns masks off and adds the custom ones from the config', function (): void {
    config([
        'database.connections' => [],
        'mcp-ops.masks' => ['secrets' => true, 'emails' => false, 'ip_addresses' => false, 'user_ids' => true, 'sql_values' => false, 'call_arguments' => false],
        'mcp-ops.custom_masks' => ['~order-\d+~' => '[order]'],
    ]);

    expect(app(LogRedactionService::class))->toEqual(new LogRedactionService([MaskEnum::Secrets, MaskEnum::UserIds], ['~order-\d+~' => '[order]']));
});

it('keeps a mask missing from an older published config on', function (): void {
    config(['mcp-ops.masks' => ['secrets' => false]]);

    expect(app(LogRedactionService::class)->masks)->not->toContain(MaskEnum::Secrets)
        ->toContain(MaskEnum::CallArguments);
});

it('tells the masks the driver of each connection', function (): void {
    config(['database.connections' => [
        'nothing' => null,
        'shop' => ['driver' => 'mysql', 'url' => null],
        'heroku' => ['driver' => 'mysql', 'url' => 'postgres://user:pass@localhost/shop'],
        'malformed' => ['driver' => 'mariadb', 'url' => 'mysql://user:pa/ss@:x/shop'],
        'driverless' => ['database' => 'shop'],
    ]]);

    expect(app(LogRedactionService::class))->toEqual(new LogRedactionService(MaskEnum::cases(), [], ['shop' => 'mysql', 'heroku' => 'pgsql', 'malformed' => 'mariadb']));
});

it('publishes the config file', function (): void {
    $published = [];

    foreach (ServiceProvider::pathsToPublish(McpOpsServiceProvider::class, 'mcp-ops-config') as $from => $to) {
        $published[(string) realpath($from)] = $to;
    }

    expect($published)->toBe([(string) realpath(__DIR__.'/../../config/mcp-ops.php') => config_path('mcp-ops.php')]);
});

it('hides the failed jobs of an application without queue.failed', function (): void {
    config(['queue' => ['default' => 'sync']]);

    expect(app(FailedJobConfig::class))->toEqual(new FailedJobConfig(driver: null, connection: null, table: ''));
});

it('sums up the messages of failed jobs relative to the application', function (): void {
    expect(app(MessageSummary::class)->of('No file at '.base_path('storage/orders.csv')))->toBe('No file at storage/orders.csv');
});
