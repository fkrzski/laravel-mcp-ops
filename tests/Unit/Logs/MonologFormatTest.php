<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Dto\Logs\MonologRecordDto;
use Fkrzski\LaravelMcpOps\Support\Logs\MonologFormat;
use Monolog\Level;

mutates(MonologFormat::class);

it('reads the day, time and level of the record a header starts', function (string $line, string $day, string $time, Level $level): void {
    expect(new MonologFormat()->time($line))->toBe($day.' '.$time)
        ->and(logFormatRecords(new MonologFormat, [$line]))->toEqual([[[0, strlen($line) + 1], new MonologRecordDto($day, $time, $level, [$line])]]);
})->with([
    'a time after a space' => ['[2026-11-05 10:00:00] production.ERROR: Mail timed out', '2026-11-05', '10:00:00', Level::Error],
    'an ISO time with microseconds and an offset' => ['[2026-11-05T00:30:00.000000+01:00] local.WARNING: Slow query', '2026-11-05', '00:30:00', Level::Warning],
]);

it('starts no record with any other line', function (string $line): void {
    expect(new MonologFormat()->time($line))->toBeNull()
        ->and(logFormatRecords(new MonologFormat, [$line]))->toBeEmpty();
})->with([
    'a stack frame' => ['#0 /app/app/Jobs/FooJob.php(12): App\\Jobs\\FooJob->handle()'],
    'the stack trace marker' => ['[stacktrace]'],
    'a cause' => ['[previous exception] [object] (PDOException(code: 0): Column not found at /app/Foo.php:3)'],
    'a level monolog does not have' => ['[2026-11-05 10:00:00] production.TRACE: Mail timed out'],
    'a console line' => ['  2026-11-05 10:00:00 Running [app:prune] .... 12ms DONE'],
]);

it('gives a record the lines below its header, newest record first', function (): void {
    $old = '[2026-11-05 10:00:00] production.ERROR: Mail timed out';
    $new = ['[2026-11-05 10:00:01] production.ERROR: Queue worker crashed {"exception":"[object] (RuntimeException(code: 0): Queue worker crashed at /app/app/Jobs/SendMailJob.php:20)', '[stacktrace]', '#0 {main}', '"} '];

    expect(logFormatRecords(new MonologFormat, [$old, ...$new]))->toEqual([
        [[strlen($old) + 1, strlen($old.implode("\n", $new)) + 2], new MonologRecordDto('2026-11-05', '10:00:01', Level::Error, $new)],
        [[0, strlen($old) + 1], new MonologRecordDto('2026-11-05', '10:00:00', Level::Error, [$old])],
    ]);
});

it('leaves the lines above the first header out of every record', function (): void {
    $header = '[2026-11-05 10:00:00] production.ERROR: Mail timed out';

    expect(logFormatRecords(new MonologFormat, ['a line above the first record', $header]))
        ->toEqual([[[30, 31 + strlen($header)], new MonologRecordDto('2026-11-05', '10:00:00', Level::Error, [$header])]]);
});
