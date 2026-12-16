<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Dto\Logs\LogEntryDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\LogMetaDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\LogPageDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\LogQueryDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogRotationEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\MaskEnum;
use Fkrzski\LaravelMcpOps\Services\Logs\LogEntryService;
use Fkrzski\LaravelMcpOps\Services\Logs\LogReaderService;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogCursor;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;
use Illuminate\Support\Facades\File;
use Monolog\Level;

mutates(LogEntryService::class);

beforeEach(function (): void {
    $this->logDirectory = logDirectory();
    $this->laravel = new LogSource('laravel', LogFormatEnum::Monolog, $this->logDirectory.'/laravel.log', LogRotationEnum::Daily);
    $this->horizon = new LogSource('horizon', LogFormatEnum::Console, $this->logDirectory.'/horizon.log', backups: 5);
});

afterEach(function (): void {
    File::deleteDirectory($this->logDirectory);
});

/**
 * @param  LogSource<LogFormatEnum::Monolog|LogFormatEnum::Console>  $source
 */
function readLogPage(
    LogSource $source,
    string $from = '2026-11-05',
    ?string $until = null,
    ?Level $minimumLevel = null,
    ?string $phrase = null,
    int $limit = 20,
    ?LogCursor $cursor = null,
    ?LogLimits $limits = null,
    ?LogRedactionService $redaction = null,
): LogPageDto {
    $limits ??= logLimits();
    $redaction ??= new LogRedactionService(MaskEnum::cases(), []);

    return new LogEntryService(new LogReaderService($limits), $redaction, monologRecordService($limits, $redaction), $limits)->page(new LogQueryDto(
        source: $source,
        period: LogPeriod::fromInput($from, $until ?? $from),
        minimumLevel: $minimumLevel,
        phrase: $phrase,
        limit: $limit,
        cursor: $cursor,
    ));
}

/**
 * Every page of a period with the given limit, following nextCursor to the end.
 *
 * @param  LogSource<LogFormatEnum::Monolog|LogFormatEnum::Console>  $source
 * @return list<LogPageDto>
 */
function readAllLogPages(LogSource $source, string $from, string $until, int $limit, ?Level $minimumLevel = null, ?LogLimits $limits = null): array
{
    $pages = [readLogPage($source, from: $from, until: $until, minimumLevel: $minimumLevel, limit: $limit, limits: $limits)];

    while (end($pages)->nextCursor !== null && count($pages) < 50) {
        $pages[] = readLogPage($source, from: $from, until: $until, minimumLevel: $minimumLevel, limit: $limit, cursor: LogCursor::fromToken(end($pages)->nextCursor), limits: $limits);
    }

    return $pages;
}

/**
 * @return list<string>
 */
function logEntryTimes(LogPageDto ...$pages): array
{
    return array_merge(...array_map(static fn (LogPageDto $page): array => array_map(static fn (LogEntryDto $entry): string => $entry->time, $page->entries), $pages));
}

it('returns only entries at or above the lowest level asked for', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        monologLogRecord('2026-11-05 10:00:00', 'WARNING', 'Slow query'),
        monologLogRecord('2026-11-05 10:00:01', 'ERROR', 'Mail timed out'),
        monologLogRecord('2026-11-05 10:00:02', 'CRITICAL', 'Database gone'),
    ]);

    $page = readLogPage($this->laravel, minimumLevel: Level::Error);

    expect(array_map(static fn (LogEntryDto $entry): array => [$entry->time, $entry->level], $page->entries))->toBe([
        ['2026-11-05 10:00:02', 'critical'],
        ['2026-11-05 10:00:01', 'error'],
    ]);
});

it('matches the phrase case-insensitively against the masked text', function (string $phrase, array $times): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Queue worker crashed'),
        monologLogRecord('2026-11-05 11:00:00', 'ERROR', 'Mail to jane@example.com bounced'),
    ]);

    expect(logEntryTimes(readLogPage($this->laravel, phrase: $phrase)))->toBe($times);
})->with([
    'in other letter case' => ['MAIL TO', ['2026-11-05 11:00:00']],
    'the mask' => ['[email]', ['2026-11-05 11:00:00']],
    'the masked address' => ['jane@example.com', []],
]);

it('pages through older entries across days without repeating or skipping one', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-03.log', [
        monologLogRecord('2026-11-03 10:00:00', 'ERROR', 'Mail timed out'),
        monologLogRecord('2026-11-03 10:00:01', 'ERROR', 'Mail timed out'),
    ]);
    writeLogFile($this->logDirectory, 'laravel-2026-11-04.log', [
        monologLogRecord('2026-11-04 10:00:02', 'ERROR', 'Mail timed out'),
        monologLogRecord('2026-11-04 10:00:03', 'ERROR', 'Mail timed out'),
        monologLogRecord('2026-11-04 10:00:04', 'ERROR', 'Mail timed out'),
    ]);
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        monologLogRecord('2026-11-05 10:00:05', 'ERROR', 'Mail timed out'),
        monologLogRecord('2026-11-05 10:00:06', 'ERROR', 'Mail timed out'),
    ]);

    $pages = readAllLogPages($this->laravel, '2026-11-03', '2026-11-05', limit: 2);

    expect(array_map(logEntryTimes(...), $pages))->toBe([
        ['2026-11-05 10:00:06', '2026-11-05 10:00:05'],
        ['2026-11-04 10:00:04', '2026-11-04 10:00:03'],
        ['2026-11-04 10:00:02', '2026-11-03 10:00:01'],
        ['2026-11-03 10:00:00'],
    ]);
});

it('ends a page early once its text would pass the character budget', function (): void {
    $times = array_map(static fn (int $second): string => sprintf('2026-11-05 10:00:%02d', $second), range(0, 29));
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', array_map(static fn (string $time): string => monologLogRecord($time, 'ERROR', str_repeat('x', 1_900)), $times));

    $pages = readAllLogPages($this->laravel, '2026-11-05', '2026-11-05', limit: 50);
    $pageCharacters = array_map(static fn (LogPageDto $page): int => array_sum(array_map(static fn (LogEntryDto $entry): int => strlen($entry->text), $page->entries)), $pages);

    expect($pages)->toHaveCount(2)
        ->and($pageCharacters)->each->toBeLessThanOrEqual(logLimits()->pageCharacters)
        ->and(logEntryTimes(...$pages))->toBe(array_reverse($times));
});

it('fills a page up to the character budget and not a character past it', function (int $spare, array $times): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', array_map(
        static fn (string $time): string => monologLogRecord($time, 'ERROR', 'Mail timed out'),
        ['2026-11-05 10:00:00', '2026-11-05 10:00:01', '2026-11-05 10:00:02'],
    ));
    $entryCharacters = strlen(readLogPage($this->laravel, limit: 1)->entries[0]->text);

    expect(logEntryTimes(readLogPage($this->laravel, limits: logLimits(pageCharacters: 2 * $entryCharacters + $spare))))->toBe($times);
})->with([
    'two entries to the character' => [0, ['2026-11-05 10:00:02', '2026-11-05 10:00:01']],
    'a character short of two entries' => [-1, ['2026-11-05 10:00:02']],
]);

it('returns a console line without a level, its dot leaders cut short', function (): void {
    writeLogFile($this->logDirectory, 'horizon.log', [
        "  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ RUNNING\n",
        "PHP Fatal error:  Allowed memory size of 134217728 bytes exhausted\n",
        "  2026-11-05 10:00:01 App\\Jobs\\SendMailJob ........ 1s FAIL\n",
    ]);

    expect(readLogPage($this->horizon)->entries)->toEqual([
        new LogEntryDto('2026-11-05 10:00:01', null, '2026-11-05 10:00:01 App\\Jobs\\SendMailJob … 1s FAIL'),
        new LogEntryDto('2026-11-05 10:00:00', null, 'PHP Fatal error:  Allowed memory size of 134217728 bytes exhausted'),
        new LogEntryDto('2026-11-05 10:00:00', null, '2026-11-05 10:00:00 App\\Jobs\\SendMailJob … RUNNING'),
    ]);
});

it('tells the period, the oldest day the source holds and the masks applied', function (): void {
    writeLogFile($this->logDirectory, 'horizon.log.2', [
        "   INFO  Horizon started successfully.\n",
        "  2026-11-01 08:00:00 App\\Jobs\\SendMailJob ........ RUNNING\n",
    ]);
    writeLogFile($this->logDirectory, 'horizon.log', ["  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ RUNNING\n"]);

    $page = readLogPage($this->horizon, from: '2026-11-04', until: '2026-11-05', redaction: new LogRedactionService([MaskEnum::Secrets, MaskEnum::Emails], ['~order-\d+~' => '[order]']));

    expect($page->meta)->toEqual(new LogMetaDto('horizon', '2026-11-04', '2026-11-05', '2026-11-01', ['secrets', 'emails'], 1));
});

it('names the configured limits in its note', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out')]);

    $note = readLogPage($this->laravel, limit: 7, limits: logLimits(pageCharacters: 12_345, scanBytes: 1024 ** 3, entryCharacters: 4_321, lineCharacters: 1_234, frameCharacters: 99))->note;

    expect($note)->toBe(
        'Newest entries first. A monolog entry keeps frame #0 and the frames outside vendor/ of each stack trace; the vendor frames between them are only counted. '
        .'A line is cut at 1,234 characters, a stack frame at 99 and an entry at 4,321. '
        .'The masks in meta are applied, and phrase is matched against this shortened, masked text. Pass nextCursor back as cursor for older entries; it is null once nothing older is left. '
        .'A page holds at most 7 entries and about 12,345 characters, and stops after reading 1024 MB of log, so with a rare level or phrase it can come back short or empty while nextCursor is still set: keep following it. '
        .'A gzipped file of the log that inflates to more than 1024 MB is never read, so nextCursor is null at it too.',
    );
});
