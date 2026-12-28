<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Dto\Health\CacheStoreHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\DeployStepHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\FileCacheStatsDto;
use Fkrzski\LaravelMcpOps\Dto\Health\HealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\HealthMetaDto;
use Fkrzski\LaravelMcpOps\Dto\Health\LogFilesDto;
use Fkrzski\LaravelMcpOps\Dto\Health\OpcacheHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\QueueHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\ServerStatsDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\MaskEnum;
use Fkrzski\LaravelMcpOps\Services\Health\DeployStepService;
use Fkrzski\LaravelMcpOps\Services\Health\HealthService;
use Fkrzski\LaravelMcpOps\Services\Health\HealthWarningService;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Support\Health\HealthConfig;
use Fkrzski\LaravelMcpOps\Support\Logs\LogSources;
use Fkrzski\LaravelMcpOps\ValueObjects\Health\DeployStep;
use Fkrzski\LaravelMcpOps\ValueObjects\Health\MonitoredQueue;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\MemcachedStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Foundation\Application;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\File;
use Mockery\MockInterface;

mutates(HealthService::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00:00'));
    $this->directory = logDirectory();
    $this->validateTimestamps = ini_get('opcache.validate_timestamps');
    ini_set('opcache.validate_timestamps', '1');
});

afterEach(function (): void {
    File::deleteDirectory($this->directory);
    ini_set('opcache.validate_timestamps', (string) $this->validateTimestamps);
});

/**
 * @param  array<string, Queue|Throwable>  $queueConnections  By the name the tool asks for.
 * @param  list<MonitoredQueue>  $queues
 * @param  (Closure(bool): (array<array-key, mixed>|false))|null  $opcacheStatus  OPcache off by default, as in the CLI.
 * @param  list<string>  $cacheStores
 * @param  CacheFactory|null  $cache  The cache of the application by default.
 * @param  list<DeployStep>  $deploySteps
 */
function readHealth(
    array $queueConnections = [],
    array $queues = [],
    ?Closure $opcacheStatus = null,
    array $cacheStores = [],
    ?CacheFactory $cache = null,
    int $cacheFiles = 100,
    ?string $release = null,
    int $diskFreePercent = 0,
    int $queueWaitSeconds = 600,
    array $deploySteps = [],
): HealthDto {
    /** @var QueueFactory&MockInterface $queue */
    $queue = Mockery::mock(QueueFactory::class);

    foreach ($queueConnections as $name => $connection) {
        $connection instanceof Throwable
            ? $queue->shouldReceive('connection')->with($name)->andThrow($connection)
            : $queue->shouldReceive('connection')->with($name)->andReturn($connection);
    }

    // A disk of the tests may be nearly full, so by default it never warns here.
    $healthConfig = new HealthConfig($cacheStores, $queues, $cacheFiles, $release, $diskFreePercent, $queueWaitSeconds, $deploySteps);

    return new HealthService(
        app(Application::class),
        app(ConfigRepository::class),
        $cache ?? app(CacheFactory::class),
        $queue,
        app(LogSources::class),
        new LogRedactionService([MaskEnum::Secrets, MaskEnum::Emails], ['~a~' => 'b']),
        $healthConfig,
        new HealthWarningService(app(Application::class), app(ConfigRepository::class), $healthConfig),
        app(DeployStepService::class),
        $opcacheStatus ?? static fn (bool $includeScripts): false => false,
        CarbonImmutable::parse('2026-11-05 09:30:00'),
    )->health();
}

function redisConnection(mixed $info, mixed $keys = 1_200): Connection
{
    /** @var Connection&MockInterface $connection */
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('command')->with('info')->andReturn($info);
    $connection->shouldReceive('command')->with('dbsize')->andReturn($keys);

    return $connection;
}

/**
 * INFO as phpredis answers it: every field of the default sections in one list, the numbers as strings.
 *
 * @param  array<string, string>  $fields
 * @return array<string, string>
 */
function redisInfo(array $fields = []): array
{
    return [
        'redis_version' => '7.4.2',
        'uptime_in_seconds' => '86400',
        'connected_clients' => '12',
        'used_memory' => '4194304',
        'maxmemory' => '268435456',
        'maxmemory_policy' => 'allkeys-lru',
        'evicted_keys' => '3',
        'keyspace_hits' => '900',
        'keyspace_misses' => '300',
        ...$fields,
    ];
}

function redisStats(): ServerStatsDto
{
    return new ServerStatsDto(usedMemory: 4_194_304, maxMemory: 268_435_456, maxMemoryPolicy: 'allkeys-lru', evictedKeys: 3, hitRatio: 0.75, clients: 12, uptimeSeconds: 86_400, keys: 1_200);
}

function readRedisStats(mixed $info, mixed $keys = 1_200): ServerStatsDto|FileCacheStatsDto|null
{
    $store = emptyStore(RedisStore::class);
    $store->shouldReceive('connection')->andReturn(redisConnection($info, $keys));

    return readHealth(cacheStores: ['redis'], cache: cacheWith(['redis' => $store]))->cache[0]->stats;
}

/**
 * The cache of the application, with those stores in place of its own.
 *
 * @param  array<string, Store|Throwable>  $stores
 */
function cacheWith(array $stores): CacheFactory
{
    /** @var CacheFactory&MockInterface $cache */
    $cache = Mockery::mock(CacheFactory::class);

    foreach ($stores as $name => $store) {
        $store instanceof Throwable
            ? $cache->shouldReceive('store')->with($name)->andThrow($store)
            : $cache->shouldReceive('store')->with($name)->andReturn(new Repository($store));
    }

    return $cache;
}

/**
 * A store holding no key, as the probe asks for one.
 *
 * @template TStore of Store
 *
 * @param  class-string<TStore>  $class
 * @return TStore&MockInterface
 */
function emptyStore(string $class): Store
{
    /** @var TStore&MockInterface $store */
    $store = Mockery::mock($class);
    $store->shouldReceive('get')->with('mcp-ops:health-probe')->andReturnNull();

    return $store;
}

/**
 * getStats() of one Memcached server.
 *
 * @return array<string, int>
 */
function memcachedServer(int $pid = 1, int $uptime = 3_600, int $bytes = 1_000, int $hits = 30, int $misses = 10): array
{
    return ['pid' => $pid, 'uptime' => $uptime, 'curr_connections' => 4, 'curr_items' => 50, 'bytes' => $bytes, 'limit_maxbytes' => 67_108_864, 'evictions' => 2, 'get_hits' => $hits, 'get_misses' => $misses];
}

function queueConnection(string $queue, int $pending, int $delayed, int $reserved, int|float|null $oldestPending): Queue
{
    /** @var Queue&MockInterface $connection */
    $connection = Mockery::mock(Queue::class);
    $connection->shouldReceive('size')->with($queue)->andReturn($pending + $delayed + $reserved);
    $connection->shouldReceive('pendingSize')->with($queue)->andReturn($pending);
    $connection->shouldReceive('delayedSize')->with($queue)->andReturn($delayed);
    $connection->shouldReceive('reservedSize')->with($queue)->andReturn($reserved);
    $connection->shouldReceive('creationTimeOfOldestPendingJob')->with($queue)->andReturn($oldestPending);

    return $connection;
}

/**
 * opcache_get_status(false) of a running OPcache.
 *
 * @return array<string, mixed>
 */
function opcacheStatus(): array
{
    return [
        'opcache_enabled' => true,
        'cache_full' => false,
        'restart_pending' => false,
        'memory_usage' => ['used_memory' => 52_428_800, 'free_memory' => 81_788_928, 'wasted_memory' => 0, 'current_wasted_percentage' => 0.0],
        'opcache_statistics' => ['num_cached_scripts' => 4_210, 'hits' => 987_654, 'misses' => 4_210, 'opcache_hit_rate' => 99.57562],
    ];
}

it('tells the meta of the answer', function (): void {
    expect(readHealth()->meta)->toEqual(new HealthMetaDto(process: 'cli', processStartedAt: '2026-11-05 09:30:00', checkedAt: '2026-11-05 12:00:00', timezone: 'UTC', masks: ['secrets', 'emails'], customMasks: 1));
});

it('tells the application', function (): void {
    config(['app.debug' => true]);

    expect(readHealth(release: 'v5.6.1')->application)->toHaveProperties([
        'environment' => 'testing',
        'release' => 'v5.6.1',
        'debug' => true,
        'laravelVersion' => app()->version(),
        'phpVersion' => PHP_VERSION,
        'maintenance' => false,
        'configCached' => false,
        'routesCached' => false,
        'eventsCached' => false,
        'error' => null,
    ]);
});

it('tells no release without one', function (): void {
    expect(readHealth()->application->release)->toBeNull();
});

it('masks the release like any text it sends', function (): void {
    expect(readHealth(release: 'v5.6.1 deployed by ops@example.com')->application->release)->toBe('v5.6.1 deployed by [email]');
});

it('tells the caches the application booted with', function (): void {
    // The application remembers on its first look whether it booted from a cache file.
    app()->instance('config_loaded_from_cache', true);
    app()->instance('routes.cached', true);
    app()->instance('events.cached', true);
    File::put($this->directory.'/2b1f.php', '<?php');
    config(['view.compiled' => $this->directory]);

    expect(readHealth()->application)->toHaveProperties(['configCached' => true, 'routesCached' => true, 'eventsCached' => true, 'viewsCached' => true]);
});

it('counts views as cached only once view.compiled holds PHP files', function (mixed $compiled): void {
    File::put($this->directory.'/.gitignore', '*');
    config(['view.compiled' => $compiled === 'directory' ? $this->directory : $compiled]);

    expect(readHealth()->application->viewsCached)->toBeFalse();
})->with([
    'a directory without them' => 'directory',
    'a directory that realpath() did not find' => false,
]);

it('tells maintenance mode', function (): void {
    $this->mock(MaintenanceMode::class)->shouldReceive('active')->andReturnTrue();

    expect(readHealth()->application)->toHaveProperties(['maintenance' => true, 'error' => null]);
});

it('keeps the application when the maintenance driver fails', function (): void {
    $this->mock(MaintenanceMode::class)->shouldReceive('active')->andThrow(new RuntimeException('Connection refused [tcp://10.0.0.5:6379]'));

    expect(readHealth()->application)->toHaveProperties(['environment' => 'testing', 'maintenance' => null, 'error' => RuntimeException::class]);
});

it('warns about what it read', function (): void {
    $health = readHealth(
        queueConnections: ['redis' => queueConnection('tracking', pending: 1, delayed: 0, reserved: 0, oldestPending: CarbonImmutable::now()->subMinutes(11)->getTimestamp())],
        queues: [new MonitoredQueue('redis', 'tracking')],
        opcacheStatus: static fn (bool $includeScripts): array => ['cache_full' => true] + opcacheStatus(),
    );

    expect($health->warnings)->toBe([
        'OPcache is full, so scripts that do not fit run uncached and are compiled again on every request. Raise opcache.memory_consumption or opcache.max_accelerated_files.',
        'Queue redis:tracking: its oldest pending job has waited longer than mcp-ops.health.queue_wait_seconds allows, so its workers fall behind or none are running.',
    ]);
});

it('tells the thresholds of the warnings in the note', function (): void {
    expect(readHealth(diskFreePercent: 15, queueWaitSeconds: 900)->note)->toContain('less than 15% of the disk free', 'has waited more than 900 seconds');
});

it('tells the space of the disk the storage sits on', function (): void {
    $disk = readHealth()->disk;

    // Tests running in parallel write to the same disk meanwhile.
    expect($disk->freeBytes)->toEqualWithDelta(disk_free_space(storage_path()), 100 * 1024 ** 2)
        ->and($disk->totalBytes)->toBe((int) disk_total_space(storage_path()))
        ->and($disk->totalBytes)->toBeGreaterThan(0);
});

it('leaves the space out while the storage directory is not there', function (): void {
    app()->useStoragePath($this->directory.'/missing');

    expect(readHealth()->disk)->toHaveProperties(['freeBytes' => null, 'totalBytes' => null]);
});

it('tells what the files of each log source take on disk, the gzipped ones compressed', function (): void {
    config(['mcp-ops.sources' => [
        'laravel' => ['format' => 'monolog', 'path' => $this->directory.'/laravel.log', 'rotation' => 'daily'],
        'horizon' => ['format' => 'console', 'path' => $this->directory.'/horizon.log', 'backups' => 2],
        'server' => ['format' => 'caddy', 'path' => $this->directory.'/server.log', 'rotation' => 'caddy'],
        'cron' => ['format' => 'console', 'path' => $this->directory.'/cron.log'],
    ]]);
    File::put($this->directory.'/laravel-2026-11-04.log', str_repeat('a', 100));
    File::put($this->directory.'/laravel-2026-11-05.log', str_repeat('a', 50));
    File::put($this->directory.'/horizon.log', str_repeat('a', 7));
    File::put($this->directory.'/horizon.log.1.gz', (string) gzencode(str_repeat('a', 1_000)));
    File::put($this->directory.'/horizon.log.2', str_repeat('a', 3));
    File::put($this->directory.'/server.log', str_repeat('a', 5));
    File::put($this->directory.'/server-2026-11-04T08-00-00.000-size.log.gz', (string) gzencode(str_repeat('a', 1_000)));
    $gzipped = strlen((string) gzencode(str_repeat('a', 1_000)));

    expect(readHealth()->disk->logs)->toEqual([
        new LogFilesDto('laravel', files: 2, bytes: 150),
        new LogFilesDto('horizon', files: 3, bytes: 10 + $gzipped),
        new LogFilesDto('server', files: 2, bytes: 5 + $gzipped),
        new LogFilesDto('cron', files: 0, bytes: 0),
    ]);
});

it('reads INFO of the server of a redis store', function (): void {
    $store = emptyStore(RedisStore::class);
    $store->shouldReceive('connection')->andReturn(redisConnection(redisInfo()));
    config(['cache.stores.redis' => ['driver' => 'redis', 'connection' => 'cache']]);

    expect(readHealth(cacheStores: ['redis'], cache: cacheWith(['redis' => $store]))->cache)
        ->toEqual([new CacheStoreHealthDto('redis', driver: 'redis', latencyMs: 0, stats: redisStats(), error: null)]);
});

it('reads INFO as Predis answers it, by section', function (): void {
    $info = [
        'Server' => ['redis_version' => '7.4.2', 'uptime_in_seconds' => 86_400],
        'Clients' => ['connected_clients' => 12],
        'Memory' => ['used_memory' => 4_194_304, 'maxmemory' => 268_435_456, 'maxmemory_policy' => 'allkeys-lru'],
        'Stats' => ['evicted_keys' => 3, 'keyspace_hits' => 900, 'keyspace_misses' => 300],
    ];

    expect(readRedisStats($info))->toEqual(redisStats());
});

it('rounds the hit ratio', function (): void {
    expect(readRedisStats(redisInfo(['keyspace_hits' => '2', 'keyspace_misses' => '1'])))->toHaveProperty('hitRatio', 0.6667);
});

it('leaves out what Redis does not tell', function (mixed $info): void {
    expect(readRedisStats($info, keys: false))->toEqual(new ServerStatsDto(null, null, null, null, null, null, null, null));
})->with([
    'no fields' => [[]],
    'no list' => [false],
    'no numbers' => [['used_memory' => 'n/a', 'keyspace_hits' => 'n/a', 'keyspace_misses' => 'n/a']],
    'no policy as text' => [['maxmemory_policy' => 1]],
]);

it('tells no limit and no hit ratio before the first lookup', function (): void {
    expect(readRedisStats(redisInfo(['maxmemory' => '0', 'keyspace_hits' => '0', 'keyspace_misses' => '0'])))->toHaveProperties(['maxMemory' => null, 'hitRatio' => null]);
});

it('counts the hit ratio with only hits or only misses told', function (string $missing, float $hitRatio): void {
    $info = redisInfo();
    unset($info[$missing]);

    expect(readRedisStats($info))->toHaveProperty('hitRatio', $hitRatio);
})->with([
    'no misses' => ['keyspace_misses', 1.0],
    'no hits' => ['keyspace_hits', 0.0],
]);

it('reads a key of a cache store and tells how long that took', function (): void {
    config(['cache.stores.array' => ['driver' => 'array']]);

    expect(readHealth(cacheStores: ['array'])->cache)->toEqual([new CacheStoreHealthDto('array', driver: 'array', latencyMs: 0, stats: null, error: null)]);
});

it('times the read of the key', function (): void {
    /** @var Store&MockInterface $store */
    $store = Mockery::mock(Store::class);
    $store->shouldReceive('get')->with('mcp-ops:health-probe')->andReturnUsing(function (): null {
        $this->travel(25)->milliseconds();

        return null;
    });

    expect(readHealth(cacheStores: ['dynamodb'], cache: cacheWith(['dynamodb' => $store]))->cache[0]->latencyMs)->toBe(25);
});

it('sums the stats of the memcached servers that answer', function (): void {
    $store = emptyStore(MemcachedStore::class);
    $store->shouldReceive('getMemcached->getStats')->andReturn([
        'cache-1:11211' => memcachedServer(uptime: 7_200, bytes: 1_000, hits: 30, misses: 10),
        'cache-2:11211' => memcachedServer(uptime: 3_600, bytes: 500, hits: 15, misses: 5),
        'cache-3:11211' => memcachedServer(pid: -1, uptime: 0, bytes: 9_999),
    ]);

    expect(readHealth(cacheStores: ['memcached'], cache: cacheWith(['memcached' => $store]))->cache[0]->stats)
        ->toEqual(new ServerStatsDto(usedMemory: 1_500, maxMemory: 134_217_728, maxMemoryPolicy: null, evictedKeys: 4, hitRatio: 0.75, clients: 8, uptimeSeconds: 3_600, keys: 100));
});

it('tells no stats while no memcached server answers', function (mixed $servers): void {
    $store = emptyStore(MemcachedStore::class);
    $store->shouldReceive('getMemcached->getStats')->andReturn($servers);

    expect(readHealth(cacheStores: ['memcached'], cache: cacheWith(['memcached' => $store]))->cache[0])->toHaveProperties(['latencyMs' => 0, 'stats' => null, 'error' => null]);
})->with([
    'a server that is down' => [['cache-1:11211' => memcachedServer(pid: -1)]],
    'a server without a process' => [['cache-1:11211' => memcachedServer(pid: 0)]],
    'no answer' => [false],
    'a server without stats' => [['cache-1:11211' => false]],
]);

it('counts a stat a memcached server leaves out as none', function (): void {
    $store = emptyStore(MemcachedStore::class);
    $store->shouldReceive('getMemcached->getStats')->andReturn([
        'cache-1:11211' => memcachedServer(uptime: 7_200),
        'cache-2:11211' => array_diff_key(memcachedServer(), ['uptime' => true, 'evictions' => true]),
    ]);

    expect(readHealth(cacheStores: ['memcached'], cache: cacheWith(['memcached' => $store]))->cache[0]->stats)
        ->toHaveProperties(['evictedKeys' => 2, 'uptimeSeconds' => 0]);
});

it('counts the files of a file store', function (): void {
    config(['cache.stores.file' => ['driver' => 'file', 'path' => $this->directory.'/cache']]);
    File::ensureDirectoryExists($this->directory.'/cache/ab/cd');
    File::ensureDirectoryExists($this->directory.'/cache/ef');
    File::put($this->directory.'/cache/ab/cd/one', str_repeat('a', 10));
    File::put($this->directory.'/cache/ab/cd/two', str_repeat('a', 5));
    File::put($this->directory.'/cache/three', str_repeat('a', 1));

    expect(readHealth(cacheStores: ['file'])->cache[0]->stats)->toEqual(new FileCacheStatsDto(files: 3, bytes: 16, incomplete: false));
});

it('stops counting the files of a file store at the limit', function (): void {
    config(['cache.stores.file' => ['driver' => 'file', 'path' => $this->directory.'/cache']]);
    File::ensureDirectoryExists($this->directory.'/cache');

    foreach (['one', 'two', 'three'] as $file) {
        File::put($this->directory.'/cache/'.$file, str_repeat('a', 10));
    }

    expect(readHealth(cacheStores: ['file'], cacheFiles: 2)->cache[0]->stats)->toEqual(new FileCacheStatsDto(files: 2, bytes: 20, incomplete: true));
});

it('counts no files of a file store nothing was cached in yet', function (): void {
    config(['cache.stores.file' => ['driver' => 'file', 'path' => $this->directory.'/missing']]);

    expect(readHealth(cacheStores: ['file'])->cache[0]->stats)->toEqual(new FileCacheStatsDto(files: 0, bytes: 0, incomplete: false));
});

it('keeps the other stores when one fails, without the message of its exception', function (): void {
    /** @var FileStore&MockInterface $broken */
    $broken = Mockery::mock(FileStore::class);
    $broken->shouldReceive('get')->andThrow(new RuntimeException('Connection refused [tcp://redis.internal:6379]'));
    config(['cache.stores.redis' => ['driver' => 'redis', 'connection' => 'cache']]);

    $health = readHealth(cacheStores: ['redis', 'missing', 'array'], cache: cacheWith([
        'redis' => $broken,
        'missing' => new InvalidArgumentException('Cache store [missing] is not defined.'),
        'array' => emptyStore(Store::class),
    ]));

    expect($health->cache)->toEqual([
        new CacheStoreHealthDto('redis', driver: 'redis', latencyMs: null, stats: null, error: RuntimeException::class),
        new CacheStoreHealthDto('missing', driver: null, latencyMs: null, stats: null, error: InvalidArgumentException::class),
        new CacheStoreHealthDto('array', driver: 'array', latencyMs: 0, stats: null, error: null),
    ])->and(json_encode($health, JSON_THROW_ON_ERROR))->not->toContain('redis.internal');
});

it('tells OPcache off', function (): void {
    expect(readHealth()->opcache)->toEqual(new OpcacheHealthDto(enabled: false, full: null, validatesTimestamps: null, usedMemory: null, freeMemory: null, hitRate: null, scripts: null, error: null));
});

it('reads the status of OPcache without its scripts', function (): void {
    $status = opcacheStatus();

    expect(readHealth(opcacheStatus: static fn (bool $includeScripts): array => $includeScripts ? [] : $status)->opcache)
        ->toEqual(new OpcacheHealthDto(enabled: true, full: false, validatesTimestamps: true, usedMemory: 52_428_800, freeMemory: 81_788_928, hitRate: 99.58, scripts: 4_210, error: null));
});

it('reads a hit rate OPcache tells as a numeric string', function (): void {
    $status = ['opcache_statistics' => ['opcache_hit_rate' => '99.57562']] + opcacheStatus();

    expect(readHealth(opcacheStatus: static fn (bool $includeScripts): array => $status)->opcache->hitRate)->toBe(99.58);
});

it('leaves out the used memory OPcache tells below zero', function (int $usedMemory): void {
    $status = ['memory_usage' => ['used_memory' => $usedMemory, 'free_memory' => 174_222_744, 'wasted_memory' => 0, 'current_wasted_percentage' => 0.0]] + opcacheStatus();

    expect(readHealth(opcacheStatus: static fn (bool $includeScripts): array => $status)->opcache)
        ->toEqual(new OpcacheHealthDto(enabled: true, full: false, validatesTimestamps: true, usedMemory: null, freeMemory: 174_222_744, hitRate: 99.58, scripts: 4_210, error: null));
})->with([-174_222_744, -1]);

it('keeps a used memory of zero', function (): void {
    $status = ['memory_usage' => ['used_memory' => 0, 'free_memory' => 134_217_728, 'wasted_memory' => 0, 'current_wasted_percentage' => 0.0]] + opcacheStatus();

    expect(readHealth(opcacheStatus: static fn (bool $includeScripts): array => $status)->opcache->usedMemory)->toBe(0);
});

it('tells OPcache full', function (): void {
    $status = ['cache_full' => true] + opcacheStatus();

    expect(readHealth(opcacheStatus: static fn (bool $includeScripts): array => $status)->opcache->full)->toBeTrue();
});

it('leaves out what the status of OPcache does not tell', function (): void {
    expect(readHealth(opcacheStatus: static fn (bool $includeScripts): array => ['memory_usage' => 'n/a', 'opcache_statistics' => ['opcache_hit_rate' => 'n/a']])->opcache)
        ->toEqual(new OpcacheHealthDto(enabled: false, full: false, validatesTimestamps: true, usedMemory: null, freeMemory: null, hitRate: null, scripts: null, error: null));
});

it('keeps the answer when the status of OPcache is refused', function (): void {
    $refused = static fn (bool $includeScripts): never => throw new ErrorException('Zend OPcache API is restricted by "restrict_api" configuration directive');

    expect(readHealth(opcacheStatus: $refused)->opcache)->toEqual(new OpcacheHealthDto(null, null, null, null, null, null, null, ErrorException::class));
});

it('tells whether OPcache checks the files of cached scripts for changes', function (string $setting, bool $validates): void {
    ini_set('opcache.validate_timestamps', $setting);
    $status = opcacheStatus();

    expect(readHealth(opcacheStatus: static fn (bool $includeScripts): array => $status)->opcache->validatesTimestamps)->toBe($validates);
})->with([
    'on' => ['1', true],
    'off' => ['0', false],
]);

it('counts the jobs of each queue', function (): void {
    $health = readHealth(
        queueConnections: ['redis' => queueConnection('tracking', pending: 5, delayed: 2, reserved: 1, oldestPending: CarbonImmutable::now()->subMinutes(3)->getTimestamp())],
        queues: [new MonitoredQueue('redis', 'tracking')],
    );

    expect($health->queues)->toEqual([new QueueHealthDto('redis', 'tracking', size: 8, pending: 5, delayed: 2, reserved: 1, oldestPendingSeconds: 180, error: null)]);
});

it('tells how long the oldest job waited only when the queue has one', function (int|float|null $createdAt, ?int $seconds): void {
    $health = readHealth(queueConnections: ['redis' => queueConnection('mails', 0, 0, 0, $createdAt)], queues: [new MonitoredQueue('redis', 'mails')]);

    expect($health->queues[0]->oldestPendingSeconds)->toBe($seconds);
})->with([
    'none' => [null, null],
    'pushed by a server whose clock runs ahead' => [CarbonImmutable::parse('2026-11-05 12:00:30')->getTimestamp(), 0],
    'pushed at a fraction of a second' => [CarbonImmutable::parse('2026-11-05 11:57:00')->getTimestamp() + 0.5, 180],
]);

it('keeps the other queues when one fails', function (): void {
    $health = readHealth(
        queueConnections: [
            'sqs' => new InvalidArgumentException('The [sqs] queue connection has not been configured.'),
            'redis' => queueConnection('syp', 1, 0, 0, null),
        ],
        queues: [new MonitoredQueue('sqs', 'reports'), new MonitoredQueue('redis', 'syp')],
    );

    expect($health->queues[0])->toEqual(new QueueHealthDto('sqs', 'reports', null, null, null, null, null, InvalidArgumentException::class))
        ->and($health->queues[1]->size)->toBe(1);
});

it('keeps the queue when counting it fails', function (): void {
    /** @var Queue&MockInterface $connection */
    $connection = Mockery::mock(Queue::class);
    $connection->shouldReceive('creationTimeOfOldestPendingJob')->andReturnNull();
    $connection->shouldReceive('size')->andThrow(new RuntimeException('Connection refused'));

    expect(readHealth(queueConnections: ['redis' => $connection], queues: [new MonitoredQueue('redis', 'tracking')])->queues[0]->error)->toBe(RuntimeException::class);
});

it('tells the files of each deploy step that have not run and warns about them, a failing step with its error alone', function (): void {
    useDeployDatabase();
    File::put($this->directory.'/2026_add_region.php', '<?php');

    $health = readHealth(deploySteps: [
        new DeployStep('operations', 'operations', 'operation', [$this->directory], 'missing'),
        new DeployStep('migrations', 'migrations', 'migration', [$this->directory]),
    ]);

    expect($health->deploySteps)->toEqual([
        new DeployStepHealthDto('operations', null, null, null, null, InvalidArgumentException::class),
        new DeployStepHealthDto('migrations', 1, ['2026_add_region'], 0, 0, error: null),
    ])->and($health->warnings)->toBe(['Deploy step migrations: 1 file has not run, so the code may expect what is not there yet. Run the step again and read its output.']);
});

it('tells how many pending files it names in the note', function (): void {
    expect(readHealth()->note)->toContain('pendingNames holds the first 20 of them');
});
