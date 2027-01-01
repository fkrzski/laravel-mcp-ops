<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologRecordDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\RunHistoryDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleRunDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleSkipDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\TaskRunsDto;
use Fkrzski\LaravelMcpOps\Enums\Schedule\RunResultEnum;
use Fkrzski\LaravelMcpOps\Enums\Schedule\SkipReasonEnum;
use Fkrzski\LaravelMcpOps\Support\Schedule\RunTally;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleRecordCollector;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
use Monolog\Level;

mutates(ScheduleRecordCollector::class, RunTally::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00:00'));
});

/**
 * What a collector finds in the records for the task export, read newest first until it is done.
 *
 * @param  list<string>  $records  Oldest first, as they are appended; one string can hold several.
 */
function collectedRecords(array $records, ?LogPeriod $period = null, string $task = 'export'): TaskRunsDto
{
    $collector = new ScheduleRecordCollector([$task], $period, monologRecordService());

    foreach (array_reverse(explode("\n", rtrim(implode('', $records), "\n"))) as $line) {
        $collector->add(new MonologRecordDto(substr($line, 1, 10), substr($line, 12, 8), Level::Info, [$line]));

        if ($collector->isDone(substr($line, 1, 19))) {
            break;
        }
    }

    return $collector->runs()[$task];
}

function collectedHistory(string ...$records): ?RunHistoryDto
{
    return collectedRecords(array_values($records), LogPeriod::fromInput('2026-12-01', '2026-12-31'))->history;
}

describe('last run', function (): void {
    it('takes the newest run with its result and its time', function (string $state, int $ms, RunResultEnum $result, string $duration): void {
        $runs = collectedRecords([
            recordedRun('2026-12-29 02:00:00', 'export', 5_000),
            recordedRun('2026-12-30 02:00:00', 'export', $ms, $state),
            recordedRun('2026-12-30 03:00:00', 'remind'),
        ]);

        expect($runs)->toEqual(new TaskRunsDto(new ScheduleRunDto('2026-12-30 02:00:00', $result, $duration)));
    })->with([
        'done' => ['done', 63_210, RunResultEnum::Done, '1m 3s'],
        'failed within a second' => ['failed', 512, RunResultEnum::Fail, '512.00ms'],
    ]);

    it('gives a run without an end neither a result nor a time', function (): void {
        $runs = collectedRecords([
            recordedRun('2026-12-29 02:00:00', 'export'),
            scheduleRunRecord('2026-12-30 02:00:00', 'export', 'started'),
        ]);

        expect($runs->lastRun)->toEqual(new ScheduleRunDto('2026-12-30 02:00:00', null, null));
    });

    it('gives each run its own end while runs overlap', function (): void {
        $runs = collectedRecords([
            scheduleRunRecord('2026-12-30 02:00:00', 'export', 'started'),
            scheduleRunRecord('2026-12-30 02:01:00', 'export', 'started'),
            scheduleRunRecord('2026-12-30 02:01:30', 'export', 'done', ['startedAt' => '2026-12-30 02:00:00', 'ms' => 90_000]),
        ]);

        expect($runs->lastRun)->toEqual(new ScheduleRunDto('2026-12-30 02:01:00', null, null));
    });

    it('matches a start written in the second after the one its end names', function (string $startedAt, ?RunResultEnum $result): void {
        $runs = collectedRecords([
            scheduleRunRecord('2026-12-30 02:00:01', 'export', 'started'),
            scheduleRunRecord('2026-12-30 02:00:05', 'export', 'done', ['startedAt' => $startedAt, 'ms' => 4_100]),
        ]);

        expect($runs->lastRun?->result)->toBe($result);
    })->with([
        'the same second' => ['2026-12-30 02:00:01', RunResultEnum::Done],
        'the second before' => ['2026-12-30 02:00:00', RunResultEnum::Done],
        'two seconds before' => ['2026-12-30 01:59:59', null],
        'the second after' => ['2026-12-30 02:00:02', null],
    ]);

    it('counts the time of a task in background from its start to the second', function (): void {
        $runs = collectedRecords([
            scheduleRunRecord('2026-12-30 02:00:00', 'export', 'started'),
            scheduleRunRecord('2026-12-30 02:01:03', 'export', 'failed', ['startedAt' => null, 'ms' => null]),
        ]);

        expect($runs->lastRun)->toEqual(new ScheduleRunDto('2026-12-30 02:00:00', RunResultEnum::Fail, '1m 3s'));
    });
});

describe('skips', function (): void {
    it('keeps the newest skip for each reason since the last run', function (): void {
        $runs = collectedRecords([
            scheduleRunRecord('2026-12-30 01:00:00', 'export', 'skipped', ['reason' => 'ran_on_another_server']),
            recordedRun('2026-12-30 02:00:00', 'export'),
            scheduleRunRecord('2026-12-30 03:00:00', 'export', 'skipped', ['reason' => 'condition_not_met']),
            scheduleRunRecord('2026-12-30 04:00:00', 'export', 'skipped', ['reason' => 'condition_not_met']),
            scheduleRunRecord('2026-12-30 05:00:00', 'export', 'skipped', ['reason' => null]),
            scheduleRunRecord('2026-12-30 06:00:00', 'remind', 'skipped', ['reason' => 'paused']),
        ], LogPeriod::fromInput('2026-12-30', '2026-12-30'));

        expect($runs->skips)->toEqual([
            new ScheduleSkipDto('2026-12-30 05:00:00', null),
            new ScheduleSkipDto('2026-12-30 04:00:00', SkipReasonEnum::ConditionNotMet),
        ]);
    });

    it('takes a reason it does not know for none', function (): void {
        $runs = collectedRecords([scheduleRunRecord('2026-12-30 05:00:00', 'export', 'skipped', ['reason' => 'lunch'])]);

        expect($runs)->toEqual(new TaskRunsDto(null, [new ScheduleSkipDto('2026-12-30 05:00:00', null)]));
    });

    it('takes a start that was turned away for a skip, not for a run', function (): void {
        $runs = collectedRecords([
            recordedRun('2026-12-30 02:00:00', 'export', 90_000),
            scheduleRunRecord('2026-12-30 02:05:00', 'export', 'started'),
            scheduleRunRecord('2026-12-30 02:05:00', 'export', 'skipped', ['startedAt' => '2026-12-30 02:05:00', 'reason' => 'overlapping']),
        ], LogPeriod::fromInput('2026-12-30', '2026-12-30'));

        expect($runs)->toEqual(new TaskRunsDto(
            new ScheduleRunDto('2026-12-30 02:00:00', RunResultEnum::Done, '1m 30s'),
            [new ScheduleSkipDto('2026-12-30 02:05:00', SkipReasonEnum::Overlapping)],
            new RunHistoryDto(runs: 1, failed: 0, skipped: 1, unfinished: 0, p50Ms: 90_000, maxMs: 90_000, lastFailedAt: null),
        ));
    });
});

describe('history', function (): void {
    it('sums up the runs and skips of the period', function (): void {
        $history = collectedHistory(
            recordedRun('2026-12-26 02:00:00', 'export', 61_800),
            recordedRun('2026-12-27 02:00:00', 'export', 57_000, 'failed'),
            recordedRun('2026-12-28 02:00:00', 'export', 93_400),
            recordedRun('2026-12-29 02:00:00', 'export', 58_000, 'failed'),
            scheduleRunRecord('2026-12-30 02:00:00', 'export', 'started'),
            scheduleRunRecord('2026-12-31 02:00:00', 'export', 'skipped', ['reason' => 'paused']),
            scheduleRunRecord('2026-12-31 03:00:00', 'export', 'skipped', ['reason' => 'paused']),
            recordedRun('2026-12-31 04:00:00', 'remind'),
        );

        expect($history)->toEqual(new RunHistoryDto(runs: 5, failed: 2, skipped: 2, unfinished: 1, p50Ms: 58_000, maxMs: 93_400, lastFailedAt: '2026-12-29 02:00:58'));
    });

    it('counts a run by the day it started and a skip by its own', function (): void {
        $runs = collectedRecords([
            recordedRun('2026-12-27 23:59:59', 'export', 5_000),
            recordedRun('2026-12-28 00:00:00', 'export', 1_000),
            scheduleRunRecord('2026-12-28 12:00:00', 'export', 'skipped', ['reason' => 'paused']),
            recordedRun('2026-12-29 23:59:59', 'export', 2_000),
            scheduleRunRecord('2026-12-30 00:00:00', 'export', 'skipped', ['reason' => 'paused']),
            recordedRun('2026-12-30 02:00:00', 'export', 9_000, 'failed'),
        ], LogPeriod::fromInput('2026-12-28', '2026-12-29'));

        expect($runs)->toEqual(new TaskRunsDto(
            new ScheduleRunDto('2026-12-30 02:00:00', RunResultEnum::Fail, '9s'),
            history: new RunHistoryDto(runs: 2, failed: 0, skipped: 1, unfinished: 0, p50Ms: 1_000, maxMs: 2_000, lastFailedAt: null),
        ));
    });

    it('takes the median time by the nearest rank', function (): void {
        $history = collectedHistory(...array_map(static fn (int $run): string => recordedRun(sprintf('2026-12-30 %02d:%02d:00', intdiv($run, 60), $run % 60), 'export', 52 - $run), range(1, 51)));

        expect([$history?->p50Ms, $history?->maxMs])->toBe([26, 51]);
    });

    it('counts the runs that started and the skips within a period that has a time', function (): void {
        $runs = collectedRecords([
            recordedRun('2026-12-30 13:59:59', 'export'),
            recordedRun('2026-12-30 14:00:00', 'export', 2_000),
            scheduleRunRecord('2026-12-30 16:30:59', 'export', 'skipped', ['reason' => 'paused']),
            scheduleRunRecord('2026-12-30 16:31:00', 'export', 'skipped', ['reason' => 'paused']),
        ], LogPeriod::fromInput('2026-12-30 14:00', '2026-12-30 16:30'));

        expect($runs->history)->toEqual(new RunHistoryDto(runs: 1, failed: 0, skipped: 1, unfinished: 0, p50Ms: 2_000, maxMs: 2_000, lastFailedAt: null));
    });

    it('gives each end of a task in background to the newest start before it', function (): void {
        $end = ['startedAt' => null, 'ms' => null];
        $history = collectedHistory(
            scheduleRunRecord('2026-12-30 01:00:00', 'export', 'started'),
            scheduleRunRecord('2026-12-30 01:00:10', 'export', 'done', $end),
            // Killed with its server, so it never ended.
            scheduleRunRecord('2026-12-30 02:00:00', 'export', 'started'),
            scheduleRunRecord('2026-12-30 03:00:00', 'export', 'started'),
            scheduleRunRecord('2026-12-30 03:00:20', 'export', 'done', $end),
        );

        expect($history)->toEqual(new RunHistoryDto(runs: 3, failed: 0, skipped: 0, unfinished: 1, p50Ms: 10_000, maxMs: 20_000, lastFailedAt: null));
    });

    it('gives a second end of one run in background to none', function (): void {
        $end = ['startedAt' => null, 'ms' => null];
        $history = collectedHistory(
            scheduleRunRecord('2026-12-30 01:00:00', 'export', 'started'),
            scheduleRunRecord('2026-12-30 01:00:10', 'export', 'done', $end),
            scheduleRunRecord('2026-12-30 01:00:12', 'export', 'done', $end),
            scheduleRunRecord('2026-12-30 02:00:00', 'export', 'started'),
            scheduleRunRecord('2026-12-30 02:00:20', 'export', 'done', $end),
            scheduleRunRecord('2026-12-30 02:00:22', 'export', 'done', $end),
        );

        expect($history)->toEqual(new RunHistoryDto(runs: 2, failed: 0, skipped: 0, unfinished: 0, p50Ms: 10_000, maxMs: 20_000, lastFailedAt: null));
    });

    it('prefers the end that names the start of a run over one that names the second before', function (): void {
        $history = collectedHistory(
            scheduleRunRecord('2026-12-30 01:00:00', 'export', 'started'),
            scheduleRunRecord('2026-12-30 01:00:01', 'export', 'started'),
            scheduleRunRecord('2026-12-30 01:00:02', 'export', 'done', ['startedAt' => '2026-12-30 01:00:00', 'ms' => 2_000]),
            scheduleRunRecord('2026-12-30 01:00:04', 'export', 'done', ['startedAt' => '2026-12-30 01:00:01', 'ms' => 3_000]),
        );

        expect($history?->unfinished)->toBe(0);
    });
});

it('passes over what is no record of a run', function (string $record): void {
    expect(collectedRecords([$record], LogPeriod::fromInput('2026-12-30', '2026-12-30')))->toEqual(new TaskRunsDto(history: new RunHistoryDto(0, 0, 0, 0, null, null, null)));
})->with([
    'another message' => [fn (): string => scheduleRunRecord('2026-12-30 01:00:00', 'export', 'started', message: 'Slow query')],
    'an unknown state' => [fn (): string => scheduleRunRecord('2026-12-30 01:00:00', 'export', 'queued')],
    'no text as the state' => [fn (): string => scheduleRunRecord('2026-12-30 01:00:00', 'export', 'started', ['state' => 1])],
    'no text as the task' => [fn (): string => scheduleRunRecord('2026-12-30 01:00:00', 'export', 'started', ['task' => 1])],
]);

it('tells a task apart whose name is a number', function (): void {
    expect(collectedRecords([recordedRun('2026-12-30 02:00:00', '2026')], task: '2026')->lastRun?->startedAt)->toBe('2026-12-30 02:00:00');
});

it('is done once every task was found and a record more than five minutes older than the period is read', function (): void {
    $collector = new ScheduleRecordCollector(['export', 'remind'], LogPeriod::fromInput('2026-12-29', '2026-12-30'), monologRecordService());
    $start = static fn (string $task): MonologRecordDto => new MonologRecordDto('2026-12-30', '02:00:00', Level::Info, [rtrim(scheduleRunRecord('2026-12-30 02:00:00', $task, 'started'), "\n")]);

    $collector->add($start('export'));
    $afterOne = $collector->isDone('2026-12-28 23:54:59');
    $collector->add($start('remind'));

    expect([$afterOne, $collector->isDone('2026-12-28 23:55:00'), $collector->isDone('2026-12-28 23:54:59')])->toBe([false, false, true]);
});
