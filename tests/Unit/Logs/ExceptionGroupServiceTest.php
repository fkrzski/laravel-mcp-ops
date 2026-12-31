<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Dto\Logs\ExceptionGroupDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\ExceptionGroupsDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\ExceptionQueryDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\LogEntryDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\LogPeriodMetaDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\ExceptionSortEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogRotationEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\MaskEnum;
use Fkrzski\LaravelMcpOps\Services\Logs\ExceptionGroupService;
use Fkrzski\LaravelMcpOps\Services\Logs\LogReaderService;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\Support\Logs\MessageSummary;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;
use Illuminate\Database\QueryException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\File;
use Illuminate\View\ViewException;
use Monolog\Level;

mutates(ExceptionGroupService::class, MessageSummary::class);

beforeEach(function (): void {
    $this->logDirectory = logDirectory();
    $this->laravel = new LogSource('laravel', LogFormatEnum::Monolog, $this->logDirectory.'/laravel.log', LogRotationEnum::Daily);
});

afterEach(function (): void {
    File::deleteDirectory($this->logDirectory);
});

/**
 * @param  LogSource<LogFormatEnum::Monolog>  $source
 */
function groupExceptions(
    LogSource $source,
    string $from = '2026-11-05',
    ?string $until = null,
    Level $minimumLevel = Level::Error,
    ExceptionSortEnum $sort = ExceptionSortEnum::Count,
    int $limit = 10,
    ?LogLimits $limits = null,
    ?LogRedactionService $redaction = null,
    string $basePath = '/app',
): ExceptionGroupsDto {
    $limits ??= logLimits();
    $redaction ??= new LogRedactionService(MaskEnum::cases(), []);
    $reader = new LogReaderService($limits);

    return new ExceptionGroupService($reader, monologRecordService($limits, $redaction, $basePath), $redaction, $limits, $basePath)->groups(new ExceptionQueryDto(
        source: $source,
        period: LogPeriod::fromInput($from, $until ?? $from),
        minimumLevel: $minimumLevel,
        sort: $sort,
        limit: $limit,
    ));
}

/**
 * The class, location and count of each group, in order.
 *
 * @return list<array{string|null, string|null, int}>
 */
function exceptionGroupKeys(ExceptionGroupsDto $result): array
{
    return array_map(static fn (ExceptionGroupDto $group): array => [$group->class, $group->location, $group->count], $result->groups);
}

/**
 * A call through Laravel and the Octane worker into the application, as the stack traces in production run.
 *
 * @return list<string>
 */
function exceptionLogFrames(string $applicationFrame): array
{
    return [
        '/app/vendor/fkrzski/php-steam-api-sdk/src/SteamConnector.php(428): Fkrzski\SteamApiSdk\Exceptions\SteamConnectionException::fromFatalRequest(Object(Saloon\Exceptions\Request\FatalRequestException))',
        '[internal function]: GuzzleHttp\Promise\Promise->wait()',
        $applicationFrame,
        '/app/vendor/laravel/octane/bin/frankenphp-worker.php(110): Laravel\Octane\Worker->handle()',
        "/app/public/frankenphp-worker.php(3): require('...')",
    ];
}

it('groups the errors with the same class and the same first frame outside vendor and the entry files', function (): void {
    $builder = '/app/app/Services/ReportBuilder.php(462): GuzzleHttp\Promise\Promise->wait()';
    $steamError = 'Fkrzski\SteamApiSdk\Exceptions\SteamConnectionException';
    $thrownAt = '/app/vendor/fkrzski/php-steam-api-sdk/src/Exceptions/SteamConnectionException.php:19';

    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        exceptionLogRecord('2026-11-05 10:00:00', $steamError, 'GetOwnedGames: Connection timed out after 10002 milliseconds', $thrownAt, exceptionLogFrames($builder)),
        exceptionLogRecord('2026-11-05 10:00:01', $steamError, 'GetUserStatsForGame: Connection timed out after 30003 milliseconds', $thrownAt, exceptionLogFrames($builder)),
        exceptionLogRecord('2026-11-05 10:00:02', $steamError, 'GetOwnedGames: Connection timed out after 10006 milliseconds', $thrownAt, exceptionLogFrames('/app/app/Services/ReportBuilder.php(411): App\Services\ReportBuilder->fetchBothAtOnce()')),
        exceptionLogRecord('2026-11-05 10:00:03', 'Fkrzski\SteamApiSdk\Exceptions\SteamApiException', 'GetOwnedGames: Steam API request failed with HTTP 502.', $thrownAt, exceptionLogFrames($builder)),
    ]);

    expect(exceptionGroupKeys(groupExceptions($this->laravel)))->toBe([
        [$steamError, 'app/Services/ReportBuilder.php:462', 2],
        ['Fkrzski\SteamApiSdk\Exceptions\SteamApiException', 'app/Services/ReportBuilder.php:462', 1],
        [$steamError, 'app/Services/ReportBuilder.php:411', 1],
    ]);
});

it('groups an exception that only passed through vendor and the entry files by its class and message', function (): void {
    $frames = [
        '/app/vendor/laravel/framework/src/Illuminate/Queue/Worker.php(10): Illuminate\Queue\Worker->process()',
        '/app/artisan(16): Illuminate\\Foundation\\Application->handleCommand(Object(Symfony\\Component\\Console\\Input\\ArgvInput))',
        '/app/public/index.php(17): Illuminate\Foundation\Application->handleRequest()',
    ];
    $thrownAt = '/app/vendor/laravel/framework/src/Illuminate/Queue/Worker.php:812';

    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        exceptionLogRecord('2026-11-05 10:00:00', MaxAttemptsExceededException::class, 'App\Jobs\FooJob has been attempted too many times.', $thrownAt, $frames),
        exceptionLogRecord('2026-11-05 10:00:01', MaxAttemptsExceededException::class, 'App\Jobs\BarJob has been attempted too many times.', $thrownAt, $frames),
        exceptionLogRecord('2026-11-05 10:00:02', MaxAttemptsExceededException::class, 'App\Jobs\FooJob has been attempted too many times.', $thrownAt, $frames),
        exceptionLogRecord('2026-11-05 10:00:03', TimeoutExceededException::class, 'App\Jobs\FooJob has timed out.', $thrownAt, $frames),
    ]);

    $groups = groupExceptions($this->laravel)->groups;

    expect(array_map(static fn (ExceptionGroupDto $group): array => [$group->class, $group->message, $group->location, $group->count], $groups))->toBe([
        [MaxAttemptsExceededException::class, 'App\Jobs\FooJob has been attempted too many times.', null, 2],
        [TimeoutExceededException::class, 'App\Jobs\FooJob has timed out.', null, 1],
        [MaxAttemptsExceededException::class, 'App\Jobs\BarJob has been attempted too many times.', null, 1],
    ]);
});

it('groups an entry without a stack trace by its message, its numbers and identifiers replaced by a marker', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Payment 123 failed after 3 tries {"order":123}'),
        monologLogRecord('2026-11-05 10:00:01', 'ERROR', 'Payment 456 failed after 4 tries'),
        monologLogRecord('2026-11-05 10:00:02', 'ERROR', 'Payment failed'),
    ]);

    expect(array_map(static fn (ExceptionGroupDto $group): array => [$group->class, $group->message, $group->location, $group->count], groupExceptions($this->laravel)->groups))->toBe([
        [null, 'Payment [number] failed after [number] tries', null, 2],
        [null, 'Payment failed', null, 1],
    ]);
});

it('replaces numbers, UUIDs and hex strings in a message by a marker', function (string $message, string $normalized): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [monologLogRecord('2026-11-05 10:00:00', 'ERROR', $message)]);

    expect(groupExceptions($this->laravel)->groups[0]->message)->toBe($normalized);
})->with([
    'a number' => ['Connection timed out after 10002 milliseconds.', 'Connection timed out after [number] milliseconds.'],
    'a decimal' => ['Took 1.25 s', 'Took [number] s'],
    'a UUID' => ['Batch 9f2c1a4e-0b1d-4c2e-8f3a-123456789abc failed', 'Batch [uuid] failed'],
    'a hex string' => ['View 85d761b949c487108ad7ef7602b47288.php broke', 'View [hex].php broke'],
    'a hex string in capitals' => ['Hash 85D761B949C4 differs', 'Hash [hex] differs'],
    'digits inside a word' => ['GetOwnedGames/v1/ answered SQLSTATE[42S22]', 'GetOwnedGames/v1/ answered SQLSTATE[42S22]'],
    'a short hex string' => ['Colour ab12cd', 'Colour ab12cd'],
    'a word of hex letters' => ['Facade deadbeefcafe', 'Facade deadbeefcafe'],
    'a number running into a letter' => ['Waited 1.5s', 'Waited 1.5s'],
]);

it('puts a message of several lines on one', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        exceptionLogRecord('2026-11-05 10:00:00', 'RuntimeException', "Sync failed:\n  the API said no", '/app/app/Foo.php:12'),
    ]);

    expect(groupExceptions($this->laravel)->groups[0]->message)->toBe('Sync failed: the API said no');
});

it('cuts a long message short', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [monologLogRecord('2026-11-05 10:00:00', 'ERROR', str_repeat('x', 30))]);

    expect(groupExceptions($this->laravel, limits: logLimits(lineCharacters: 10))->groups[0]->message)->toBe('xxxxxxxxxx…');
});

it('groups by the exception the entry was logged with and leaves its causes to the sample', function (): void {
    $thrownAt = '/app/vendor/laravel/framework/src/Illuminate/Database/Connection.php:825';
    $vendorFrames = ['/app/vendor/laravel/framework/src/Illuminate/Database/Connection.php(780): Illuminate\Database\Connection->runQueryCallback()'];
    $cause = static fn (string $file): string => exceptionLogCause('PDOException', 'Column not found', '/app/vendor/laravel/framework/src/Illuminate/Database/Connection.php:406', ["{$file}(10): Illuminate\\Database\\Connection->select()"]);

    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        exceptionLogRecord('2026-11-05 10:00:00', QueryException::class, 'Column not found', $thrownAt, $vendorFrames, causes: $cause('/app/app/Services/FooService.php')),
        exceptionLogRecord('2026-11-05 10:00:01', QueryException::class, 'Column not found', $thrownAt, $vendorFrames, causes: $cause('/app/app/Services/BarService.php')),
    ]);

    $result = groupExceptions($this->laravel);

    expect(exceptionGroupKeys($result))->toBe([[QueryException::class, null, 2]])
        ->and($result->groups[0]->sample?->text)->toContain('[previous exception] [object] (PDOException(code: 0): Column not found')
        ->toContain('#0 /app/app/Services/BarService.php(10)');
});

it('makes the paths in a message relative to the application', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        exceptionLogRecord('2026-11-05 10:00:00', ViewException::class, 'Undefined variable (View: /app/resources/views/home.blade.php) left by /app-old/home.php at https://example.com/app/home', '/app-old/Foo.php:3'),
    ]);

    expect(groupExceptions($this->laravel)->groups[0]->message)->toBe('Undefined variable (View: resources/views/home.blade.php) left by /app-old/home.php at https://example.com/app/home');
});

it('makes the Windows paths in a message and its location relative to the application', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        exceptionLogRecord('2026-11-05 10:00:00', ViewException::class, 'Undefined variable (View: C:\app\resources\views\home.blade.php) left by C:\app-old\home.php or C:\app/resources/views/old.blade.php', 'C:\app\storage\framework\views\home.php:3'),
    ]);

    expect(groupExceptions($this->laravel, basePath: 'C:\app')->groups[0])
        ->message->toBe('Undefined variable (View: resources\views\home.blade.php) left by C:\app-old\home.php or resources/views/old.blade.php')
        ->location->toBe('storage/framework/views/home.php:3');
});

it('masks the class, the location, the message and the sample', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        exceptionLogRecord('2026-11-05 10:00:00', 'App\Clients\AcmeException', 'Mail to jane42@example.com failed for https://api.example.com/?token=SECRET123', '/app/app/Clients/Acme.php:7'),
    ]);

    $group = groupExceptions($this->laravel, redaction: new LogRedactionService(MaskEnum::cases(), ['~Acme~' => '[client]']))->groups[0];

    expect($group)
        ->class->toBe('App\Clients\[client]Exception')
        ->location->toBe('app/Clients/[client].php:7')
        ->message->toBe('Mail to [email] failed for https://api.example.com/?token=[secret]')
        ->and($group->sample?->text)->not->toContain('SECRET123')
        ->not->toContain('jane42')
        ->not->toContain('Acme');
});

it('counts the entries of the period per day of the log, oldest first, with the first and last one', function (): void {
    $record = static fn (string $time): string => exceptionLogRecord($time, 'RuntimeException', 'Mail timed out', '/app/app/Foo.php:12');

    writeLogFile($this->logDirectory, 'laravel-2026-11-02.log', [$record('2026-11-02 10:00:00')]);
    writeLogFile($this->logDirectory, 'laravel-2026-11-03.log', [$record('2026-11-03 08:00:00'), $record('2026-11-03 09:00:00')]);
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [$record('2026-11-05 10:00:00'), $record('2026-11-05 11:30:00')]);

    expect(groupExceptions($this->laravel, from: '2026-11-03', until: '2026-11-05')->groups[0])
        ->count->toBe(4)
        ->perDay->toBe(['2026-11-03' => 2, '2026-11-05' => 2])
        ->perHour->toBeNull()
        ->firstSeen->toBe('2026-11-03 08:00:00')
        ->lastSeen->toBe('2026-11-05 11:30:00');
});

it('counts the entries of a one-day period per hour of the log, oldest first', function (): void {
    $record = static fn (string $time): string => exceptionLogRecord($time, 'RuntimeException', 'Mail timed out', '/app/app/Foo.php:12');

    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [$record('2026-11-05 09:59:59'), $record('2026-11-05 10:00:00'), $record('2026-11-05 10:30:00')]);

    expect(groupExceptions($this->laravel)->groups[0]->perHour)->toBe(['09' => 1, '10' => 2]);
});

it('counts by the days and hours of the timestamps the log writes', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        exceptionLogRecord('2026-11-05T00:30:00.000000+01:00', 'RuntimeException', 'Mail timed out', '/app/app/Foo.php:12'),
    ]);

    expect(groupExceptions($this->laravel)->groups[0])
        ->perDay->toBe(['2026-11-05' => 1])
        ->perHour->toBe(['00' => 1])
        ->firstSeen->toBe('2026-11-05 00:30:00');
});

it('counts the entries at the level asked for and above', function (Level $minimumLevel, array $counts): void {
    // The newest entry is below error, so a level filter that stopped at it would count nothing.
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out'),
        monologLogRecord('2026-11-05 10:00:01', 'CRITICAL', 'Database gone'),
        monologLogRecord('2026-11-05 10:00:02', 'WARNING', 'Slow query'),
    ]);

    expect(array_map(static fn (ExceptionGroupDto $group): string => $group->message, groupExceptions($this->laravel, minimumLevel: $minimumLevel)->groups))->toBe($counts);
})->with([
    'error' => [Level::Error, ['Database gone', 'Mail timed out']],
    'warning' => [Level::Warning, ['Slow query', 'Database gone', 'Mail timed out']],
]);

it('sorts the groups by count or by their newest entry', function (ExceptionSortEnum $sort, array $messages): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out'),
        monologLogRecord('2026-11-05 10:00:01', 'ERROR', 'Mail timed out'),
        monologLogRecord('2026-11-05 10:00:02', 'ERROR', 'Cache down'),
        monologLogRecord('2026-11-05 10:00:03', 'ERROR', 'Queue full'),
    ]);

    expect(array_map(static fn (ExceptionGroupDto $group): string => $group->message, groupExceptions($this->laravel, sort: $sort)->groups))->toBe($messages);
})->with([
    'count, ties newest first' => [ExceptionSortEnum::Count, ['Mail timed out', 'Queue full', 'Cache down']],
    'last seen' => [ExceptionSortEnum::LastSeen, ['Queue full', 'Cache down', 'Mail timed out']],
]);

it('lists at most limit groups and tells how many there are', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out'),
        monologLogRecord('2026-11-05 10:00:01', 'ERROR', 'Cache down'),
        monologLogRecord('2026-11-05 10:00:02', 'ERROR', 'Queue full'),
    ]);

    $result = groupExceptions($this->laravel, limit: 2);

    expect($result->groups)->toHaveCount(2)
        ->and($result->totalGroups)->toBe(3);
});

it('shows the newest entry of a group as log-entries returns it', function (): void {
    $frames = ["/app/vendor/laravel/framework/src/Illuminate/Mail/Mailer.php(36): App\\Services\\FooService->run('jane@exam...')", '/app/app/Http/Controllers/FooController.php(15): App\Services\FooService->run()'];
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        exceptionLogRecord('2026-11-05 10:00:00', 'RuntimeException', 'Mail to old@example.com timed out', '/app/app/Services/FooService.php:12', $frames),
        exceptionLogRecord('2026-11-05 10:00:01', 'RuntimeException', 'Mail to new@example.com timed out', '/app/app/Services/FooService.php:12', $frames),
    ]);

    expect(groupExceptions($this->laravel)->groups[0]->sample)->toEqual(new LogEntryDto('2026-11-05 10:00:01', 'error', implode("\n", [
        '[2026-11-05 10:00:01] production.ERROR: Mail to [email] timed out {"userId":"[user]","exception":"[object] (RuntimeException(code: 0): Mail to [email] timed out at /app/app/Services/FooService.php:12)',
        '[stacktrace]',
        "#0 /app/vendor/laravel/framework/src/Illuminate/Mail/Mailer.php(36): App\\\\Services\\\\FooService->run('…')",
        '#1 /app/app/Http/Controllers/FooController.php(15): App\\\\Services\\\\FooService->run()',
        '"} ',
    ])));
});

it('leaves out the samples that no longer fit the page, but keeps their groups', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Short'),
        // One character more than the page has left, while the last sample fills it exactly.
        monologLogRecord('2026-11-05 10:00:01', 'ERROR', 'Longer'),
        monologLogRecord('2026-11-05 10:00:02', 'ERROR', 'Small'),
    ]);
    $sampleCharacters = strlen(rtrim(monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Short'), "\n"));

    $groups = groupExceptions($this->laravel, sort: ExceptionSortEnum::LastSeen, limits: logLimits(pageCharacters: $sampleCharacters * 2))->groups;

    expect(array_map(static fn (ExceptionGroupDto $group): ?string => $group->sample?->time, $groups))->toBe(['2026-11-05 10:00:02', null, '2026-11-05 10:00:00']);
});

it('shows a sample even when the first one is longer than the page', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out')]);

    expect(groupExceptions($this->laravel, limits: logLimits(pageCharacters: 1))->groups[0]->sample)->not->toBeNull();
});

it('tells the period, the oldest day the source holds and the masks applied', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-01.log', [monologLogRecord('2026-11-01 08:00:00', 'INFO', 'Started')]);
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out')]);

    $result = groupExceptions($this->laravel, from: '2026-11-04', until: '2026-11-05', redaction: new LogRedactionService([MaskEnum::Secrets, MaskEnum::Emails], ['~order-\d+~' => '[order]']));

    expect($result->meta)->toEqual(new LogPeriodMetaDto('laravel', '2026-11-04', '2026-11-05', '2026-11-01', ['secrets', 'emails'], 1, incomplete: false, readBackTo: null));
});

it('returns no groups for a period without errors', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [monologLogRecord('2026-11-05 10:00:00', 'INFO', 'Started')]);

    $result = groupExceptions($this->laravel);

    expect($result->groups)->toBeEmpty()
        ->and($result->totalGroups)->toBe(0);
});

it('names the configured limits in its note', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out')]);

    $note = groupExceptions($this->laravel, limits: logLimits(pageCharacters: 12_345, scanBytes: 1024 ** 3, lineCharacters: 1_234))->note;

    expect($note)->toContain('cut at 1,234 characters')
        ->toContain('once the samples hold about 12,345 characters')
        ->toContain('stops after 1024 MB of log');
});
