<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Dto\Schedule\RunHistoryDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduledTaskDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleMetaDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleRunDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleSkipDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogRotationEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\MaskEnum;
use Fkrzski\LaravelMcpOps\Enums\Schedule\RunResultEnum;
use Fkrzski\LaravelMcpOps\Enums\Schedule\SkipReasonEnum;
use Fkrzski\LaravelMcpOps\Enums\Schedule\TaskStatusEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;
use Fkrzski\LaravelMcpOps\Services\Logs\LogReaderService;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Services\Schedule\ScheduleLoaderService;
use Fkrzski\LaravelMcpOps\Services\Schedule\ScheduleService;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\Support\Logs\LogSources;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleConfig;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleSource;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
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
    ?LogPeriod $period = null,
): ScheduleDto {
    $limits ??= logLimits();
    $config = new ScheduleConfig(false, null, $source, $toleranceMinutes);
    $redaction = new LogRedactionService(MaskEnum::cases(), ['~(order )\d+~' => '$1[order]']);

    return new ScheduleService(
        app(ScheduleLoaderService::class),
        new LogReaderService($limits),
        $redaction,
        monologRecordService($limits, $redaction),
        new ScheduleSource(new LogSources([
            new LogSource('schedule-runs', LogFormatEnum::Monolog, $directory.'/schedule-runs.log'),
            new LogSource('cron', LogFormatEnum::Console, $directory.'/cron.log', $daily ? LogRotationEnum::Daily : null, backups: 1),
            new LogSource('server', LogFormatEnum::Caddy, $directory.'/server.log'),
        ]), $config),
        $limits,
        $config,
        $environment,
    )->schedule($period);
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
        meta: new ScheduleMetaDto('cron', 'UTC', null, null, '2026-11-05', array_column(MaskEnum::cases(), 'value'), 1, incomplete: false, readBackTo: null),
        tasks: [
            new ScheduledTaskDto('Snapshot the queues', 'php artisan horizon:snapshot', '0 * * * *', 'UTC', '2026-11-05 13:00:00', false, false, false, [], false, false, new ScheduleRunDto('2026-11-05 11:00:02', RunResultEnum::Done, '1m 3s'), null, TaskStatusEnum::OnTime, null),
            new ScheduledTaskDto('Prune [stale] carts', null, '*/5 * * * *', 'UTC', '2026-11-05 12:05:00', false, false, false, [], false, false, new ScheduleRunDto('2026-11-05 11:55:00', RunResultEnum::Fail, '512.30ms'), null, TaskStatusEnum::OnTime, null),
        ],
        note: 'The tasks of the scheduler, in the order the application defines them. Every time is in meta.timezone, as the log writes it; timezone is the one the cron expression of the task is read in. lastRun is the newest Running line schedule:run wrote for the task to meta.source: when it started, whether it ended done or fail and how long it took. result and duration are null while the run is still going or when the log holds no end that fits it, as schedule:work can write the end of a long run on a line of its own; for a task inBackground they only tell that it started. status is on_time when the log holds a run since the task was last due more than 5 minutes ago, late when it does not, and never_seen when the log holds no run of the task at all. A filtered task runs only when its when() or skip() conditions allow, which are never called here, and an otherEnvironment task does not run in this environment, so neither is ever late. An onOneServer task may have run on another server, whose log is not read here. Tasks with the same command, or callbacks with the same description, share their runs. Reading stops once every task was found or after 1024 MB of log: then meta.incomplete is true and never_seen only covers what is newer than meta.readBackTo. lastSkip and history are null, as only the records of the run recorder of this package tell them.',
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

it('refuses a source that holds neither the records nor the output of schedule:run', function (?string $source): void {
    expect(fn (): ScheduleDto => readSchedule($this->logDirectory, source: $source))
        ->toThrow(InvalidLogConfigException::class, 'mcp-ops.schedule.source must name a source of mcp-ops.sources in the monolog format, which holds the records of the run recorder, or in the console format, which holds the output of schedule:run.');
})->with([
    'none' => null,
    'an access log' => 'server',
]);

describe('records of the run recorder', function (): void {
    it('tells every task its newest run, its skip since then and its history over the period', function (): void {
        scheduleRoutes($this->logDirectory, <<<'PHP'
            Schedule::command('orders:export')->dailyAt('02:00');
            Schedule::call(static fn (): null => null)->name('Remind of orders')->hourly()->when(static fn (): bool => false);
            PHP);
        writeLogFile($this->logDirectory, 'schedule-runs.log', [
            recordedRun('2026-11-03 02:00:00', artisanLogKey('orders:export'), 58_000, 'failed'),
            recordedRun('2026-11-04 02:00:00', artisanLogKey('orders:export'), 61_800),
            recordedRun('2026-11-05 02:00:00', artisanLogKey('orders:export'), 63_210),
            recordedRun('2026-11-05 11:00:00', 'Remind of orders', 512, 'failed'),
            scheduleRunRecord('2026-11-05 12:00:00', 'Remind of orders', 'skipped', ['reason' => 'condition_not_met']),
        ]);

        $schedule = readSchedule($this->logDirectory, 'schedule-runs', limits: logLimits(scanBytes: 1024 ** 3), period: LogPeriod::fromInput('2026-11-03', '2026-11-05'));

        expect($schedule)->toEqual(new ScheduleDto(
            meta: new ScheduleMetaDto('schedule-runs', 'UTC', '2026-11-03', '2026-11-05', '2026-11-03', array_column(MaskEnum::cases(), 'value'), 1, incomplete: false, readBackTo: null),
            tasks: [
                new ScheduledTaskDto(null, 'php artisan orders:export', '0 2 * * *', 'UTC', '2026-11-06 02:00:00', false, false, false, [], false, false, new ScheduleRunDto('2026-11-05 02:00:00', RunResultEnum::Done, '1m 3s'), null, TaskStatusEnum::OnTime, new RunHistoryDto(runs: 3, failed: 1, skipped: 0, unfinished: 0, p50Ms: 61_800, maxMs: 63_210, lastFailedAt: '2026-11-03 02:00:58')),
                new ScheduledTaskDto('Remind of orders', null, '0 * * * *', 'UTC', '2026-11-05 13:00:00', false, false, false, [], true, false, new ScheduleRunDto('2026-11-05 11:00:00', RunResultEnum::Fail, '512.00ms'), new ScheduleSkipDto('2026-11-05 12:00:00', SkipReasonEnum::ConditionNotMet), TaskStatusEnum::OnTime, new RunHistoryDto(runs: 1, failed: 1, skipped: 1, unfinished: 0, p50Ms: 512, maxMs: 512, lastFailedAt: '2026-11-05 11:00:00')),
            ],
            note: 'The tasks of the scheduler, in the order the application defines them. Every time is in meta.timezone, as the log writes it; timezone is the one the cron expression of the task is read in. The runs and skips come from the records the run recorder wrote to meta.source. lastRun is the newest run: when it started, whether it ended done or fail and how long it took, to the second for a task inBackground. result and duration are null while the run is still going, or when it was killed before it could log its end. lastSkip is the newest time since lastRun started that the task was due but did not run, null without one. Its reason is condition_not_met when a when() or skip() of the task said no or a run before it still held the lock of withoutOverlapping(), overlapping when another process took that lock at the same moment, paused, ran_on_another_server, or null where Laravel told none. status tells about the time the task was last due more than 5 minutes ago: on_time when it has run since, or was skipped since by a condition of its own or because it ran on another server, late when neither, such as with a paused scheduler or a lock that was never released, and never_seen when the log holds neither a run nor a skip of it. An otherEnvironment task does not run in this environment, so it is never late. history, null without from and until, sums up the runs that started from meta.from until meta.until: runs counts them all, failed those that failed, unfinished those without an end, still going or killed, and skipped the skips; p50Ms and maxMs are the times of the runs that ended, by the nearest rank, and lastFailedAt is when the newest failed run ended. lastRun, lastSkip and status never depend on from and until. Tasks with the same command, or callbacks with the same description, share their runs. Reading stops once every task was found and the period was read, or after 1024 MB of log: then meta.incomplete is true, and never_seen and history only cover what is newer than meta.readBackTo.',
        ));
    });

    it('reads back to the time the period starts at, not only to its day', function (): void {
        scheduleRoutes($this->logDirectory, "Schedule::call(static fn (): null => null)->name('export')->hourly();");
        writeLogFile($this->logDirectory, 'schedule-runs.log', [
            recordedRun('2026-11-05 09:00:00', 'export'),
            recordedRun('2026-11-05 10:00:00', 'export'),
            recordedRun('2026-11-05 11:00:00', 'export'),
        ]);

        expect(readSchedule($this->logDirectory, 'schedule-runs', period: LogPeriod::fromInput('2026-11-05 10:00', '2026-11-05'))->tasks[0]->history?->runs)->toBe(2);
    });

    it('tells a run or a skip it expects from a task that went missing', function (string $definition, string $records, TaskStatusEnum $status): void {
        $this->travelTo(CarbonImmutable::parse('2026-11-05 12:10:00'));
        scheduleRoutes($this->logDirectory, "Schedule::call(static fn (): null => null)->name('export')->hourly(){$definition};");
        writeLogFile($this->logDirectory, 'schedule-runs.log', [
            recordedRun('2026-11-04 01:00:00', 'Remind of orders'),
            $records,
        ]);

        expect(readSchedule($this->logDirectory, 'schedule-runs')->tasks[0]->status)->toBe($status);
    })->with([
        'a run since it was due' => ['', fn (): string => scheduleRunRecord('2026-11-05 12:00:00', 'export', 'started'), TaskStatusEnum::OnTime],
        'no run since it was due' => ['', fn (): string => scheduleRunRecord('2026-11-05 11:59:59', 'export', 'started'), TaskStatusEnum::Late],
        'neither a run nor a skip at all' => ['', fn (): string => '', TaskStatusEnum::NeverSeen],
        'a condition with neither since it was due' => ['->when(true)', fn (): string => scheduleRunRecord('2026-11-05 11:00:00', 'export', 'started'), TaskStatusEnum::Late],
        'a condition that skipped it' => ['->when(true)', fn (): string => scheduleRunRecord('2026-11-05 12:00:00', 'export', 'skipped', ['reason' => 'condition_not_met']), TaskStatusEnum::OnTime],
        'a condition that skipped it before it was due' => ['->when(true)', fn (): string => scheduleRunRecord('2026-11-05 11:59:59', 'export', 'skipped', ['reason' => 'condition_not_met']), TaskStatusEnum::Late],
        'a skip only a lock explains' => ['->withoutOverlapping()', fn (): string => scheduleRunRecord('2026-11-05 12:00:00', 'export', 'skipped', ['reason' => 'condition_not_met']), TaskStatusEnum::Late],
        'a skip a condition explains next to a lock' => ['->withoutOverlapping()->when(true)', fn (): string => scheduleRunRecord('2026-11-05 12:00:00', 'export', 'skipped', ['reason' => 'condition_not_met']), TaskStatusEnum::OnTime],
        'a lock another process took' => ['->withoutOverlapping()->when(true)', fn (): string => scheduleRunRecord('2026-11-05 12:00:00', 'export', 'skipped', ['reason' => 'overlapping']), TaskStatusEnum::Late],
        'a run on another server' => ['->onOneServer()', fn (): string => scheduleRunRecord('2026-11-05 12:00:00', 'export', 'skipped', ['reason' => 'ran_on_another_server']), TaskStatusEnum::OnTime],
        'a paused scheduler' => ['->when(true)', fn (): string => scheduleRunRecord('2026-11-05 12:00:00', 'export', 'skipped', ['reason' => 'paused']), TaskStatusEnum::Late],
        'a scheduler paused after a skip since it was due' => ['->when(true)', fn (): string => scheduleRunRecord('2026-11-05 12:00:00', 'export', 'skipped', ['reason' => 'condition_not_met']).scheduleRunRecord('2026-11-05 12:01:00', 'export', 'skipped', ['reason' => 'paused']), TaskStatusEnum::OnTime],
        'no reason, with a condition' => ['->when(true)', fn (): string => scheduleRunRecord('2026-11-05 12:00:00', 'export', 'skipped'), TaskStatusEnum::OnTime],
        'no reason, on one server' => ['->onOneServer()', fn (): string => scheduleRunRecord('2026-11-05 12:00:00', 'export', 'skipped'), TaskStatusEnum::OnTime],
        'no reason, with nothing to explain it' => ['->withoutOverlapping()', fn (): string => scheduleRunRecord('2026-11-05 12:00:00', 'export', 'skipped'), TaskStatusEnum::Late],
        'another environment' => ["->environments(['staging'])", fn (): string => scheduleRunRecord('2026-11-04 11:00:00', 'export', 'started'), TaskStatusEnum::OnTime],
    ]);

    it('tells the same runs and status with a period as without one', function (): void {
        scheduleRoutes($this->logDirectory, "Schedule::command('orders:export')->weeklyOn(1, '02:00');");
        writeLogFile($this->logDirectory, 'schedule-runs.log', [
            recordedRun('2026-11-02 02:00:00', artisanLogKey('orders:export')),
            recordedRun('2026-11-05 02:00:00', 'Remind of orders'),
        ]);

        $schedule = readSchedule($this->logDirectory, 'schedule-runs');
        $withPeriod = readSchedule($this->logDirectory, 'schedule-runs', period: LogPeriod::fromInput('2026-11-04', '2026-11-04'));

        expect(scheduleRuns($schedule))->toEqual([[new ScheduleRunDto('2026-11-02 02:00:00', RunResultEnum::Done, '1,000.00ms'), TaskStatusEnum::OnTime]])
            ->and(scheduleRuns($withPeriod))->toEqual(scheduleRuns($schedule))
            ->and($withPeriod->tasks[0]->history)->toEqual(new RunHistoryDto(0, 0, 0, 0, null, null, null))
            ->and([$schedule->meta->from, $schedule->meta->until, $schedule->tasks[0]->history])->toBe([null, null, null])
            ->and([$withPeriod->meta->from, $withPeriod->meta->until])->toBe(['2026-11-04', '2026-11-04']);
    });

    it('stops reading once every task was found and the period was read', function (?string $from, int $runs, bool $incomplete): void {
        scheduleRoutes($this->logDirectory, "Schedule::command('orders:export')->daily();");
        $records = array_map(static fn (int $day): string => recordedRun("2026-11-0{$day} 00:00:00", artisanLogKey('orders:export')), range(1, 5));
        writeLogFile($this->logDirectory, 'schedule-runs.log', $records);

        // Enough for the runs of three days and a record more.
        $schedule = readSchedule($this->logDirectory, 'schedule-runs', limits: logLimits(scanBytes: 3 * strlen($records[0]) + 1), period: $from === null ? null : LogPeriod::fromInput($from, '2026-11-05'));

        expect([$schedule->tasks[0]->history->runs ?? 0, $schedule->meta->incomplete])->toBe([$runs, $incomplete]);
    })->with([
        'no period' => [null, 0, false],
        'a period it reads whole' => ['2026-11-03', 3, false],
        'a period that starts before it stops' => ['2026-11-01', 3, true],
    ]);

    it('counts no history over the output of schedule:run', function (): void {
        scheduleRoutes($this->logDirectory, "Schedule::command('orders:export')->daily();");
        writeLogFile($this->logDirectory, 'cron.log', [scheduleRunLine('2026-11-05 00:00:01', artisanLogKey('orders:export'))]);

        $schedule = readSchedule($this->logDirectory, period: LogPeriod::fromInput('2026-11-04', '2026-11-05'));

        expect([$schedule->meta->from, $schedule->meta->until, $schedule->tasks[0]->history])->toBe([null, null, null]);
    });
});
