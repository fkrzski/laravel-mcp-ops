<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Dto\Logs\ConsoleLineDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\HandledRequestDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\LogReadDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologRecordDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogRotationEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\ReadStepEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogCursorException;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\UnreadableLogException;
use Fkrzski\LaravelMcpOps\Services\Logs\LogReaderService;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogCursor;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;
use Illuminate\Support\Facades\File;
use Monolog\Level;
use Tests\Fixtures\PassThroughStream;

mutates(LogReaderService::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00:00'));
    $this->logDirectory = logDirectory();
    $this->laravel = new LogSource('laravel', LogFormatEnum::Monolog, $this->logDirectory.'/laravel.log', LogRotationEnum::Daily);
    $this->horizon = new LogSource('horizon', LogFormatEnum::Console, $this->logDirectory.'/horizon.log', backups: 5);
    $this->server = new LogSource('server', LogFormatEnum::Caddy, $this->logDirectory.'/server.log', backups: 1);
});

afterEach(function (): void {
    File::deleteDirectory($this->logDirectory);
});

/**
 * The records a read hands over and what the read tells: onRecord stops before the stopBefore-th record or after the stopAfter-th, and goes on otherwise.
 *
 * @return array{list<MonologRecordDto|ConsoleLineDto|HandledRequestDto>, LogReadDto}
 */
function readLogRecords(
    LogSource $source,
    string $from = '2026-11-05',
    ?string $until = null,
    ?LogCursor $cursor = null,
    ?LogLimits $limits = null,
    ?int $stopBefore = null,
    ?int $stopAfter = null,
    bool $wholeLog = false,
): array {
    $records = [];

    $limits ??= logLimits();
    $read = new LogReaderService($limits)->read($source, $wholeLog ? null : LogPeriod::fromInput($from, $until ?? $from), $cursor, function (MonologRecordDto|ConsoleLineDto|HandledRequestDto $record) use (&$records, $stopBefore, $stopAfter): ReadStepEnum {
        if (count($records) + 1 === $stopBefore) {
            return ReadStepEnum::StopBefore;
        }

        $records[] = $record;

        return count($records) === $stopAfter ? ReadStepEnum::StopAfter : ReadStepEnum::Continue;
    });

    return [$records, $read];
}

/**
 * Every read of the day, each going on from the cursor of the one before, until a read gets to the start of the day.
 *
 * @return list<array{list<MonologRecordDto|ConsoleLineDto|HandledRequestDto>, LogReadDto}>
 */
function readLogRecordsToTheEnd(LogSource $source, LogLimits $limits): array
{
    $reads = [readLogRecords($source, limits: $limits)];

    while (end($reads)[1]->next instanceof LogCursor && count($reads) < 50) {
        $reads[] = readLogRecords($source, cursor: end($reads)[1]->next, limits: $limits);
    }

    return $reads;
}

/**
 * @param  list<MonologRecordDto|ConsoleLineDto|HandledRequestDto>  $records
 * @return list<string>
 */
function logRecordTimes(array $records): array
{
    return array_map(static fn (MonologRecordDto|ConsoleLineDto|HandledRequestDto $record): string => $record->day.' '.$record->time, $records);
}

/**
 * A file with one record of the format at each time, gzipped when its name says so.
 *
 * @param  list<string>  $times  Oldest first, as they are appended.
 */
function writeLogLines(string $directory, string $file, LogFormatEnum $format, array $times): void
{
    $lines = array_map(static fn (string $time): string => match ($format) {
        LogFormatEnum::Monolog => monologLogRecord($time, 'ERROR', 'Mail timed out'),
        LogFormatEnum::Console => "  {$time} App\\Jobs\\SendMailJob ........ 1s DONE\n",
        LogFormatEnum::Caddy => caddyLogLine($time),
        LogFormatEnum::Combined => combinedLogLine($time),
    }, $times);

    str_ends_with($file, '.gz') ? writeGzippedLogFile($directory, $file, $lines) : writeLogFile($directory, $file, $lines);
}

it('hands over the records of the period newest first, past a day without a file', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-02.log', [monologLogRecord('2026-11-02 10:00:00', 'ERROR', 'Mail timed out')]);
    $older = monologLogRecord('2026-11-03 09:00:00', 'ERROR', 'Mail to jane@example.com bounced');
    $old = monologLogRecord('2026-11-05 10:00:00', 'WARNING', 'Slow query');
    $new = monologLogRecord('2026-11-05 11:00:00', 'ERROR', 'Mail timed out');
    writeLogFile($this->logDirectory, 'laravel-2026-11-03.log', [$older]);
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [$old, $new]);

    expect(readLogRecords($this->laravel, from: '2026-11-03', until: '2026-11-05'))->toEqual([
        [
            new MonologRecordDto('2026-11-05', '11:00:00', Level::Error, [rtrim($new, "\n")]),
            new MonologRecordDto('2026-11-05', '10:00:00', Level::Warning, [rtrim($old, "\n")]),
            new MonologRecordDto('2026-11-03', '09:00:00', Level::Error, [rtrim($older, "\n")]),
        ],
        new LogReadDto('laravel', '2026-11-03', '2026-11-05', oldestDay: '2026-11-02', incomplete: false, readBackTo: null, next: null),
    ]);
});

it('starts the next page with the record onRecord stopped before, or right after the one it stopped after', function (?int $stopBefore, ?int $stopAfter): void {
    $old = monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out');
    $stopped = monologLogRecord('2026-11-05 10:00:01', 'ERROR', 'Queue worker crashed', ['/app/app/Jobs/SendMailJob.php(20): App\\Mail\\Mailer->send()']);
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [$old, $stopped, monologLogRecord('2026-11-05 10:00:02', 'ERROR', 'Mail timed out')]);

    [$first, $read] = readLogRecords($this->laravel, stopBefore: $stopBefore, stopAfter: $stopAfter);

    expect(logRecordTimes($first))->toBe(['2026-11-05 10:00:02'])
        ->and($read)->toHaveProperties(['incomplete' => false, 'readBackTo' => null])
        ->and(readLogRecords($this->laravel, cursor: $read->next)[0])->toEqual([
            new MonologRecordDto('2026-11-05', '10:00:01', Level::Error, explode("\n", rtrim($stopped, "\n"))),
            new MonologRecordDto('2026-11-05', '10:00:00', Level::Error, [rtrim($old, "\n")]),
        ]);
})->with([
    'stopped before the second record' => ['stopBefore' => 2, 'stopAfter' => null],
    'stopped after the first record' => ['stopBefore' => null, 'stopAfter' => 1],
]);

it('stops once it has read scan_bytes, tells how far back it got and reads on from there without repeating or skipping a record', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', array_map(
        static fn (int $second): string => monologLogRecord(sprintf('2026-11-05 10:00:%02d', $second), 'ERROR', 'Mail timed out'),
        range(0, 3),
    ));

    $reads = readLogRecordsToTheEnd($this->laravel, logLimits(scanBytes: 1));

    expect(array_map(static fn (array $read): array => logRecordTimes($read[0]), $reads))->toBe([['2026-11-05 10:00:03'], ['2026-11-05 10:00:02'], ['2026-11-05 10:00:01'], ['2026-11-05 10:00:00'], []])
        ->and(array_map(static fn (array $read): array => [$read[1]->incomplete, $read[1]->readBackTo], $reads))->toBe([
            [true, '2026-11-05 10:00:03'],
            [true, '2026-11-05 10:00:02'],
            [true, '2026-11-05 10:00:01'],
            [true, '2026-11-05 10:00:00'],
            [false, null],
        ]);
});

it('tells no time it read back to when onRecord stopped the read at the record scan_bytes ran out at', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out'),
        monologLogRecord('2026-11-05 10:00:01', 'ERROR', 'Mail timed out'),
    ]);

    [$records, $read] = readLogRecords($this->laravel, limits: logLimits(scanBytes: 1), stopAfter: 1);

    expect(logRecordTimes($records))->toBe(['2026-11-05 10:00:01'])
        ->and($read)->toHaveProperties(['incomplete' => false, 'readBackTo' => null])
        ->and(logRecordTimes(readLogRecords($this->laravel, cursor: $read->next)[0]))->toBe(['2026-11-05 10:00:00']);
});

it('stops at the record that brings the read to scan_bytes exactly', function (): void {
    $new = monologLogRecord('2026-11-05 10:00:01', 'ERROR', 'Mail timed out');
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out'), $new]);

    [$records, $read] = readLogRecords($this->laravel, limits: logLimits(scanBytes: strlen($new)));

    expect(logRecordTimes($records))->toBe(['2026-11-05 10:00:01'])
        ->and($read)->toHaveProperties(['incomplete' => true, 'readBackTo' => '2026-11-05 10:00:01']);
});

it('reads nothing of a file that starts after the period', function (): void {
    writeLogFile($this->logDirectory, 'horizon.log', [
        "  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n",
        "  2026-11-05 10:00:01 App\\Jobs\\SendMailJob ........ 1s DONE\n",
    ]);

    expect(readLogRecords($this->horizon, from: '2026-11-04', limits: logLimits(scanBytes: 1)))->toEqual([
        [],
        new LogReadDto('horizon', '2026-11-04', '2026-11-04', oldestDay: '2026-11-05', incomplete: false, readBackTo: null, next: null),
    ]);
});

it('ends the period at a line, not at a later time the line quotes', function (): void {
    // The spaces before the quoted time make most offsets of the line, as the bisection tries them, start at that time.
    $quoting = '  2026-11-04 10:00:00 App\\Jobs\\SendReportJob of'.str_repeat(' ', 2_000)."2026-11-06 10:00:00 ........ 1s DONE\n";
    $last = "  2026-11-04 10:00:01 App\\Jobs\\SendMailJob ........ 1s DONE\n";
    writeLogFile($this->logDirectory, 'horizon.log', [$quoting, $last]);

    expect(readLogRecords($this->horizon, from: '2026-11-04')[0])->toEqual([
        new ConsoleLineDto('2026-11-04', '10:00:01', rtrim($last, "\n"), ownTime: true),
        new ConsoleLineDto('2026-11-04', '10:00:00', rtrim($quoting, "\n"), ownTime: true),
    ]);
});

it('reads back from five minutes past the end of the period, so the records after that cost no scan_bytes', function (): void {
    $old = "  2026-11-04 23:59:00 App\\Jobs\\SendMailJob ........ 1s DONE\n";
    writeLogFile($this->logDirectory, 'horizon.log', [
        $old,
        "  2026-11-05 00:05:00 App\\Jobs\\SendMailJob ........ 1s DONE\n",
        "  2026-11-05 00:06:00 App\\Jobs\\SendMailJob ........ 1s DONE\n",
    ]);

    expect(readLogRecords($this->horizon, from: '2026-11-04', limits: logLimits(scanBytes: strlen($old) + 1)))->toEqual([
        [new ConsoleLineDto('2026-11-04', '23:59:00', rtrim($old, "\n"), ownTime: true)],
        new LogReadDto('horizon', '2026-11-04', '2026-11-04', oldestDay: '2026-11-04', incomplete: false, readBackTo: null, next: null),
    ]);
});

it('reads the records up to five minutes out of order at both ends of the period', function (LogFormatEnum $format): void {
    writeLogLines($this->logDirectory, 'worker.log', $format, [
        '2026-11-04 23:50:00',
        '2026-11-05 00:00:00',
        '2026-11-04 23:55:00',
        '2026-11-05 12:00:00',
        '2026-11-06 00:04:59',
        '2026-11-05 23:59:59',
        '2026-11-06 00:05:00',
    ]);

    expect(logRecordTimes(readLogRecords(new LogSource('worker', $format, $this->logDirectory.'/worker.log'))[0]))
        ->toBe(['2026-11-05 23:59:59', '2026-11-05 12:00:00', '2026-11-05 00:00:00']);
})->with(LogFormatEnum::cases());

it('reads the records up to five minutes out of order at both ends of a period that has a time', function (LogFormatEnum $format): void {
    writeLogLines($this->logDirectory, 'worker.log', $format, [
        '2026-11-05 13:54:59',
        '2026-11-05 14:00:00',
        '2026-11-05 13:55:00',
        '2026-11-05 15:00:00',
        '2026-11-05 16:35:59',
        '2026-11-05 16:30:59',
        '2026-11-05 16:36:00',
    ]);

    [$records, $read] = readLogRecords(new LogSource('worker', $format, $this->logDirectory.'/worker.log'), from: '2026-11-05 14:00', until: '2026-11-05 16:30');

    expect(logRecordTimes($records))->toBe(['2026-11-05 16:30:59', '2026-11-05 15:00:00', '2026-11-05 14:00:00'])
        ->and($read)->toEqual(new LogReadDto('worker', '2026-11-05 14:00:00', '2026-11-05 16:30:59', oldestDay: '2026-11-05', incomplete: false, readBackTo: null, next: null));
})->with(LogFormatEnum::cases());

it('reads a period across midnight from the files of each rotation', function (?LogRotationEnum $rotation, int $backups, string $older, string $newer): void {
    $source = new LogSource('server', LogFormatEnum::Caddy, $this->logDirectory.'/server.log', $rotation, $backups);
    writeLogLines($this->logDirectory, $older, LogFormatEnum::Caddy, ['2026-11-04 23:29:59', '2026-11-04 23:30:00', '2026-11-04 23:59:59']);
    writeLogLines($this->logDirectory, $newer, LogFormatEnum::Caddy, ['2026-11-05 00:00:00', '2026-11-05 00:30:00', '2026-11-05 00:30:01']);

    expect(logRecordTimes(readLogRecords($source, from: '2026-11-04 23:30', until: '2026-11-05 00:30:00')[0]))
        ->toBe(['2026-11-05 00:30:00', '2026-11-05 00:00:00', '2026-11-04 23:59:59', '2026-11-04 23:30:00']);
})->with([
    'backups' => [null, 1, 'server.log.1', 'server.log'],
    'gzipped backups' => [null, 1, 'server.log.1.gz', 'server.log'],
    'daily files' => [LogRotationEnum::Daily, 0, 'server-2026-11-04.log.gz', 'server-2026-11-05.log'],
    'rolls of Caddy' => [LogRotationEnum::Caddy, 0, 'server-2026-11-05T00-00-00.000-size.log.gz', 'server.log'],
]);

it('reads a day larger than scan_bytes to its start, each read going on from the time the one before got back to', function (): void {
    $times = array_map(static fn (int $minute): string => sprintf('2026-11-05 %02d:%02d:00', intdiv($minute, 60), $minute % 60), range(0, 120, 2));
    writeLogLines($this->logDirectory, 'horizon.log', LogFormatEnum::Console, $times);
    $limits = logLimits(scanBytes: 1_000);
    $until = '2026-11-05';
    $read = [];

    do {
        [$records, $part] = readLogRecords($this->horizon, until: $until, limits: $limits);
        $read = [...$read, ...logRecordTimes($records)];
        $until = $part->readBackTo;
    } while ($until !== null && count($read) < 200);

    expect(array_values(array_unique($read)))->toBe(array_reverse($times))
        ->and($until)->toBeNull();
});

it('spends half of scan_bytes at most on the minutes past the end of the period', function (): void {
    $lines = array_map(static fn (string $time): string => "  {$time} App\\Jobs\\SendMailJob ........ 1s DONE\n", [
        '2026-11-04 23:59:56', '2026-11-04 23:59:57', '2026-11-04 23:59:58', '2026-11-04 23:59:59',
        '2026-11-05 00:00:00', '2026-11-05 00:00:01', '2026-11-05 00:00:02', '2026-11-05 00:00:03', '2026-11-05 00:00:04',
    ]);
    writeLogFile($this->logDirectory, 'horizon.log', $lines);

    [$records, $read] = readLogRecords($this->horizon, from: '2026-11-04', limits: logLimits(scanBytes: 6 * strlen($lines[0])));

    expect(logRecordTimes($records))->toBe(['2026-11-04 23:59:59', '2026-11-04 23:59:58', '2026-11-04 23:59:57'])
        ->and($read->readBackTo)->toBe('2026-11-04 23:59:57');
});

it('tells no time before the period when scan_bytes runs out in the minutes before it', function (): void {
    $lines = ["  2026-11-04 23:57:00 App\\Jobs\\SendMailJob ........ 1s DONE\n", "  2026-11-04 23:58:00 App\\Jobs\\SendMailJob ........ 1s DONE\n", "  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n"];
    writeLogFile($this->logDirectory, 'horizon.log', $lines);

    [$records, $read] = readLogRecords($this->horizon, limits: logLimits(scanBytes: 2 * strlen($lines[0])));

    expect(logRecordTimes($records))->toBe(['2026-11-05 10:00:00'])
        ->and($read)->toHaveProperties(['incomplete' => true, 'readBackTo' => '2026-11-05 00:00:00'])
        ->and(readLogRecords($this->horizon, cursor: $read->next))->toEqual([[], new LogReadDto('horizon', '2026-11-05', '2026-11-05', oldestDay: '2026-11-04', incomplete: false, readBackTo: null, next: null)]);
});

it('counts the lines that tell no day towards scan_bytes with the record above them', function (): void {
    $old = caddyLogLine('2026-11-05 10:00:00');
    $new = caddyLogLine('2026-11-05 11:00:00');
    writeLogFile($this->logDirectory, 'server.log', [$old, '{"level":"info","logger":"http.log.server","msg":"server running","name":"'.str_repeat('x', 500).'"}'."\n", $new]);

    [$records, $read] = readLogRecords($this->server, limits: logLimits(scanBytes: strlen($old.$new) + 1));

    expect(logRecordTimes($records))->toBe(['2026-11-05 11:00:00', '2026-11-05 10:00:00'])
        ->and($read->readBackTo)->toBe('2026-11-05 10:00:00');
});

it('gives a console line without a timestamp the time of the line above it', function (): void {
    $older = "  2026-11-05 09:59:00 App\\Jobs\\UpdateProfileJob ........ 1s DONE\n";
    $running = "  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ RUNNING\n";
    $fatal = "PHP Fatal error:  Allowed memory size of 134217728 bytes exhausted\n";
    writeLogFile($this->logDirectory, 'horizon.log', ["   INFO  Horizon started successfully.\n", $older, $running, $fatal, "   \n"]);

    expect(readLogRecords($this->horizon)[0])->toEqual([
        new ConsoleLineDto('2026-11-05', '10:00:00', rtrim($fatal, "\n"), ownTime: false),
        new ConsoleLineDto('2026-11-05', '10:00:00', rtrim($running, "\n"), ownTime: true),
        new ConsoleLineDto('2026-11-05', '09:59:00', rtrim($older, "\n"), ownTime: true),
    ]);
});

it('reads the files of a source with backups newest first, keeping the days of the period', function (string $day, array $times): void {
    writeLogFile($this->logDirectory, 'horizon.log.1', [
        "   INFO  Horizon started successfully.\n",
        "  2026-11-04 23:59:00 App\\Jobs\\UpdateProfileJob ........ RUNNING\n",
        "  2026-11-04 23:59:01 App\\Jobs\\UpdateProfileJob ........ 1s DONE\n",
    ]);
    writeLogFile($this->logDirectory, 'horizon.log', [
        "  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ RUNNING\n",
        "  2026-11-05 10:00:01 App\\Jobs\\SendMailJob ........ 1s FAIL\n",
    ]);

    expect(logRecordTimes(readLogRecords($this->horizon, from: $day)[0]))->toBe($times);
})->with([
    'today, in the current file' => ['2026-11-05', ['2026-11-05 10:00:01', '2026-11-05 10:00:00']],
    'yesterday, in the rotated file' => ['2026-11-04', ['2026-11-04 23:59:01', '2026-11-04 23:59:00']],
]);

it('finds the end of the period in every file', function (): void {
    $other = '{"level":"info","ts":1793872800.5,"logger":"http.log.server","msg":"server running","name":"srv0"}'."\n";
    writeLogFile($this->logDirectory, 'server.log.1', [
        caddyLogLine('2026-11-04 23:00:00'),
        caddyLogLine('2026-11-05 10:00:00', uri: '/users/42'),
        $other,
        caddyLogLine('2026-11-05 11:00:00', status: 500),
        $other,
        caddyLogLine('2026-11-06 00:00:01'),
        caddyLogLine('2026-11-06 08:00:00'),
    ]);
    writeLogFile($this->logDirectory, 'server.log', [caddyLogLine('2026-11-06 09:00:00'), $other, caddyLogLine('2026-11-06 10:00:00')]);

    expect(readLogRecords($this->server)[0])->toEqual([
        new HandledRequestDto('2026-11-05', '11:00:00', 'GET', '/', 500, 0.012_34, 5_120),
        new HandledRequestDto('2026-11-05', '10:00:00', 'GET', '/users/42', 200, 0.012_34, 5_120),
    ]);
});

it('keeps the stack trace of the last record of the period whole', function (): void {
    $worker = new LogSource('worker', LogFormatEnum::Monolog, $this->logDirectory.'/worker.log');
    $frames = array_fill(0, 40, '/app/app/Jobs/SendMailJob.php(20): App\\Mail\\Mailer->send()');
    $old = monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out', $frames);
    writeLogFile($this->logDirectory, 'worker.log', [$old, monologLogRecord('2026-11-06 09:00:00', 'ERROR', 'Mail timed out', $frames)]);

    expect(readLogRecords($worker)[0])->toEqual([new MonologRecordDto('2026-11-05', '10:00:00', Level::Error, explode("\n", rtrim($old, "\n")))]);
});

it('reads a line longer than one read of the file whole', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out'),
        monologLogRecord('2026-11-05 10:00:01', 'ERROR', str_repeat('x', LogReaderService::READ_BYTES * 2)),
        monologLogRecord('2026-11-05 10:00:02', 'ERROR', 'Mail timed out'),
    ]);

    $records = readLogRecords($this->laravel)[0];

    expect(logRecordTimes($records))->toBe(['2026-11-05 10:00:02', '2026-11-05 10:00:01', '2026-11-05 10:00:00'])
        ->and($records[1])->toEqual(new MonologRecordDto('2026-11-05', '10:00:01', Level::Error, [rtrim(monologLogRecord('2026-11-05 10:00:01', 'ERROR', str_repeat('x', LogReaderService::READ_BYTES * 2)), "\n")]));
});

it('reads a record that the boundary between two reads of the file cuts through', function (): void {
    $first = monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out');
    $cut = monologLogRecord('2026-11-05 10:00:01', 'ERROR', 'Mail timed out '.str_repeat('y', 1_000));
    // The filler after it is half a record short of one read, so the first read back from the end stops halfway through $cut.
    $fillerBytes = LogReaderService::READ_BYTES - intdiv(strlen($cut), 2);
    $filler = monologLogRecord('2026-11-05 10:00:02', 'DEBUG', str_repeat('z', $fillerBytes - strlen(monologLogRecord('2026-11-05 10:00:02', 'DEBUG', ''))));
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [$first, $cut, $filler]);

    expect(array_slice(readLogRecords($this->laravel)[0], 1))->toEqual([
        new MonologRecordDto('2026-11-05', '10:00:01', Level::Error, [rtrim($cut, "\n")]),
        new MonologRecordDto('2026-11-05', '10:00:00', Level::Error, [rtrim($first, "\n")]),
    ]);
});

it('reads the first byte of a file one byte longer than a read of it', function (): void {
    $old = monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out');
    $fillerBytes = LogReaderService::READ_BYTES + 1 - strlen($old) - strlen(monologLogRecord('2026-11-05 10:00:01', 'ERROR', ''));
    $new = monologLogRecord('2026-11-05 10:00:01', 'ERROR', str_repeat('x', $fillerBytes));
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [$old, $new]);

    expect(readLogRecords($this->laravel)[0])->toEqual([
        new MonologRecordDto('2026-11-05', '10:00:01', Level::Error, [rtrim($new, "\n")]),
        new MonologRecordDto('2026-11-05', '10:00:00', Level::Error, [rtrim($old, "\n")]),
    ]);
});

it('keeps the empty lines of a record and of the start of the file', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        "\n",
        "[2026-11-05 10:00:00] production.ERROR: Mail timed out\n\nRetrying in 5s \n",
        monologLogRecord('2026-11-05 10:00:01', 'ERROR', 'Mail timed out'),
    ]);

    expect(readLogRecords($this->laravel)[0][1])
        ->toEqual(new MonologRecordDto('2026-11-05', '10:00:00', Level::Error, ['[2026-11-05 10:00:00] production.ERROR: Mail timed out', '', 'Retrying in 5s ']));
});

it('points the cursor at the byte the next page starts before', function (?int $stopBefore, ?int $stopAfter, int $records): void {
    $lines = array_map(static fn (int $second): string => sprintf("  2026-11-05 10:00:%02d App\\Jobs\\SendMailJob ........ 1s DONE\n", $second), [0, 1, 2]);
    writeLogFile($this->logDirectory, 'horizon.log', $lines);

    expect(readLogRecords($this->horizon, stopBefore: $stopBefore, stopAfter: $stopAfter)[1]->next)
        ->toEqual(new LogCursor((int) fileinode($this->logDirectory.'/horizon.log'), strlen(implode('', array_slice($lines, 0, $records)))));
})->with([
    'stopped before the second record, after its end' => ['stopBefore' => 2, 'stopAfter' => null, 'records' => 2],
    'stopped after the second record, at its start' => ['stopBefore' => null, 'stopAfter' => 2, 'records' => 1],
    'stopped after the oldest record, at the start of the file' => ['stopBefore' => null, 'stopAfter' => 3, 'records' => 0],
]);

it('reads a file served by a stream wrapper, which hands over 8 KB a read, as it reads the plain file', function (): void {
    $times = array_map(static fn (int $index): string => sprintf('2026-11-05 10:%02d:%02d', intdiv($index, 60), $index % 60), range(0, 399));
    writeLogFile($this->logDirectory, 'worker.log', array_map(
        static fn (int $index, string $time): string => monologLogRecord($time, 'ERROR', 'Mail timed out '.str_repeat('x', 3_000 + $index * 7)),
        array_keys($times),
        $times,
    ));
    $plain = new LogSource('worker', LogFormatEnum::Monolog, $this->logDirectory.'/worker.log');
    $wrapped = new LogSource('worker', LogFormatEnum::Monolog, PassThroughStream::path($this->logDirectory.'/worker.log'));
    $limits = logLimits(scanBytes: 500_000);

    $reads = readLogRecordsToTheEnd($wrapped, $limits);

    expect($reads)->toEqual(readLogRecordsToTheEnd($plain, $limits))
        ->and(logRecordTimes(array_merge(...array_column($reads, 0))))->toBe(array_reverse($times));
});

it('reads the newest record before its line is ended', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out'),
        '[2026-11-05 10:00:01] production.ERROR: Mail timed',
    ]);

    expect(readLogRecords($this->laravel)[0])->toEqual([
        new MonologRecordDto('2026-11-05', '10:00:01', Level::Error, ['[2026-11-05 10:00:01] production.ERROR: Mail timed']),
        new MonologRecordDto('2026-11-05', '10:00:00', Level::Error, ['[2026-11-05 10:00:00] production.ERROR: Mail timed out ']),
    ]);
});

it('reads the handled requests of an access log newest first, without their addresses, headers or query strings', function (): void {
    $other = '{"level":"info","ts":1793872800.5,"logger":"http.log.server","msg":"server running","name":"srv0"}'."\n";
    writeLogFile($this->logDirectory, 'server.log.1', ["   INFO  Server running on [http://0.0.0.0:8010].\n", caddyLogLine('2026-11-04 23:59:59', uri: '/users/42')]);
    writeLogFile($this->logDirectory, 'server.log', [
        caddyLogLine('2026-11-05 10:00:00', 'post', '/users?page=2&token=SECRET123', 201, 0.25),
        $other,
        caddyLogLine('2026-11-05 11:00:00', uri: '/?', status: 500, duration: 2),
    ]);

    expect(readLogRecords($this->server, from: '2026-11-04', until: '2026-11-05')[0])->toEqual([
        new HandledRequestDto('2026-11-05', '11:00:00', 'GET', '/', 500, 2.0, 5_120),
        new HandledRequestDto('2026-11-05', '10:00:00', 'POST', '/users', 201, 0.25, 5_120),
        new HandledRequestDto('2026-11-04', '23:59:59', 'GET', '/users/42', 200, 0.012_34, 5_120),
    ]);
});

it('skips the lines of the server that are no handled request', function (string $line): void {
    writeLogFile($this->logDirectory, 'server.log', [$line]);

    expect(readLogRecords($this->server)[0])->toBeEmpty();
})->with([
    'text' => "   INFO  Server running on [http://0.0.0.0:8010].\n",
    'a JSON string' => '"handled request"'."\n",
    'a JSON list' => '["handled request"]'."\n",
    'another message' => caddyLogLine('2026-11-05 10:00:00', changes: ['msg' => 'request handled']),
    'another logger' => caddyLogLine('2026-11-05 10:00:00', changes: ['logger' => 'http.handlers.reverse_proxy']),
    'a logger named alike' => caddyLogLine('2026-11-05 10:00:00', changes: ['logger' => 'http.log.accessible']),
    'a logger in front of it' => caddyLogLine('2026-11-05 10:00:00', changes: ['logger' => 'my.http.log.access']),
    'no logger' => caddyLogLine('2026-11-05 10:00:00', changes: ['logger' => null]),
    'a time in another format' => caddyLogLine('2026-11-05 10:00:00', changes: ['ts' => '2026-11-05T10:00:00Z']),
    'no time' => caddyLogLine('2026-11-05 10:00:00', changes: ['ts' => null]),
    'no method' => caddyLogLine('2026-11-05 10:00:00', changes: ['request.method' => null]),
    'no URI' => caddyLogLine('2026-11-05 10:00:00', changes: ['request.uri' => null]),
    'a status as text' => caddyLogLine('2026-11-05 10:00:00', changes: ['status' => '200']),
    'a duration as text' => caddyLogLine('2026-11-05 10:00:00', changes: ['duration' => '12.34ms']),
    'no duration' => caddyLogLine('2026-11-05 10:00:00', changes: ['duration' => null]),
]);

it('reads the logger of the access log, a time in whole seconds and a duration and size of none', function (): void {
    writeLogFile($this->logDirectory, 'server.log', [caddyLogLine('2026-11-05 10:00:00', duration: 0, changes: ['logger' => 'http.log.access', 'ts' => 1_793_872_800, 'size' => 0])]);

    expect(readLogRecords($this->server)[0])->toEqual([new HandledRequestDto('2026-11-05', '10:00:00', 'GET', '/', 200, 0.0, 0)]);
});

it('reads a duration written as a number in text', function (): void {
    writeLogFile($this->logDirectory, 'server.log', [caddyLogLine('2026-11-05 10:00:00', changes: ['duration' => '0.25'])]);

    expect(readLogRecords($this->server)[0])->toEqual([new HandledRequestDto('2026-11-05', '10:00:00', 'GET', '/', 200, 0.25, 5_120)]);
});

it('reads a request the log gives no whole number of bytes for without a size', function (?string $size): void {
    writeLogFile($this->logDirectory, 'server.log', [caddyLogLine('2026-11-05 10:00:00', changes: ['size' => $size])]);

    expect(readLogRecords($this->server)[0])->toEqual([new HandledRequestDto('2026-11-05', '10:00:00', 'GET', '/', 200, 0.012_34, null)]);
})->with([
    'no size' => [null],
    'a size as text' => ['5 KB'],
]);

it('refuses a cursor whose file is not one of the source and the period', function (string $file): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-03.log', [monologLogRecord('2026-11-03 10:00:00', 'ERROR', 'Mail timed out')]);
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out')]);
    writeLogFile($this->logDirectory, 'horizon.log', ['  2026-11-05 10:00:00 App\\Jobs\\SendMailJob RUNNING']);
    $inode = (int) fileinode($this->logDirectory.'/'.$file);

    readLogRecords($this->laravel, cursor: new LogCursor($inode, 0));
})->throws(InvalidLogCursorException::class, 'The cursor points at a file outside this source and these days, or one rotated away since. Start again without it.')->with([
    'a file of another source' => 'horizon.log',
    'a day outside the period' => 'laravel-2026-11-03.log',
]);

it('reads on after a rotation that renamed the file of the cursor, without repeating or skipping a line', function (): void {
    $line = static fn (int $second): string => sprintf("  2026-11-05 10:00:%02d App\\Jobs\\SendMailJob ........ 1s DONE\n", $second);
    writeLogFile($this->logDirectory, 'horizon.log', array_map($line, [0, 1, 2, 3]));

    [$first, $read] = readLogRecords($this->horizon, stopAfter: 2);
    rename($this->logDirectory.'/horizon.log', $this->logDirectory.'/horizon.log.1');
    writeLogFile($this->logDirectory, 'horizon.log', [$line(4)]);

    expect(logRecordTimes([...$first, ...readLogRecords($this->horizon, cursor: $read->next)[0]]))
        ->toBe(['2026-11-05 10:00:03', '2026-11-05 10:00:02', '2026-11-05 10:00:01', '2026-11-05 10:00:00']);
});

it('refuses a cursor whose file a rotation has since removed', function (): void {
    $source = new LogSource('horizon', LogFormatEnum::Console, $this->logDirectory.'/horizon.log', backups: 1);
    writeLogFile($this->logDirectory, 'horizon.log', ["  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n", "  2026-11-05 10:00:01 App\\Jobs\\SendMailJob ........ 1s DONE\n"]);
    $read = readLogRecords($source, stopAfter: 1)[1];

    rename($this->logDirectory.'/horizon.log', $this->logDirectory.'/horizon.log.1');
    writeLogFile($this->logDirectory, 'horizon.log', ["  2026-11-05 11:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n"]);
    // The next file is written before the second rotation drops the first one, so the file system cannot hand it the inode of the cursor.
    writeLogFile($this->logDirectory, 'horizon.log.next', ["  2026-11-05 12:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n"]);
    rename($this->logDirectory.'/horizon.log', $this->logDirectory.'/horizon.log.1');
    rename($this->logDirectory.'/horizon.log.next', $this->logDirectory.'/horizon.log');

    expect(fn (): array => readLogRecords($source, cursor: $read->next))
        ->toThrow(InvalidLogCursorException::class, 'The cursor points at a file outside this source and these days, or one rotated away since. Start again without it.');
});

it('refuses a cursor past the end of its file, which was cut short since', function (): void {
    writeLogFile($this->logDirectory, 'horizon.log', ["  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n", "  2026-11-05 10:00:01 App\\Jobs\\SendMailJob ........ 1s DONE\n"]);
    $read = readLogRecords($this->horizon, stopAfter: 1)[1];
    File::put($this->logDirectory.'/horizon.log', "  2026-11-05 11:00:00 DONE\n");

    expect(fn (): array => readLogRecords($this->horizon, cursor: $read->next))
        ->toThrow(InvalidLogCursorException::class, 'The file the cursor points at is shorter than when the cursor was made. Start again without it.');
});

it('stops at a file that got shorter while it was read, as copytruncate leaves it', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        monologLogRecord('2026-11-05 10:00:00', 'ERROR', str_repeat('x', LogReaderService::READ_BYTES)),
        monologLogRecord('2026-11-05 10:00:01', 'ERROR', 'Mail timed out'),
    ]);
    $copytruncate = function (): ReadStepEnum {
        File::put($this->logDirectory.'/laravel-2026-11-05.log', '');

        return ReadStepEnum::Continue;
    };

    expect(fn (): LogReadDto => new LogReaderService(logLimits())->read($this->laravel, LogPeriod::fromInput('2026-11-05', '2026-11-05'), null, $copytruncate))
        ->toThrow(UnreadableLogException::class, 'laravel-2026-11-05.log got shorter while it was read, through copytruncate or a truncation. Read it again.');
});

it('starts the next page with the newest record of the file when onRecord stopped before it', function (): void {
    writeLogFile($this->logDirectory, 'horizon.log', ["  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n", "  2026-11-05 10:00:01 App\\Jobs\\SendMailJob ........ 1s DONE\n"]);

    [$first, $read] = readLogRecords($this->horizon, stopBefore: 1);

    expect($first)->toBeEmpty()
        ->and(logRecordTimes(readLogRecords($this->horizon, cursor: $read->next)[0]))->toBe(['2026-11-05 10:00:01', '2026-11-05 10:00:00']);
});

it('reads nothing when no file of the period exists', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-03.log', [monologLogRecord('2026-11-03 10:00:00', 'ERROR', 'Mail timed out')]);

    expect(readLogRecords($this->laravel))->toEqual([
        [],
        new LogReadDto('laravel', '2026-11-05', '2026-11-05', oldestDay: '2026-11-03', incomplete: false, readBackTo: null, next: null),
    ]);
});

it('tells the oldest day from the first time in the oldest file of the source', function (string $source, string $oldestFile, string $oldestLines, string $newestFile, string $newestLine, string $oldestDay): void {
    writeLogFile($this->logDirectory, $oldestFile, [$oldestLines]);
    writeLogFile($this->logDirectory, $newestFile, [$newestLine]);
    $logSource = match ($source) {
        'laravel' => $this->laravel,
        'horizon' => $this->horizon,
        default => $this->server,
    };

    expect(readLogRecords($logSource)[1]->oldestDay)->toBe($oldestDay);
})->with([
    'a daily log, with a line above its first record' => [
        'laravel',
        'laravel-2026-11-02.log', "a line above the first record\n".monologLogRecord('2026-11-02 00:00:01', 'INFO', 'Started'),
        'laravel-2026-11-05.log', monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out'),
        '2026-11-02',
    ],
    'the oldest backup' => [
        'horizon',
        'horizon.log.2', "   INFO  Horizon started successfully.\n  2026-11-01 08:00:00 App\\Jobs\\SendMailJob ........ RUNNING\n",
        'horizon.log', "  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ RUNNING\n",
        '2026-11-01',
    ],
    'an access log, at its first handled request' => [
        'server',
        'server.log.1', "   INFO  Server running on [http://0.0.0.0:8010].\n".caddyLogLine('2026-11-03 08:00:00').caddyLogLine('2026-11-04 08:00:00'),
        'server.log', caddyLogLine('2026-11-05 08:00:00'),
        '2026-11-03',
    ],
]);

it('leaves the oldest day out while the oldest file tells no time', function (bool $accessLog, string $file, string $line): void {
    writeLogFile($this->logDirectory, $file, [$line]);

    expect(readLogRecords($accessLog ? $this->server : $this->horizon)[1]->oldestDay)->toBeNull();
})->with([
    'a console log' => [false, 'horizon.log', "   INFO  Horizon started successfully.\n"],
    'an access log without a handled request' => [true, 'server.log', "   INFO  Server running on [http://0.0.0.0:8010].\n"],
]);

it('reads every day the source still holds over the whole log', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-02.log', [monologLogRecord('2026-11-02 10:00:00', 'ERROR', 'Mail timed out')]);
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out')]);

    [$records, $read] = readLogRecords($this->laravel, wholeLog: true);

    expect(logRecordTimes($records))->toBe(['2026-11-05 10:00:00', '2026-11-02 10:00:00'])
        ->and([$read->from, $read->until])->toBe(['2026-11-02', '2026-11-05']);
});

it('reads today alone over the whole log while the source tells no time', function (): void {
    writeLogFile($this->logDirectory, 'horizon.log', ["   INFO  Horizon started successfully.\n"]);

    expect(readLogRecords($this->horizon, wholeLog: true)[1])
        ->toEqual(new LogReadDto('horizon', '2026-11-05', '2026-11-05', oldestDay: null, incomplete: false, readBackTo: null, next: null));
});

it('says which config key to check when the source has no file at all', function (): void {
    readLogRecords($this->horizon);
})->throws(UnreadableLogException::class, 'No log file of horizon exists yet. Check mcp-ops.sources.horizon.path.');

it('names the file it may not read and the config key to check', function (string $file): void {
    writeLogFile($this->logDirectory, 'horizon.log.1', ["  2026-11-04 10:00:00 App\\Jobs\\SendMailJob ........ RUNNING\n"]);
    writeLogFile($this->logDirectory, 'horizon.log', ["  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ RUNNING\n"]);
    chmod($this->logDirectory.'/'.$file, 0o000);

    expect(fn (): array => readLogRecords($this->horizon, from: '2026-11-04'))
        ->toThrow(UnreadableLogException::class, "The application may not read {$file} of horizon. Check the file permissions or mcp-ops.sources.horizon.path.");
})->with([
    'the oldest file' => 'horizon.log.1',
    'a file of the period' => 'horizon.log',
])->skipOnWindows();

function damagedGzip(): string
{
    $gzip = (string) gzencode(implode('', array_map(static fn (int $line): string => sprintf("  2026-11-04 10:00:00 App\\Jobs\\SendMailJob %s DONE\n", md5((string) $line)), range(0, 999))));

    // Zeros right after the 10 bytes of the header leave no block that inflates, on any zlib.
    return substr($gzip, 0, 10).str_repeat("\0", 500).substr($gzip, 510);
}

it('reads a gzipped backup as the backup it was, and the oldest day from the first lines of one', function (): void {
    writeGzippedLogFile($this->logDirectory, 'horizon.log.2.gz', ["  2026-11-03 08:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n"]);
    writeGzippedLogFile($this->logDirectory, 'horizon.log.1.gz', [
        "  2026-11-04 10:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n",
        "  2026-11-04 11:00:00 App\\Jobs\\SendMailJob ........ 1s FAIL\n",
        "  2026-11-05 00:00:01 App\\Jobs\\SendMailJob ........ 1s DONE\n",
    ]);
    writeLogFile($this->logDirectory, 'horizon.log', ["  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n"]);

    [$records, $read] = readLogRecords($this->horizon, from: '2026-11-04');

    expect(logRecordTimes($records))->toBe(['2026-11-04 11:00:00', '2026-11-04 10:00:00'])
        ->and($read)->toEqual(new LogReadDto('horizon', '2026-11-04', '2026-11-04', oldestDay: '2026-11-03', incomplete: false, readBackTo: null, next: null));
});

it('reads on from a cursor into a gzipped backup at the same record after a rotation renamed it', function (): void {
    $line = static fn (int $second): string => sprintf("  2026-11-05 10:00:%02d App\\Jobs\\SendMailJob ........ 1s DONE\n", $second);
    writeGzippedLogFile($this->logDirectory, 'horizon.log.1.gz', array_map($line, [0, 1, 2, 3]));
    writeLogFile($this->logDirectory, 'horizon.log', [$line(4)]);

    [$first, $read] = readLogRecords($this->horizon, stopAfter: 3);
    rename($this->logDirectory.'/horizon.log.1.gz', $this->logDirectory.'/horizon.log.2.gz');
    rename($this->logDirectory.'/horizon.log', $this->logDirectory.'/horizon.log.1');
    writeLogFile($this->logDirectory, 'horizon.log', [$line(5)]);

    expect($read->next?->inode)->toBe(fileinode($this->logDirectory.'/horizon.log.2.gz'))
        ->and(logRecordTimes([...$first, ...readLogRecords($this->horizon, cursor: $read->next)[0]]))
        ->toBe(['2026-11-05 10:00:04', '2026-11-05 10:00:03', '2026-11-05 10:00:02', '2026-11-05 10:00:01', '2026-11-05 10:00:00']);
});

it('leaves a gzipped file that inflates to more than scan_bytes unread, at the oldest record read before it', function (): void {
    $backup = ["  2026-11-05 09:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n", "  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n"];
    $new = "  2026-11-05 11:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n";
    writeGzippedLogFile($this->logDirectory, 'horizon.log.1.gz', $backup);
    writeLogFile($this->logDirectory, 'horizon.log', [$new]);

    expect(readLogRecords($this->horizon, limits: logLimits(scanBytes: strlen(implode('', $backup)) - 1)))->toEqual([
        [new ConsoleLineDto('2026-11-05', '11:00:00', rtrim($new, "\n"), ownTime: true)],
        new LogReadDto('horizon', '2026-11-05', '2026-11-05', oldestDay: '2026-11-05', incomplete: true, readBackTo: '2026-11-05 11:00:00', next: null),
    ]);
});

it('reads a gzipped file only while it inflates to scan_bytes at most, back to the end of the period before any record of it', function (int $spare, string $newer, array $times, string $readBackTo): void {
    $backup = ["  2026-11-04 10:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n", "  2026-11-04 11:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n"];
    writeGzippedLogFile($this->logDirectory, 'horizon.log.1.gz', $backup);
    writeLogFile($this->logDirectory, 'horizon.log', ["  {$newer} App\\Jobs\\SendMailJob ........ 1s DONE\n"]);

    [$records, $read] = readLogRecords($this->horizon, from: '2026-11-04', limits: logLimits(scanBytes: strlen(implode('', $backup)) + $spare));

    expect(logRecordTimes($records))->toBe($times)
        ->and($read)->toHaveProperties(['incomplete' => true, 'readBackTo' => $readBackTo]);
})->with([
    'inflating to scan_bytes' => [0, '2026-11-05 10:00:00', ['2026-11-04 11:00:00', '2026-11-04 10:00:00'], '2026-11-04 10:00:00'],
    'inflating to a byte more' => [-1, '2026-11-05 10:00:00', [], '2026-11-04 23:59:59'],
    'inflating to a byte more, after a record of the minutes past the period' => [-1, '2026-11-05 00:02:00', [], '2026-11-04 23:59:59'],
]);

it('leaves the oldest day out while the oldest file is a damaged gzip file', function (): void {
    File::put($this->logDirectory.'/horizon.log.1.gz', damagedGzip());
    writeLogFile($this->logDirectory, 'horizon.log', [
        "  2026-11-04 10:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n",
        "  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n",
    ]);

    [$records, $read] = readLogRecords($this->horizon, from: '2026-11-05');

    expect(logRecordTimes($records))->toBe(['2026-11-05 10:00:00'])
        ->and($read->oldestDay)->toBeNull();
});

it('says a gzipped file needs the zlib extension of PHP', function (): void {
    writeGzippedLogFile($this->logDirectory, 'horizon.log.1.gz', ["  2026-11-04 10:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n"]);
    writeLogFile($this->logDirectory, 'horizon.log', ["  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n"]);
    stream_wrapper_unregister('compress.zlib');

    try {
        expect(fn (): array => readLogRecords($this->horizon))
            ->toThrow(UnreadableLogException::class, 'Reading horizon.log.1.gz of horizon, which is gzipped, needs the zlib extension of PHP.');
    } finally {
        stream_wrapper_restore('compress.zlib');
    }
});

it('stops at a damaged gzip file, which never reads to its end', function (): void {
    File::put($this->logDirectory.'/horizon.log.1.gz', damagedGzip());
    writeLogFile($this->logDirectory, 'horizon.log', ["  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ 1s DONE\n"]);

    expect(fn (): array => readLogRecords($this->horizon, from: '2026-11-04'))
        ->toThrow(UnreadableLogException::class, 'horizon.log.1.gz of horizon is a damaged gzip file, which cannot be inflated.');
});

it('reads the rolls of Caddy newest first, opening none that cannot hold a day of the period', function (): void {
    $caddy = new LogSource('caddy', LogFormatEnum::Caddy, $this->logDirectory.'/caddy.log', LogRotationEnum::Caddy);
    writeGzippedLogFile($this->logDirectory, 'caddy-2026-11-04T08-00-00.000-size.log.gz', [caddyLogLine('2026-11-03 23:00:00'), caddyLogLine('2026-11-04 07:00:00')]);
    writeLogFile($this->logDirectory, 'caddy-2026-11-06T08-00-00.000-size.log', [caddyLogLine('2026-11-04 09:00:00'), caddyLogLine('2026-11-06 07:00:00')]);
    File::put($this->logDirectory.'/caddy-2026-11-08T08-00-00.000-size.log.gz', damagedGzip());
    writeLogFile($this->logDirectory, 'caddy.log', [caddyLogLine('2026-11-08 09:00:00')]);

    [$records, $read] = readLogRecords($caddy, from: '2026-11-04');

    expect(logRecordTimes($records))->toBe(['2026-11-04 09:00:00', '2026-11-04 07:00:00'])
        ->and($read->oldestDay)->toBe('2026-11-03');
});
