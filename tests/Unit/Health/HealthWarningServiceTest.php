<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Dto\Health\ApplicationHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\CacheStoreHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\DeployStepHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\DiskHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\FileCacheStatsDto;
use Fkrzski\LaravelMcpOps\Dto\Health\OpcacheHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\QueueHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\ServerStatsDto;
use Fkrzski\LaravelMcpOps\Services\Health\HealthWarningService;
use Fkrzski\LaravelMcpOps\Support\Health\HealthConfig;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Foundation\Application;

mutates(HealthWarningService::class);

const DEBUG_WARNING = 'Debug mode is on in production, so error pages show stack traces and exception messages to every visitor. Set APP_DEBUG to false.';
const APP_URL_WARNING = 'APP_URL does not use https in production, so the links the application builds outside a request, such as in a mail sent from a queue, point to http. Set APP_URL to the https address of the application.';
const SYNC_QUEUE_WARNING = 'The default queue connection uses the sync driver in production, so every job runs inside the request or command that dispatches it instead of on a worker. Point QUEUE_CONNECTION at a connection your workers process.';
const ARRAY_CACHE_WARNING = 'The default cache store uses the array driver in production, so what it caches stays in the memory of one process, where no other process sees it and a restart drops it. Point CACHE_STORE at a store every process shares.';
const LOG_MAILER_WARNING = 'The default mailer uses the log transport in production, so no mail reaches its recipients. Point MAIL_MAILER at a mailer that delivers mail.';
const DISK_WARNING = 'The disk storage_path() sits on has less free space than mcp-ops.health.disk_free_percent asks for, and writing logs, cache files and uploads fails once it is full. Free some space or grow the disk.';
const NO_EVICTION_WARNING = 'Cache store redis: its Redis server has a memory limit and evicts no keys (maxmemory-policy noeviction), so every write fails once the limit is reached. Raise maxmemory, or pick an eviction policy such as allkeys-lru for a server that only caches.';
const OPCACHE_FULL_WARNING = 'OPcache is full, so scripts that do not fit run uncached and are compiled again on every request. Raise opcache.memory_consumption or opcache.max_accelerated_files.';
const TIMESTAMPS_WARNING = 'OPcache checks the files of cached scripts for changes in production, which costs a look at the file system on every include. Set opcache.validate_timestamps to 0 and restart PHP on deploy.';
const QUEUE_WAIT_WARNING = 'Queue redis:tracking: its oldest pending job has waited longer than mcp-ops.health.queue_wait_seconds allows, so its workers fall behind or none are running.';
const DEPLOY_STEP_WARNING = 'Deploy step migrations: 1 file has not run, so the code may expect what is not there yet. Run the step again and read its output.';

beforeEach(function (): void {
    app()->detectEnvironment(static fn (): string => 'production');
    // A production that warns about nothing, unlike the config of the tests, which runs on sync, log and array.
    config([
        'app.url' => 'https://example.com',
        'queue.default' => 'redis',
        'queue.connections.redis' => ['driver' => 'redis'],
        'mail.default' => 'smtp',
        'mail.mailers.smtp' => ['transport' => 'smtp'],
        'cache.default' => 'redis',
        'cache.stores.redis' => ['driver' => 'redis'],
    ]);
});

/**
 * The warnings of an answer whose parts are in order but the ones given.
 *
 * @param  list<CacheStoreHealthDto>  $cache
 * @param  list<QueueHealthDto>  $queues
 * @param  list<DeployStepHealthDto>  $deploySteps
 * @return list<string>
 */
function healthWarnings(
    bool $debug = false,
    ?DiskHealthDto $disk = null,
    array $cache = [],
    ?OpcacheHealthDto $opcache = null,
    array $queues = [],
    array $deploySteps = [],
    int $diskFreePercent = 10,
    int $queueWaitSeconds = 600,
): array {
    $application = new ApplicationHealthDto('production', null, $debug, '13.0.0', '8.5.0', maintenance: false, configCached: true, routesCached: true, eventsCached: true, viewsCached: true, error: null);

    return new HealthWarningService(app(Application::class), app(ConfigRepository::class), new HealthConfig([], [], 100, null, $diskFreePercent, $queueWaitSeconds))
        ->warnings($application, $disk ?? new DiskHealthDto(500, 1_000, []), $cache, $opcache ?? runningOpcache(), $queues, $deploySteps);
}

function runningOpcache(bool $full = false, bool $validatesTimestamps = false): OpcacheHealthDto
{
    return new OpcacheHealthDto(true, $full, $validatesTimestamps, usedMemory: 1_000, freeMemory: 1_000, hitRate: 99.5, scripts: 10, error: null);
}

function redisStoreHealth(string $store, ?int $maxMemory, ?string $maxMemoryPolicy): CacheStoreHealthDto
{
    return new CacheStoreHealthDto($store, 'redis', 0, new ServerStatsDto(1_000, $maxMemory, $maxMemoryPolicy, 0, 0.9, 1, 60, 5), error: null);
}

function waitingQueue(?int $oldestPendingSeconds): QueueHealthDto
{
    return new QueueHealthDto('redis', 'tracking', 1, 1, 0, 0, $oldestPendingSeconds, error: null);
}

function deployStepHealth(string $step, ?int $pending): DeployStepHealthDto
{
    return new DeployStepHealthDto($step, $pending, [], skipped: 3, everyRun: 2, error: null);
}

it('warns about nothing while every part is in order', function (): void {
    expect(healthWarnings(
        disk: new DiskHealthDto(100, 1_000, []),
        cache: [redisStoreHealth('redis', 1_000, 'allkeys-lru')],
        queues: [waitingQueue(600)],
        deploySteps: [deployStepHealth('migrations', 0)],
    ))->toBeEmpty();
});

it('warns about debug mode on in production', function (): void {
    expect(healthWarnings(debug: true))->toBe([DEBUG_WARNING]);
});

it('warns about the config of production nowhere else', function (): void {
    app()->detectEnvironment(static fn (): string => 'local');
    config(['app.url' => 'http://localhost', 'queue.default' => 'sync', 'mail.default' => 'log', 'cache.default' => 'array']);

    expect(healthWarnings(debug: true, opcache: runningOpcache(validatesTimestamps: true)))->toBeEmpty();
});

it('warns about an APP_URL without https', function (mixed $url): void {
    config(['app.url' => $url]);

    expect(healthWarnings())->toBe([APP_URL_WARNING]);
})->with([
    'http' => 'http://example.com',
    'none' => null,
]);

it('warns about a default queue connection of the sync driver, whatever its name', function (string $default, array $connection, array $warnings): void {
    config(['queue.default' => $default, 'queue.connections.'.$default => $connection]);

    expect(healthWarnings())->toBe($warnings);
})->with([
    'sync' => ['sync', ['driver' => 'sync'], [SYNC_QUEUE_WARNING]],
    'another name' => ['jobs', ['driver' => 'sync'], [SYNC_QUEUE_WARNING]],
    'the name alone' => ['sync', ['driver' => 'redis'], []],
]);

it('warns about a default mailer of the log or array transport, whatever its name', function (string $default, string $transport, array $warnings): void {
    config(['mail.default' => $default, 'mail.mailers.'.$default => ['transport' => $transport]]);

    expect(healthWarnings())->toBe($warnings);
})->with([
    'log' => ['log', 'log', [LOG_MAILER_WARNING]],
    'array' => ['tests', 'array', ['The default mailer uses the array transport in production, so no mail reaches its recipients. Point MAIL_MAILER at a mailer that delivers mail.']],
    'the name alone' => ['log', 'ses', []],
]);

it('warns about a default cache store of the array driver, whatever its name', function (string $default, string $driver, array $warnings): void {
    config(['cache.default' => $default, 'cache.stores.'.$default => ['driver' => $driver]]);

    expect(healthWarnings())->toBe($warnings);
})->with([
    'array' => ['array', 'array', [ARRAY_CACHE_WARNING]],
    'another name' => ['memory', 'array', [ARRAY_CACHE_WARNING]],
    'the name alone' => ['array', 'file', []],
]);

it('warns about no default whose entry the config lacks', function (): void {
    config(['queue.default' => 'missing', 'mail.default' => null, 'cache.stores' => null]);

    expect(healthWarnings())->toBeEmpty();
});

it('warns about a disk with less free space than the threshold', function (?int $freeBytes, ?int $totalBytes, int $percent, array $warnings): void {
    expect(healthWarnings(disk: new DiskHealthDto($freeBytes, $totalBytes, []), diskFreePercent: $percent))->toBe($warnings);
})->with([
    'below it' => [99, 1_000, 10, [DISK_WARNING]],
    'at it' => [100, 1_000, 10, []],
    'a higher one' => [249, 1_000, 25, [DISK_WARNING]],
    'none' => [0, 1_000, 0, []],
    'no storage directory' => [null, null, 10, []],
    'no free space told' => [null, 1_000, 10, []],
    'no total told' => [0, null, 10, []],
]);

it('warns about a Redis server with a memory limit that evicts no keys, naming its store', function (): void {
    expect(healthWarnings(cache: [redisStoreHealth('redis', 1_000, 'noeviction'), redisStoreHealth('steam', 1_000, 'noeviction')]))->toBe([
        NO_EVICTION_WARNING,
        'Cache store steam: its Redis server has a memory limit and evicts no keys (maxmemory-policy noeviction), so every write fails once the limit is reached. Raise maxmemory, or pick an eviction policy such as allkeys-lru for a server that only caches.',
    ]);
});

it('warns about no other cache store', function (CacheStoreHealthDto $store): void {
    expect(healthWarnings(cache: [$store]))->toBeEmpty();
})->with([
    'noeviction without a limit' => [redisStoreHealth('redis', null, 'noeviction')],
    'another policy' => [redisStoreHealth('redis', 1_000, 'volatile-lru')],
    'memcached' => [new CacheStoreHealthDto('memcached', 'memcached', 0, new ServerStatsDto(1_000, 1_000, null, 0, 0.9, 1, 60, 5), error: null)],
    'a file store' => [new CacheStoreHealthDto('file', 'file', 0, new FileCacheStatsDto(1, 10, incomplete: false), error: null)],
    'one that failed' => [new CacheStoreHealthDto('redis', 'redis', null, null, RuntimeException::class)],
]);

it('warns about OPcache full in any environment', function (string $environment): void {
    app()->detectEnvironment(static fn (): string => $environment);

    expect(healthWarnings(opcache: runningOpcache(full: true)))->toBe([OPCACHE_FULL_WARNING]);
})->with(['production', 'local']);

it('warns about OPcache validating timestamps', function (): void {
    expect(healthWarnings(opcache: runningOpcache(validatesTimestamps: true)))->toBe([TIMESTAMPS_WARNING]);
});

it('warns about neither while OPcache is off', function (): void {
    expect(healthWarnings(opcache: new OpcacheHealthDto(false, null, null, null, null, null, null, null)))->toBeEmpty();
});

it('warns about a queue whose oldest pending job waited longer than the threshold, naming it', function (?int $seconds, int $threshold, array $warnings): void {
    expect(healthWarnings(queues: [waitingQueue($seconds)], queueWaitSeconds: $threshold))->toBe($warnings);
})->with([
    'longer' => [601, 600, [QUEUE_WAIT_WARNING]],
    'as long' => [600, 600, []],
    'a lower one' => [61, 60, [QUEUE_WAIT_WARNING]],
    'no pending job' => [null, 0, []],
]);

it('warns about the pending files of each deploy step, in any environment', function (string $environment): void {
    app()->detectEnvironment(static fn (): string => $environment);

    expect(healthWarnings(deploySteps: [deployStepHealth('migrations', 1), deployStepHealth('operations', 12), deployStepHealth('scripts', 0)]))->toBe([
        DEPLOY_STEP_WARNING,
        'Deploy step operations: 12 files have not run, so the code may expect what is not there yet. Run the step again and read its output.',
    ]);
})->with(['production', 'local']);

it('warns about no deploy step that could not be read', function (): void {
    expect(healthWarnings(deploySteps: [new DeployStepHealthDto('migrations', null, null, null, null, RuntimeException::class)]))->toBeEmpty();
});

it('lists the warnings in the order of the parts of the answer', function (): void {
    config(['app.url' => 'http://example.com', 'queue.default' => 'sync', 'queue.connections.sync' => ['driver' => 'sync'], 'mail.default' => 'log', 'mail.mailers.log' => ['transport' => 'log'], 'cache.default' => 'array', 'cache.stores.array' => ['driver' => 'array']]);

    $warnings = healthWarnings(
        debug: true,
        disk: new DiskHealthDto(0, 1_000, []),
        cache: [redisStoreHealth('redis', 1_000, 'noeviction')],
        opcache: runningOpcache(full: true, validatesTimestamps: true),
        queues: [waitingQueue(601)],
        deploySteps: [deployStepHealth('migrations', 1)],
    );

    expect($warnings)->toBe([
        DEBUG_WARNING,
        APP_URL_WARNING,
        SYNC_QUEUE_WARNING,
        LOG_MAILER_WARNING,
        ARRAY_CACHE_WARNING,
        DISK_WARNING,
        NO_EVICTION_WARNING,
        OPCACHE_FULL_WARNING,
        TIMESTAMPS_WARNING,
        QUEUE_WAIT_WARNING,
        DEPLOY_STEP_WARNING,
    ]);
});

it('names no value of the config but a store, a queue, a deploy step or a driver', function (): void {
    config(['app.url' => 'http://internal.example.com:8443']);

    $warnings = healthWarnings(disk: new DiskHealthDto(0, 1_000, []), queues: [waitingQueue(9_999)], diskFreePercent: 37, queueWaitSeconds: 4_321);

    expect(implode(' ', $warnings))->not->toContain('internal.example.com', '8443', '37', '4321', '9999');
});
