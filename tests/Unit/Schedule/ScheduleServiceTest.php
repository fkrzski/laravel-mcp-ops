<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduledTaskDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleMetaDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleRunDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogRotationEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\MaskEnum;
use Fkrzski\LaravelMcpOps\Enums\Schedule\RunResultEnum;
use Fkrzski\LaravelMcpOps\Enums\Schedule\TaskStatusEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;
use Fkrzski\LaravelMcpOps\Services\Logs\LogReaderService;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Services\Schedule\ScheduleLoaderService;
use Fkrzski\LaravelMcpOps\Services\Schedule\ScheduleService;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\Support\Logs\LogSources;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleConfig;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ProcessUtils;

mutates(ScheduleService::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00:00'));
    $this->logDirectory = logDirectory();
});

afterEach(function (): void {
    File::deleteDirectory($this->logDirectory);
});

function readSchedule(
    string $directory,
    ?string $source = 'cron',
    int $toleranceMinutes = 5,
    string $environment = 'production',
    ?LogLimits $limits = null,
    bool $daily = false,
): ScheduleDto {
    $limits ??= logLimits();

    return new ScheduleService(
        app(ScheduleLoaderService::class),
        new LogReaderService($limits),
        new LogRedactionService(MaskEnum::cases(), ['~(order )\d+~' => '$1[order]']),
        new LogSources([
            new LogSource('laravel', LogFormatEnum::Monolog, $directory.'/laravel.log'),
            new LogSource('cron', LogFormatEnum::Console, $directory.'/cron.log', $daily ? LogRotationEnum::Daily : null, backups: 1),
        ]),
        $limits,
        new ScheduleConfig(false, null, $source, $toleranceMinutes),
        $environment,
    )->schedule();
}

/**
 * The last run and the status of each task, in order.
 *
 * @return list<array{ScheduleRunDto|null, TaskStatusEnum}>
 */
function scheduleRuns(ScheduleDto $schedule): array
{
    return array_map(static fn (ScheduledTaskDto $task): array => [$task->lastRun, $task->status], $schedule->tasks);
}

it('tells every task its next run and its newest run in the log', function (): void {
    scheduleRoutes($this->logDirectory, <<<'PHP'
        Schedule::command('horizon:snapshot')->hourly()->description('Snapshot the queues');
        Schedule::call(static fn (): null => null)->name('Prune [stale] carts')->everyFiveMinutes();
        PHP);
    writeLogFile($this->logDirectory, 'cron.log.1', [
        scheduleRunLine('2026-11-05 10:00:01', artisanLogKey('horizon:snapshot'), duration: '1s'),
    ]);
    writeLogFile($this->logDirectory, 'cron.log', [
        "\n   INFO  Running scheduled tasks.\n\n",
        scheduleRunLine('2026-11-05 11:00:02', artisanLogKey('horizon:snapshot'), duration: '1m 3s'),
        "  ⇂ Snapshot the queues\n",
        scheduleRunLine('2026-11-05 11:55:00', 'Prune [stale] carts', 'FAIL', '512.30ms'),
    ]);

    expect(readSchedule($this->logDirectory, limits: logLimits(scanBytes: 1024 ** 3)))->toEqual(new ScheduleDto(
        meta: new ScheduleMetaDto('cron', 'UTC', '2026-11-05', array_column(MaskEnum::cases(), 'value'), 1, incomplete: false, readBackTo: null),
        tasks: [
            new ScheduledTaskDto('Snapshot the queues', 'php artisan horizon:snapshot', '0 * * * *', 'UTC', '2026-11-05 13:00:00', false, false, false, [], false, false, new ScheduleRunDto('2026-11-05 11:00:02', RunResultEnum::Done, '1m 3s'), TaskStatusEnum::OnTime),
            new ScheduledTaskDto('Prune [stale] carts', null, '*/5 * * * *', 'UTC', '2026-11-05 12:05:00', false, false, false, [], false, false, new ScheduleRunDto('2026-11-05 11:55:00', RunResultEnum::Fail, '512.30ms'), TaskStatusEnum::OnTime),
        ],
        note: 'The tasks of the scheduler, in the order the application defines them. Every time is in meta.timezone, as the log writes it; timezone is the one the cron expression of the task is read in. lastRun is the newest Running line schedule:run wrote for the task to meta.source: when it started, whether it ended done or fail and how long it took. result and duration are null while the run is still going or when the log holds no end that fits it, as schedule:work can write the end of a long run on a line of its own; for a task inBackground they only tell that it started. status is on_time when the log holds a run since the task was last due more than 5 minutes ago, late when it does not, and never_seen when the log holds no run of the task at all. A filtered task runs only when its when() or skip() conditions allow, which are never called here, and an otherEnvironment task does not run in this environment, so neither is ever late. An onOneServer task may have run on another server, whose log is not read here. Tasks with the same command, or callbacks with the same description, share their runs. Reading stops once every task was found or after 1024 MB of log: then meta.incomplete is true and never_seen only covers what is newer than meta.readBackTo.',
    ));
});

it('matches a task by the command line and the paths the console writes', function (): void {
    scheduleRoutes($this->logDirectory, <<<'PHP'
        Schedule::command('model:prune', ['--model' => ['Acme\Models\Cart', 'Acme\Models\Order']]);
        Schedule::exec('node '.base_path().'/scripts/report.js');
        Schedule::call(static fn (): null => null)->name('2026');
        PHP);
    writeLogFile($this->logDirectory, 'cron.log', [
        scheduleRunLine('2026-11-05 11:59:01', artisanLogKey(sprintf('model:prune --model=%s --model=%s', ProcessUtils::escapeArgument('Acme\Models\Cart'), ProcessUtils::escapeArgument('Acme\Models\Order')))),
        scheduleRunLine('2026-11-05 11:59:02', 'node scripts/report.js'),
        scheduleRunLine('2026-11-05 11:59:03', '2026'),
    ]);

    expect(array_column(scheduleRuns(readSchedule($this->logDirectory)), 1))->toBe([TaskStatusEnum::OnTime, TaskStatusEnum::OnTime, TaskStatusEnum::OnTime]);
});

it('tells a late task from one on time and one never seen', function (string $lastRun, int $toleranceMinutes, TaskStatusEnum $status): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:05:00'));
    scheduleRoutes($this->logDirectory, "Schedule::command('reports:send')->hourly();");
    writeLogFile($this->logDirectory, 'cron.log', [scheduleRunLine($lastRun, artisanLogKey('reports:send'))]);

    expect(readSchedule($this->logDirectory, toleranceMinutes: $toleranceMinutes)->tasks[0]->status)->toBe($status);
})->with([
    'ran when last due' => ['2026-11-05 12:00:05', 5, TaskStatusEnum::OnTime],
    'ran right on the due time' => ['2026-11-05 12:00:00', 5, TaskStatusEnum::OnTime],
    'missed the due time the tolerance has passed' => ['2026-11-05 11:00:05', 5, TaskStatusEnum::Late],
    'still within the tolerance' => ['2026-11-05 11:00:05', 6, TaskStatusEnum::OnTime],
    'missed the due time before too' => ['2026-11-05 10:00:05', 6, TaskStatusEnum::Late],
]);

it('marks a task the log never saw', function (): void {
    scheduleRoutes($this->logDirectory, "Schedule::command('reports:send')->hourly();");
    writeLogFile($this->logDirectory, 'cron.log', [scheduleRunLine('2026-11-05 11:00:00', artisanLogKey('carts:prune'))]);

    expect(scheduleRuns(readSchedule($this->logDirectory)))->toEqual([[null, TaskStatusEnum::NeverSeen]]);
});

it('never marks a task late whose runs it cannot judge', function (string $definition, string $environment, bool $otherEnvironment, TaskStatusEnum $status): void {
    scheduleRoutes($this->logDirectory, "Schedule::command('reports:send')->hourly(){$definition};");
    writeLogFile($this->logDirectory, 'cron.log', [scheduleRunLine('2026-11-04 11:00:00', artisanLogKey('reports:send'))]);

    $task = readSchedule($this->logDirectory, environment: $environment)->tasks[0];

    expect([$task->otherEnvironment, $task->status])->toBe([$otherEnvironment, $status]);
})->with([
    'with a condition' => ['->when(static fn (): bool => true)', 'production', false, TaskStatusEnum::OnTime],
    'in another environment' => ["->environments(['production'])", 'staging', true, TaskStatusEnum::OnTime],
    'in this environment' => ["->environments(['staging', 'production'])", 'production', false, TaskStatusEnum::Late],
    'in every environment' => ['', 'staging', false, TaskStatusEnum::Late],
]);

it('reads the cron expression in the timezone of the task and tells the times in the one of the log', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 03:30:00'));
    scheduleRoutes($this->logDirectory, "Schedule::command('reports:send')->dailyAt('04:00')->timezone('Europe/Warsaw');");
    writeLogFile($this->logDirectory, 'cron.log', [scheduleRunLine('2026-11-05 03:00:01', artisanLogKey('reports:send'))]);

    $task = readSchedule($this->logDirectory)->tasks[0];

    expect([$task->timezone, $task->nextRun, $task->status])->toBe(['Europe/Warsaw', '2026-11-06 03:00:00', TaskStatusEnum::OnTime]);
});

it('masks the description and the command of a task', function (): void {
    scheduleRoutes($this->logDirectory, <<<'PHP'
        Schedule::exec('curl https://api.example.com/ping?token=SECRET123')->description('Ping for order 42 and tell jane@example.com');
        Schedule::call(static fn (): null => null)->name('Mail jane@example.com');
        PHP);
    writeLogFile($this->logDirectory, 'cron.log', [scheduleRunLine('2026-11-05 11:59:00', 'Mail jane@example.com')]);

    $tasks = readSchedule($this->logDirectory)->tasks;

    expect([$tasks[0]->description, $tasks[0]->command, $tasks[1]->description, $tasks[1]->status])
        ->toBe(['Ping for order [order] and tell [email]', 'curl https://api.example.com/ping?token=[secret]', 'Mail [email]', TaskStatusEnum::OnTime]);
});

it('reads every day the log still holds', function (): void {
    scheduleRoutes($this->logDirectory, "Schedule::command('reports:send')->daily();");
    writeLogFile($this->logDirectory, 'cron-2026-11-03.log', [scheduleRunLine('2026-11-03 00:00:01', artisanLogKey('reports:send'))]);
    writeLogFile($this->logDirectory, 'cron-2026-11-05.log', ['  2026-11-05 00:00:01 Running ['.artisanLogKey('carts:prune')."] 1s DONE\n"]);

    $schedule = readSchedule($this->logDirectory, daily: true);

    expect([$schedule->meta->oldestDay, $schedule->tasks[0]->lastRun?->startedAt])->toBe(['2026-11-03', '2026-11-03 00:00:01']);
});

it('reads today alone while the log holds no time yet', function (): void {
    scheduleRoutes($this->logDirectory, "Schedule::command('reports:send');");
    writeLogFile($this->logDirectory, 'cron.log', ["\n   INFO  Running scheduled tasks.\n"]);

    $schedule = readSchedule($this->logDirectory);

    expect([$schedule->meta->oldestDay, $schedule->tasks[0]->status])->toBe([null, TaskStatusEnum::NeverSeen]);
});

it('stops reading once every task was found', function (): void {
    scheduleRoutes($this->logDirectory, "Schedule::command('reports:send');");
    writeLogFile($this->logDirectory, 'cron.log', [
        scheduleRunLine('2026-11-05 11:58:01', artisanLogKey('carts:prune')),
        scheduleRunLine('2026-11-05 11:59:01', artisanLogKey('reports:send')),
    ]);

    $schedule = readSchedule($this->logDirectory, limits: logLimits(scanBytes: 1));

    expect([$schedule->meta->incomplete, $schedule->meta->readBackTo, $schedule->tasks[0]->status])->toBe([false, null, TaskStatusEnum::OnTime]);
});

it('lists no tasks while the application has none', function (): void {
    writeLogFile($this->logDirectory, 'cron.log', [scheduleRunLine('2026-11-05 11:59:01', artisanLogKey('reports:send'))]);

    expect(readSchedule($this->logDirectory)->tasks)->toBeEmpty();
});

it('refuses a source that does not hold the output of schedule:run', function (?string $source): void {
    expect(fn (): ScheduleDto => readSchedule($this->logDirectory, source: $source))
        ->toThrow(InvalidLogConfigException::class, 'mcp-ops.schedule.source must name a source of mcp-ops.sources in the console format, which holds the output of schedule:run.');
})->with([
    'none' => null,
    'with levels' => 'laravel',
]);
