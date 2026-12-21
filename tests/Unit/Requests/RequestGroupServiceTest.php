<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Dto\Logs\LogPeriodMetaDto;
use Fkrzski\LaravelMcpOps\Dto\Requests\RequestGroupDto;
use Fkrzski\LaravelMcpOps\Dto\Requests\RequestGroupsDto;
use Fkrzski\LaravelMcpOps\Dto\Requests\RequestQueryDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\DurationUnitEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\MaskEnum;
use Fkrzski\LaravelMcpOps\Enums\Requests\RequestSortEnum;
use Fkrzski\LaravelMcpOps\Enums\Requests\UnroutedGroupEnum;
use Fkrzski\LaravelMcpOps\Services\Logs\LogReaderService;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Services\Requests\RequestGroupService;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\Support\Percentiles;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

mutates(RequestGroupService::class, UnroutedGroupEnum::class, Percentiles::class);

beforeEach(function (): void {
    $this->logDirectory = logDirectory();
    $this->server = new LogSource('server', LogFormatEnum::Caddy, $this->logDirectory.'/server.log', backups: 1);

    Route::get('/', static fn (): string => 'home')->name('home');
    Route::get('users/{user}', static fn (): string => 'user')->name('users.show');
    Route::post('users', static fn (): string => 'stored');
});

afterEach(function (): void {
    File::deleteDirectory($this->logDirectory);
});

/**
 * @param  LogSource<LogFormatEnum::Caddy|LogFormatEnum::Combined>  $source
 */
function groupRequests(
    LogSource $source,
    string $from = '2026-11-05',
    ?string $until = null,
    RequestSortEnum $sort = RequestSortEnum::P95,
    int $limit = 20,
    ?LogLimits $limits = null,
    ?LogRedactionService $redaction = null,
): RequestGroupsDto {
    $limits ??= logLimits();

    return new RequestGroupService(new LogReaderService($limits), $redaction ?? new LogRedactionService(MaskEnum::cases(), []), $limits, app(Router::class))->groups(new RequestQueryDto(
        source: $source,
        period: LogPeriod::fromInput($from, $until ?? $from),
        sort: $sort,
        limit: $limit,
    ));
}

/**
 * A group of the requests of one route and method, or of the ones no route takes when the method is null, each of them as large as caddyLogLine() writes it.
 *
 * @param  array{int, int, int, int}  $statuses  2xx to 5xx.
 * @param  array<int, int>  $errorStatuses
 */
function requestGroup(?string $method, ?string $route, ?string $name, ?UnroutedGroupEnum $unrouted, int $requests, array $statuses, array $errorStatuses, ?float $p50Ms, ?float $p95Ms, ?float $maxMs): RequestGroupDto
{
    return new RequestGroupDto($method, $route, $name, $unrouted, $requests, array_combine(['2xx', '3xx', '4xx', '5xx'], $statuses), $errorStatuses, $p50Ms, $p95Ms, $maxMs, 5_120, 5_120);
}

it('groups the requests of the period by route and method, splitting the ones no route takes by status', function (): void {
    writeLogFile($this->logDirectory, 'server.log', [
        caddyLogLine('2026-11-04 23:00:00', uri: '/users/1'),
        caddyLogLine('2026-11-05 09:00:00', uri: '/users/1', duration: 0.010_1),
        caddyLogLine('2026-11-05 09:01:00', uri: '/users/2?tab=stats', status: 500, duration: 0.030_1),
        caddyLogLine('2026-11-05 09:02:00', uri: '/users/3', status: 302, duration: 0.020_1),
        caddyLogLine('2026-11-05 09:03:00', 'HEAD', '/users/3', duration: 0.001),
        caddyLogLine('2026-11-05 09:04:00', 'POST', '/users', 201, 0.1),
        caddyLogLine('2026-11-05 09:05:00', uri: '/build/assets/app.js', status: 304, duration: 0.000_2),
        caddyLogLine('2026-11-05 09:06:00', uri: '/wp-login.php', status: 404, duration: 0.003),
        caddyLogLine('2026-11-05 09:07:00', 'DELETE', '/users/1', 405, 0.002),
        caddyLogLine('2026-11-05 09:08:00', uri: '/', status: 101, duration: 5),
    ]);

    $groups = groupRequests($this->server, sort: RequestSortEnum::Count);

    expect($groups->meta)->toEqual(new LogPeriodMetaDto('server', '2026-11-05', '2026-11-05', oldestDay: '2026-11-04', masks: array_column(MaskEnum::cases(), 'value'), customMasks: 0, incomplete: false, readBackTo: null))
        ->and($groups->groups)->toEqual([
            requestGroup('GET', 'users/{user}', 'users.show', null, 3, [1, 1, 0, 1], [500 => 1], 20.1, 30.1, 30.1),
            requestGroup(null, null, null, UnroutedGroupEnum::From400, 2, [0, 0, 2, 0], [404 => 1, 405 => 1], 2.0, 3.0, 3.0),
            requestGroup('GET', '/', 'home', null, 1, [0, 0, 0, 0], [], 5_000.0, 5_000.0, 5_000.0),
            requestGroup(null, null, null, UnroutedGroupEnum::Below400, 1, [0, 1, 0, 0], [], 0.2, 0.2, 0.2),
            requestGroup('POST', 'users', null, null, 1, [1, 0, 0, 0], [], 100.0, 100.0, 100.0),
            requestGroup('HEAD', 'users/{user}', 'users.show', null, 1, [1, 0, 0, 0], [], 1.0, 1.0, 1.0),
        ])
        ->and($groups->totalGroups)->toBe(6)
        ->and($groups->note)->toContain('stops after 128 MB of log');
});

it('tells the times and response sizes at the nearest rank of every request of a group', function (int $requests, int $p50, int $p95): void {
    // Written out of order, as concurrent requests end.
    $ranks = range(1, $requests);
    shuffle($ranks);
    writeLogFile($this->logDirectory, 'server.log', array_map(static fn (int $rank): string => caddyLogLine('2026-11-05 10:00:00', duration: $rank / 1_000, changes: ['size' => $rank]), $ranks));

    expect(groupRequests($this->server)->groups[0])->toHaveProperties([
        'requests' => $requests,
        'p50Ms' => (float) $p50,
        'p95Ms' => (float) $p95,
        'maxMs' => (float) $requests,
        'p50Bytes' => $p50,
        'maxBytes' => $requests,
    ]);
})->with([
    'one' => [1, 1, 1],
    'three' => [3, 2, 3],
    'twenty' => [20, 10, 19],
    'twenty one' => [21, 11, 20],
    'a hundred and twelve, where rounding would miss the 95th' => [112, 56, 107],
]);

it('counts the requests the log gives no time for, but leaves them out of the times, and lists a group with none last', function (): void {
    $nginx = new LogSource('nginx', LogFormatEnum::Combined, $this->logDirectory.'/access.log', durationUnit: DurationUnitEnum::Seconds);
    writeLogFile($this->logDirectory, 'access.log', [
        combinedLogLine('2026-11-05 09:00:00', uri: '/users/1', after: ' 0.010'),
        combinedLogLine('2026-11-05 09:01:00', uri: '/users/2', status: 500, after: ' -'),
        combinedLogLine('2026-11-05 09:02:00', uri: '/users/3', after: ' 0.030'),
        combinedLogLine('2026-11-05 09:03:00', 'POST', '/users', 201, after: ' -'),
        combinedLogLine('2026-11-05 09:04:00', uri: '/wp-login.php', status: 404, after: ' -'),
    ]);

    expect(groupRequests($nginx)->groups)->toEqual([
        requestGroup('GET', 'users/{user}', 'users.show', null, 3, [2, 0, 0, 1], [500 => 1], 10.0, 30.0, 30.0),
        requestGroup(null, null, null, UnroutedGroupEnum::From400, 1, [0, 0, 1, 0], [404 => 1], null, null, null),
        requestGroup('POST', 'users', null, null, 1, [1, 0, 0, 0], [], null, null, null),
    ]);
});

it('counts each status from 400 apart, lowest first', function (): void {
    Route::get('reports', static fn (): string => 'reports');

    // Read newest first, so the statuses come out of order.
    writeLogFile($this->logDirectory, 'server.log', [
        caddyLogLine('2026-11-05 09:00:00', uri: '/reports', status: 500),
        caddyLogLine('2026-11-05 09:01:00', uri: '/reports', status: 400),
        caddyLogLine('2026-11-05 09:02:00', uri: '/reports', status: 504),
        caddyLogLine('2026-11-05 09:03:00', uri: '/reports', status: 502),
        caddyLogLine('2026-11-05 09:04:00', uri: '/reports', status: 500),
        caddyLogLine('2026-11-05 09:05:00', uri: '/reports', status: 399),
    ]);

    expect(groupRequests($this->server)->groups[0])
        ->toHaveProperties(['requests' => 6, 'statuses' => ['2xx' => 0, '3xx' => 1, '4xx' => 1, '5xx' => 4]])
        ->errorStatuses->toBe([400 => 1, 500 => 2, 502 => 1, 504 => 1]);
});

it('tells the response sizes at the nearest rank of the requests the log gives a size for', function (): void {
    writeLogFile($this->logDirectory, 'server.log', [
        caddyLogLine('2026-11-05 10:00:00', changes: ['size' => 300]),
        caddyLogLine('2026-11-05 10:01:00', changes: ['size' => null]),
        caddyLogLine('2026-11-05 10:02:00', changes: ['size' => 100]),
        caddyLogLine('2026-11-05 10:03:00', changes: ['size' => 200]),
    ]);

    expect(groupRequests($this->server)->groups[0])->toHaveProperties(['requests' => 4, 'p50Bytes' => 200, 'maxBytes' => 300]);
});

it('gives a group no response sizes when the log gives none for its requests', function (): void {
    writeLogFile($this->logDirectory, 'server.log', [
        caddyLogLine('2026-11-05 10:00:00', changes: ['size' => null]),
        caddyLogLine('2026-11-05 10:01:00', uri: '/wp-login.php', status: 404, changes: ['size' => null]),
    ]);

    expect(groupRequests($this->server)->groups)->toHaveCount(2)->each->toHaveProperties(['requests' => 1, 'p50Bytes' => null, 'maxBytes' => null]);
});

it('rounds the times to a tenth of a millisecond', function (): void {
    writeLogFile($this->logDirectory, 'server.log', [caddyLogLine('2026-11-05 10:00:00', duration: 0.012_349)]);

    expect(groupRequests($this->server)->groups[0]->p50Ms)->toBe(12.3);
});

it('lists the slowest, the busiest or the most failing groups first, the one requested last first on a tie', function (RequestSortEnum $sort, array $routes): void {
    Route::get('slow', static fn (): string => 'slow');
    Route::get('busy', static fn (): string => 'busy');
    Route::get('failing', static fn (): string => 'failing');

    writeLogFile($this->logDirectory, 'server.log', [
        caddyLogLine('2026-11-05 09:00:00', uri: '/slow', duration: 3),
        caddyLogLine('2026-11-05 09:01:00', uri: '/busy', duration: 0.01),
        caddyLogLine('2026-11-05 09:02:00', uri: '/busy', duration: 0.01),
        caddyLogLine('2026-11-05 09:03:00', uri: '/busy', duration: 0.01),
        caddyLogLine('2026-11-05 09:04:00', uri: '/failing', status: 503, duration: 0.5),
        caddyLogLine('2026-11-05 09:05:00', uri: '/failing', status: 502, duration: 0.5),
        caddyLogLine('2026-11-05 09:06:00', uri: '/', duration: 0.5),
    ]);

    expect(array_map(static fn (RequestGroupDto $group): ?string => $group->route, groupRequests($this->server, sort: $sort)->groups))->toBe($routes);
})->with([
    'slowest' => [RequestSortEnum::P95, ['slow', '/', 'failing', 'busy']],
    'busiest' => [RequestSortEnum::Count, ['busy', 'failing', '/', 'slow']],
    'most failing' => [RequestSortEnum::Errors, ['failing', '/', 'busy', 'slow']],
]);

it('lists at most limit groups and counts every one', function (): void {
    writeLogFile($this->logDirectory, 'server.log', [caddyLogLine('2026-11-05 09:00:00', uri: '/users/1', duration: 0.2), caddyLogLine('2026-11-05 09:01:00', duration: 0.1)]);

    $groups = groupRequests($this->server, limit: 1);

    expect($groups->groups)->toHaveCount(1)
        ->and($groups->groups[0]->route)->toBe('users/{user}')
        ->and($groups->totalGroups)->toBe(2);
});

it('matches the routes as the router does, the fallback ones last', function (): void {
    Route::prefix('api')->group(static function (): void {
        Route::fallback(static fn (): string => 'api fallback');
    });
    Route::fallback(static fn (): string => 'fallback');
    Route::get('api/status', static fn (): string => 'status');

    writeLogFile($this->logDirectory, 'server.log', [
        caddyLogLine('2026-11-05 09:00:00', uri: '/api/status', duration: 0.3),
        caddyLogLine('2026-11-05 09:01:00', uri: '/api/unknown', status: 404, duration: 0.2),
        caddyLogLine('2026-11-05 09:02:00', uri: '/unknown', status: 404, duration: 0.1),
    ]);

    expect(array_map(static fn (RequestGroupDto $group): ?string => $group->route, groupRequests($this->server)->groups))->toBe(['api/status', 'api/{fallbackPlaceholder}', '{fallbackPlaceholder}']);
});

it('matches a route without its optional parameter', function (): void {
    Route::get('reports/{period?}', static fn (): string => 'reports');
    writeLogFile($this->logDirectory, 'server.log', [caddyLogLine('2026-11-05 09:00:00', uri: '/reports')]);

    expect(groupRequests($this->server)->groups[0]->route)->toBe('reports/{period?}');
});

it('puts a URI no request can be built from with the requests no route takes', function (): void {
    writeLogFile($this->logDirectory, 'server.log', [caddyLogLine('2026-11-05 09:00:00', uri: '/..\\..\\windows\\win.ini', status: 400)]);

    expect(groupRequests($this->server)->groups[0])->toHaveProperties(['route' => null, 'unrouted' => UnroutedGroupEnum::From400]);
});

it('leaves the routes it found unbound, as one of them can be the route serving the call', function (): void {
    $route = Route::get('teams/{team}', static fn (): string => 'team');
    writeLogFile($this->logDirectory, 'server.log', [caddyLogLine('2026-11-05 09:00:00', uri: '/teams/1')]);

    expect(groupRequests($this->server)->groups[0]->route)->toBe('teams/{team}')
        ->and($route->hasParameters())->toBeFalse();
});

it('tells the masks of the application, though no text of the log leaves it', function (): void {
    writeLogFile($this->logDirectory, 'server.log', [caddyLogLine('2026-11-05 09:00:00')]);

    expect(groupRequests($this->server, redaction: new LogRedactionService([MaskEnum::Secrets], ['~a~' => 'b']))->meta)
        ->toHaveProperties(['masks' => ['secrets'], 'customMasks' => 1]);
});

it('splits the requests no route takes at status 400', function (int $status, UnroutedGroupEnum $group): void {
    expect(UnroutedGroupEnum::of($status))->toBe($group);
})->with([
    'switching protocols' => [101, UnroutedGroupEnum::Below400],
    'a permanent redirect' => [399, UnroutedGroupEnum::Below400],
    'a bad request' => [400, UnroutedGroupEnum::From400],
    'a server error' => [500, UnroutedGroupEnum::From400],
]);
