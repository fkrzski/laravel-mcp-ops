<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Dto\Logs\ConsoleLineDto;
use Fkrzski\LaravelMcpOps\Support\Logs\ConsoleFormat;

mutates(ConsoleFormat::class);

it('reads the time a line starts with', function (string $line): void {
    expect(new ConsoleFormat()->time($line))->toBe('2026-11-05 10:00:00')
        ->and(logFormatRecords(new ConsoleFormat, [$line]))->toEqual([[[0, strlen($line) + 1], new ConsoleLineDto('2026-11-05', '10:00:00', $line, ownTime: true)]]);
})->with([
    'indented, as Horizon writes it' => ['  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ 1s DONE'],
    'at the start of the line' => ['2026-11-05 10:00:00 Running [app:prune] .... 12ms DONE'],
]);

it('tells no time of a line that does not start with a time', function (string $line): void {
    expect(new ConsoleFormat()->time($line))->toBeNull();
})->with([
    'a message' => ['   INFO  Horizon started successfully.'],
    'an error of PHP' => ['PHP Fatal error:  Allowed memory size of 134217728 bytes exhausted'],
    'a time later in the line' => ['Retrying App\\Jobs\\SendMailJob at 2026-11-05 10:00:00 now'],
    'a time with nothing after it' => ['2026-11-05 10:00:00'],
]);

it('gives a line without a time the time of the line above it, and skips empty lines', function (): void {
    $older = '  2026-11-05 09:59:00 App\\Jobs\\UpdateProfileJob ........ 1s DONE';
    $running = '  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ RUNNING';
    $fatal = 'PHP Fatal error:  Allowed memory size of 134217728 bytes exhausted';
    $runningStart = strlen($older) + 1;
    $fatalStart = $runningStart + strlen($running) + 1;

    expect(logFormatRecords(new ConsoleFormat, [$older, $running, $fatal, '   ']))->toEqual([
        [[$fatalStart, $fatalStart + strlen($fatal) + 1], new ConsoleLineDto('2026-11-05', '10:00:00', $fatal, ownTime: false)],
        [[$runningStart, $fatalStart], new ConsoleLineDto('2026-11-05', '10:00:00', $running, ownTime: true)],
        [[0, $runningStart], new ConsoleLineDto('2026-11-05', '09:59:00', $older, ownTime: true)],
    ]);
});

it('skips the lines above the first time', function (): void {
    $line = '  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ 1s DONE';

    expect(logFormatRecords(new ConsoleFormat, ['   INFO  Horizon started successfully.', $line]))
        ->toEqual([[[39, 40 + strlen($line)], new ConsoleLineDto('2026-11-05', '10:00:00', $line, ownTime: true)]]);
});
