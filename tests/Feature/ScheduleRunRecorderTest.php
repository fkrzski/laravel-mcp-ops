<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Enums\Schedule\SkipReasonEnum;
use Fkrzski\LaravelMcpOps\McpOpsServiceProvider;
use Fkrzski\LaravelMcpOps\Recorders\ScheduleRunRecorder;
use Fkrzski\LaravelMcpOps\Support\Schedule\TaskName;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\CacheSchedulingMutex;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Console\Scheduling\ScheduledTaskSkipReason;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use Mockery\MockInterface;

mutates(ScheduleRunRecorder::class, TaskName::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-30 02:00:00'));
    $this->logDirectory = logDirectory();
    app()->useStoragePath($this->logDirectory);
    config(['logging.default' => 'null', 'cache.default' => 'array']);
});

afterEach(function (): void {
    File::deleteDirectory($this->logDirectory);
});

function recordScheduleRuns(?string $channel = null): void
{
    config(['mcp-ops.schedule.record' => true, 'mcp-ops.schedule.channel' => $channel]);

    new McpOpsServiceProvider(app())->boot();
}

function ownScheduleRunLog(): string
{
    return storage_path('logs/schedule-runs-'.date('Y-m-d').'.log');
}

/**
 * The context of each Scheduled task record of a log file, oldest first.
 *
 * @return list<array<string, mixed>>
 */
function scheduleRunRecords(?string $file = null): array
{
    $file ??= ownScheduleRunLog();

    if (! File::exists($file)) {
        return [];
    }

    $records = [];

    foreach (explode("\n", File::get($file)) as $line) {
        if (preg_match('~^\[[^\]]++\] testing\.INFO: Scheduled task (\{.*\}) $~', $line, $matches) === 1) {
            /** @var array<string, mixed> $context */
            $context = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
            $records[] = $context;
        }
    }

    return $records;
}

/**
 * A lock of withoutOverlapping() that looks free to the filters of a task, and that each run in turn gets or not.
 */
function racedMutex(bool ...$taken): EventMutex
{
    /** @var EventMutex&MockInterface $mutex */
    $mutex = Mockery::mock(EventMutex::class);
    $mutex->shouldReceive('exists')->andReturnFalse();
    $mutex->shouldReceive('create')->andReturn(...$taken);
    $mutex->shouldReceive('forget');

    return $mutex;
}

describe('runs', function (): void {
    it('writes one record at the start of a run and one at its end to a file of its own', function (): void {
        recordScheduleRuns();
        Schedule::call(fn () => $this->travelTo(CarbonImmutable::parse('2026-12-30 02:01:03.210')))->name('Export the orders');

        Artisan::call('schedule:run');

        $records = array_map(static fn (string $line): string => Str::after($line, '] '), explode("\n", File::get(ownScheduleRunLog())));

        expect(File::get(ownScheduleRunLog()))->toMatch('~^\[\d{4}-\d\d\-\d\d \d\d:\d\d:\d\d\] ~')
            ->and($records)->toBe([
                'testing.INFO: Scheduled task {"task":"Export the orders","state":"started"} ',
                'testing.INFO: Scheduled task {"task":"Export the orders","state":"done","startedAt":"2026-12-30 02:00:00","ms":63210} ',
                '',
            ]);
    });

    it('rounds the time of a run to whole milliseconds', function (string $end, int $ms): void {
        recordScheduleRuns();
        Schedule::call(fn () => $this->travelTo(CarbonImmutable::parse($end)))->name('Export the orders');

        Artisan::call('schedule:run');

        expect(scheduleRunRecords()[1]['ms'] ?? null)->toBe($ms);
    })->with([
        'up' => ['2026-12-30 02:00:00.0106', 11],
        'down' => ['2026-12-30 02:00:00.0104', 10],
    ]);

    it('names a command as schedule:run writes it, relative to the application', function (): void {
        recordScheduleRuns();
        $events = [
            Schedule::command('orders:export --force')->description('Export the orders'),
            Schedule::exec('node '.base_path().'/scripts/report.js'),
        ];

        foreach ($events as $event) {
            event(new ScheduledTaskSkipped($event));
        }

        expect(array_column(scheduleRunRecords(), 'task'))->toBe([artisanLogKey('orders:export --force'), 'node scripts/report.js']);
    });

    it('writes one failed record for a run that failed, and no done one', function (ScheduledEvent $task): void {
        Exceptions::fake();
        recordScheduleRuns();

        Artisan::call('schedule:run');

        expect(scheduleRunRecords())->toHaveCount(2)
            ->and(scheduleRunRecords()[0]['state'])->toBe('started')
            ->and(scheduleRunRecords()[1])->toMatchArray(['state' => 'failed', 'startedAt' => '2026-12-30 02:00:00', 'ms' => 0]);
    })->with([
        'a command that ends with another code than 0' => [fn (): ScheduledEvent => Schedule::exec('exit 3')],
        'a callback that throws' => [fn (): ScheduledEvent => Schedule::call(static fn (): never => throw new RuntimeException('Export failed'))],
        'a callback that returns false' => [fn (): ScheduledEvent => Schedule::call(static fn (): bool => false)],
    ]);

    it('writes a done record for a command that ends with 0', function (): void {
        recordScheduleRuns();
        Schedule::exec('exit 0');

        Artisan::call('schedule:run');

        expect(array_column(scheduleRunRecords(), 'state'))->toBe(['started', 'done']);
    });

    it('writes the end of a task in background once schedule:finish tells it, not as it was launched', function (string $code, string $state): void {
        recordScheduleRuns();
        $task = Schedule::command('orders:export')->runInBackground();

        event(new ScheduledTaskStarting($task));
        event(new ScheduledTaskFinished($task, 0.01));
        $launched = array_column(scheduleRunRecords(), 'state');
        Artisan::call('schedule:finish', ['id' => $task->mutexName(), 'code' => $code]);

        expect($launched)->toBe(['started'])
            ->and(scheduleRunRecords()[1])->toBe(['task' => artisanLogKey('orders:export'), 'state' => $state, 'startedAt' => null, 'ms' => null]);
    })->with([
        'done' => ['0', 'done'],
        'failed' => ['1', 'failed'],
    ]);
});

describe('skips', function (): void {
    it('writes a record with the reason of a skip', function (Closure $arrange, string $reason): void {
        recordScheduleRuns();
        $arrange(Schedule::call(static fn (): null => null)->name('Remind of orders'));

        Artisan::call('schedule:run');

        expect(scheduleRunRecords())->toBe([['task' => 'Remind of orders', 'state' => 'skipped', 'reason' => $reason]]);
    })->with([
        'a condition of its own' => [static fn (ScheduledEvent $task): ScheduledEvent => $task->when(static fn (): bool => false), 'condition_not_met'],
        'a paused scheduler' => [static fn (): int => Artisan::call('schedule:pause'), 'paused'],
        'a run on another server' => [static function (ScheduledEvent $task): void {
            app(CacheSchedulingMutex::class)->create($task->onOneServer(), now());
        }, 'ran_on_another_server'],
        'a run before it that holds the lock' => [static function (ScheduledEvent $task): void {
            $task->withoutOverlapping()->mutex->create($task);
        }, 'condition_not_met'],
    ]);

    it('writes no reason where Laravel tells none, as before 13.41', function (): void {
        recordScheduleRuns();
        $skip = new ScheduledTaskSkipped(Schedule::call(static fn (): null => null)->name('Remind of orders'));
        unset($skip->reason);

        event($skip);

        expect(scheduleRunRecords())->toBe([['task' => 'Remind of orders', 'state' => 'skipped', 'reason' => null]]);
    });

    it('takes a run turned away by withoutOverlapping() for a skip', function (): void {
        recordScheduleRuns();
        Schedule::exec('exit 0')->preventOverlapsUsing(racedMutex(false))->withoutOverlapping();

        Artisan::call('schedule:run');

        expect(scheduleRunRecords())->toBe([
            ['task' => 'exit 0', 'state' => 'started'],
            ['task' => 'exit 0', 'state' => 'skipped', 'startedAt' => '2026-12-30 02:00:00', 'reason' => 'overlapping'],
        ]);
    });

    it('takes a task in background turned away by withoutOverlapping() for a skip', function (): void {
        recordScheduleRuns();
        Schedule::exec('exit 0')->preventOverlapsUsing(racedMutex(false))->withoutOverlapping()->runInBackground();

        Artisan::call('schedule:run');

        expect(array_column(scheduleRunRecords(), 'state'))->toBe(['started', 'skipped']);
    });

    it('writes one skip for a run turned away after one that failed, whose failure Laravel tells again', function (ScheduledEvent $task): void {
        Exceptions::fake();
        recordScheduleRuns();
        $task->preventOverlapsUsing(racedMutex(true, false))->description('Export the orders')->withoutOverlapping();

        Artisan::call('schedule:run');
        Artisan::call('schedule:run');

        expect(array_column(scheduleRunRecords(), 'state'))->toBe(['started', 'failed', 'started', 'skipped']);
    })->with([
        'by its exit code' => [fn (): ScheduledEvent => Schedule::exec('exit 1')],
        'by its exception' => [fn (): ScheduledEvent => Schedule::call(static fn (): never => throw new RuntimeException('Export failed'))],
    ]);

    it('takes a run for done where Laravel does not tell one turned away, as before 13.13', function (): void {
        recordScheduleRuns();
        $task = new ScheduledEvent(racedMutex(), 'exit 0');
        unset($task->skippedBecauseOverlapping);

        event(new ScheduledTaskStarting($task));
        event(new ScheduledTaskFinished($task, 0.01));

        expect(array_column(scheduleRunRecords(), 'state'))->toBe(['started', 'done']);
    });

    it('knows every reason Laravel gives', function (): void {
        expect(array_column(SkipReasonEnum::cases(), 'value'))->toContain(...array_column(ScheduledTaskSkipReason::cases(), 'value'));
    });
});

describe('channel', function (): void {
    it('leaves every channel of the application out of its own file, the default one too', function (): void {
        config(['logging.default' => 'single', 'logging.channels.single.path' => storage_path('logs/laravel.log')]);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message;
        });
        recordScheduleRuns();
        Schedule::exec('exit 0');

        Artisan::call('schedule:run');

        expect(scheduleRunRecords())->toHaveCount(2)
            ->and(File::exists(storage_path('logs/laravel.log')))->toBeFalse()
            ->and($logged)->toBeEmpty();
    });

    it('writes to the channel named alone', function (): void {
        config(['logging.channels.shared' => ['driver' => 'single', 'path' => storage_path('logs/laravel.log')]]);
        recordScheduleRuns('shared');
        Schedule::exec('exit 0');

        Artisan::call('schedule:run');

        expect(scheduleRunRecords(storage_path('logs/laravel.log')))->toHaveCount(2)
            ->and(File::exists(ownScheduleRunLog()))->toBeFalse();
    });

    it('reports a record it cannot write and lets the task go on', function (): void {
        Exceptions::fake();
        File::ensureDirectoryExists(storage_path('logs'));
        File::put(storage_path('logs/laravel.log'), '');
        config(['logging.channels.broken' => ['driver' => 'single', 'path' => storage_path('logs/laravel.log/schedule-runs.log')]]);
        recordScheduleRuns('broken');
        $ran = false;
        Schedule::call(function () use (&$ran): void {
            $ran = true;
        });

        Artisan::call('schedule:run');

        expect($ran)->toBeTrue();
        Exceptions::assertReported(UnexpectedValueException::class);
    });
});
