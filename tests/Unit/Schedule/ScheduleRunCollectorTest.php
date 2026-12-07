<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Dto\Logs\ConsoleLineDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleRunDto;
use Fkrzski\LaravelMcpOps\Enums\Schedule\RunResultEnum;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleRunCollector;

mutates(ScheduleRunCollector::class);

/**
 * The lines of a console log, oldest first, as the log reader hands them over: a line without a time of its own takes the one of the line above it.
 *
 * @param  list<string>  $records  As writeLogFile() takes them.
 * @return list<ConsoleLineDto>
 */
function consoleLines(array $records): array
{
    $consoleLines = [];
    $time = null;

    foreach (explode("\n", implode('', $records)) as $line) {
        $ownTime = preg_match('~^\s*(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})\s~', $line, $match) === 1;

        if ($ownTime) {
            $time = [$match[1], $match[2]];
        }

        // The reader skips blank lines and those above the first time of the log.
        if ($time !== null && trim($line) !== '') {
            $consoleLines[] = new ConsoleLineDto($time[0], $time[1], $line, $ownTime);
        }
    }

    return $consoleLines;
}

/**
 * The runs a collector finds in the lines, read newest first until it found every key.
 *
 * @param  list<string>  $logKeys
 * @param  list<string>  $records  As writeLogFile() takes them.
 * @return array<string, ScheduleRunDto>
 */
function collectedRuns(array $logKeys, array $records): array
{
    $collector = new ScheduleRunCollector($logKeys);

    foreach (array_reverse(consoleLines($records)) as $consoleLine) {
        $collector->add($consoleLine);

        if ($collector->foundAll()) {
            break;
        }
    }

    return $collector->runs();
}

it('reads the run of a task from the line schedule:run writes for it', function (string $line, array $runs): void {
    expect(collectedRuns(["'artisan' reports:send"], [$line]))->toEqual($runs);
})->with([
    'done' => [scheduleRunLine('2026-11-05 11:59:01', "'artisan' reports:send"), ["'artisan' reports:send" => new ScheduleRunDto('2026-11-05 11:59:01', RunResultEnum::Done, '638.44ms')]],
    'without dots' => ["  2026-11-05 11:59:01 Running ['artisan' reports:send]  769.37ms DONE\n", ["'artisan' reports:send" => new ScheduleRunDto('2026-11-05 11:59:01', RunResultEnum::Done, '769.37ms')]],
    'in hours' => [scheduleRunLine('2026-11-05 11:59:01', "'artisan' reports:send", 'FAIL', '2h 3m 4s'), ["'artisan' reports:send" => new ScheduleRunDto('2026-11-05 11:59:01', RunResultEnum::Fail, '2h 3m 4s')]],
    'in the background' => [scheduleRunLine('2026-11-05 11:59:01', "'artisan' reports:send", inBackground: true), ["'artisan' reports:send" => new ScheduleRunDto('2026-11-05 11:59:01', RunResultEnum::Done, '638.44ms')]],
    'still running' => [scheduleRunLine('2026-11-05 11:59:01', "'artisan' reports:send", null), ["'artisan' reports:send" => new ScheduleRunDto('2026-11-05 11:59:01', null, null)]],
    'another command starting alike' => [scheduleRunLine('2026-11-05 11:59:01', "'artisan' reports:send --all"), []],
    'its description' => [scheduleRunLine('2026-11-05 11:59:01', "'artisan' carts:prune")."  ⇂ php artisan reports:send\n", []],
]);

it('matches a key of digits alone and one with characters of a pattern', function (): void {
    expect(collectedRuns(['2026', 'Prune [stale] carts'], [
        scheduleRunLine('2026-11-05 11:59:01', '2026'),
        scheduleRunLine('2026-11-05 11:59:02', 'Prune [stale] carts'),
    ]))->toEqual([
        'Prune [stale] carts' => new ScheduleRunDto('2026-11-05 11:59:02', RunResultEnum::Done, '638.44ms'),
        '2026' => new ScheduleRunDto('2026-11-05 11:59:01', RunResultEnum::Done, '638.44ms'),
    ]);
});

it('keeps the newest run of a task', function (): void {
    expect(collectedRuns(["'artisan' reports:send"], [
        scheduleRunLine('2026-11-05 11:58:01', "'artisan' reports:send", 'FAIL'),
        scheduleRunLine('2026-11-05 11:59:01', "'artisan' reports:send"),
    ]))->toEqual(["'artisan' reports:send" => new ScheduleRunDto('2026-11-05 11:59:01', RunResultEnum::Done, '638.44ms')]);
});

it('reads the newest of two runs that schedule:work wrote into one line', function (): void {
    expect(collectedRuns(["'artisan' reports:send", "'artisan' carts:prune"], [
        scheduleRunLine('2026-11-05 11:58:01', "'artisan' carts:prune", null)
        .scheduleRunLine('2026-11-05 11:59:01', "'artisan' reports:send", null)
        .scheduleRunLine('2026-11-05 11:59:02', "'artisan' carts:prune", 'FAIL', '1s'),
    ]))->toEqual([
        "'artisan' carts:prune" => new ScheduleRunDto('2026-11-05 11:59:02', RunResultEnum::Fail, '1s'),
        "'artisan' reports:send" => new ScheduleRunDto('2026-11-05 11:59:01', null, null),
    ]);
});

it('pairs a run that schedule:work split with the end it wrote on a line of its own', function (): void {
    expect(collectedRuns(["'artisan' leaderboards:percentiles"], [
        scheduleRunLine('2026-11-05 11:55:09', "'artisan' leaderboards:percentiles", null)
        .scheduleRunLine('2026-11-05 11:56:00', "'artisan' releases:announce"),
        scheduleRunLine('2026-11-05 11:58:01', "'artisan' releases:announce"),
        " 2m 55s DONE\n",
        "  ⇂ Recalculate the percentile thresholds\n",
        scheduleRunLine('2026-11-05 11:59:00', "'artisan' releases:announce"),
    ]))->toEqual(["'artisan' leaderboards:percentiles" => new ScheduleRunDto('2026-11-05 11:55:09', RunResultEnum::Done, '2m 55s')]);
});

it('pairs a split run only with an end its start and run time fit', function (string $duration, bool $newerLine, bool $paired): void {
    $lines = [
        scheduleRunLine('2026-11-05 11:55:00', "'artisan' reports:send", null).scheduleRunLine('2026-11-05 11:56:00', "'artisan' carts:prune"),
        scheduleRunLine('2026-11-05 11:58:01', "'artisan' carts:prune"),
        "............ {$duration} FAIL\n",
    ];

    if ($newerLine) {
        $lines[] = scheduleRunLine('2026-11-05 11:59:00', "'artisan' carts:prune");
    }

    expect(collectedRuns(["'artisan' reports:send"], $lines))->toEqual(["'artisan' reports:send" => $paired
        ? new ScheduleRunDto('2026-11-05 11:55:00', RunResultEnum::Fail, $duration)
        : new ScheduleRunDto('2026-11-05 11:55:00', null, null)]);
})->with([
    'ending right after the line above it' => ['2m 59s', true, true],
    'ending before the line above it' => ['2m 58s', true, false],
    'ending right before the next start' => ['4m 2s', true, true],
    'ending after the next start' => ['4m 3s', true, false],
    'ending after the newest line' => ['5m', false, true],
]);

it('leaves a split run that is still going without the end of another', function (): void {
    expect(collectedRuns(["'artisan' reports:send", "'artisan' carts:prune"], [
        scheduleRunLine('2026-11-05 11:55:30', "'artisan' carts:prune", null)
        .scheduleRunLine('2026-11-05 11:56:09', "'artisan' reports:send", null)
        .scheduleRunLine('2026-11-05 11:57:00', "'artisan' horizon:snapshot"),
        scheduleRunLine('2026-11-05 11:57:01', "'artisan' horizon:snapshot"),
        " 2m DONE\n",
        scheduleRunLine('2026-11-05 11:58:00', "'artisan' horizon:snapshot"),
    ]))->toEqual([
        "'artisan' reports:send" => new ScheduleRunDto('2026-11-05 11:56:09', null, null),
        "'artisan' carts:prune" => new ScheduleRunDto('2026-11-05 11:55:30', RunResultEnum::Done, '2m'),
    ]);
});

it('gives each of two split runs its own end', function (string $olderEnd, string $newerEnd): void {
    expect(collectedRuns(["'artisan' reports:send", "'artisan' carts:prune"], [
        scheduleRunLine('2026-11-05 03:30:09', "'artisan' reports:send", null)
        .scheduleRunLine('2026-11-05 03:30:10', "'artisan' carts:prune", null)
        .scheduleRunLine('2026-11-05 03:31:00', "'artisan' horizon:snapshot"),
        scheduleRunLine('2026-11-05 03:33:04', "'artisan' horizon:snapshot"),
        $olderEnd,
        $newerEnd,
        scheduleRunLine('2026-11-05 03:34:00', "'artisan' horizon:snapshot"),
    ]))->toEqual([
        "'artisan' reports:send" => new ScheduleRunDto('2026-11-05 03:30:09', RunResultEnum::Fail, '2m 55s'),
        "'artisan' carts:prune" => new ScheduleRunDto('2026-11-05 03:30:10', RunResultEnum::Done, '2m 54s'),
    ]);
})->with([
    'the shorter one written first' => [" 2m 54s DONE\n", " 2m 55s FAIL\n"],
    'the longer one written first' => [" 2m 55s FAIL\n", " 2m 54s DONE\n"],
]);

it('gives an end that fits two split runs to the one whose start and run time add up closest to the line above it', function (string $olderStart, string $newerStart, string $duration, bool $olderPaired): void {
    expect(collectedRuns(["'artisan' leaderboards:percentiles", "'artisan' reports:send"], [
        scheduleRunLine("2026-11-05 {$olderStart}", "'artisan' leaderboards:percentiles", null)
        .scheduleRunLine("2026-11-05 {$newerStart}", "'artisan' reports:send", null)
        .scheduleRunLine('2026-11-05 11:57:30', "'artisan' horizon:snapshot"),
        scheduleRunLine('2026-11-05 11:58:00', "'artisan' horizon:snapshot"),
        " {$duration} DONE\n",
    ]))->toEqual([
        "'artisan' leaderboards:percentiles" => new ScheduleRunDto("2026-11-05 {$olderStart}", $olderPaired ? RunResultEnum::Done : null, $olderPaired ? $duration : null),
        "'artisan' reports:send" => new ScheduleRunDto("2026-11-05 {$newerStart}", $olderPaired ? null : RunResultEnum::Done, $olderPaired ? null : $duration),
    ]);
})->with([
    'the older run, while the newer one still runs' => ['11:55:09', '11:57:00', '2m 55s', true],
    'the newer run, though the older one adds up to before that line' => ['11:56:58', '11:57:01', '1m', false],
]);

it('tells once it found the newest run of every task', function (): void {
    $collector = new ScheduleRunCollector(["'artisan' reports:send", "'artisan' carts:prune"]);
    [$older, $newer] = consoleLines([
        scheduleRunLine('2026-11-05 11:58:01', "'artisan' carts:prune"),
        scheduleRunLine('2026-11-05 11:59:01', "'artisan' reports:send"),
    ]);

    $collector->add($newer);
    $foundAfterNewer = $collector->foundAll();
    $collector->add($older);

    expect([$foundAfterNewer, $collector->foundAll()])->toBe([false, true]);
});
