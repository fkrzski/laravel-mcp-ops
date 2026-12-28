<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Health;

use Carbon\CarbonImmutable;
use Closure;
use FilesystemIterator;
use Fkrzski\LaravelMcpOps\Dto\Health\ApplicationHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\CacheStoreHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\DiskHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\FileCacheStatsDto;
use Fkrzski\LaravelMcpOps\Dto\Health\HealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\HealthMetaDto;
use Fkrzski\LaravelMcpOps\Dto\Health\LogFilesDto;
use Fkrzski\LaravelMcpOps\Dto\Health\OpcacheHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\QueueHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\ServerStatsDto;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Support\Health\HealthConfig;
use Fkrzski\LaravelMcpOps\Support\Logs\LogSources;
use Fkrzski\LaravelMcpOps\ValueObjects\Health\MonitoredQueue;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\MemcachedStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Foundation\Application;
use Illuminate\Redis\Connections\Connection;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

final readonly class HealthService
{
    /** A key no application stores, so reading it changes nothing. */
    private const string PROBE_KEY = 'mcp-ops:health-probe';

    private const string NOTE = 'The state of this application as the PHP process that answered this call sees it (meta.process), such as a worker of the web server: debug and opcache describe that process, while the scheduler and the queue workers run in the CLI, which has an OPcache of its own and can run on another config. Sizes and memory are in bytes. application tells whether the config, routes, events and views are cached; maintenance is null when the maintenance driver failed to answer. application.release is the version the application names itself, null without one. meta.processStartedAt is when the application booted in the process that answered: once per worker under Octane, which also restarts a worker after its max requests, and on every request under PHP-FPM, so the release that runs was deployed no later than then. disk tells the free and total space of the filesystem storage_path() sits on and what the files of each log source take. cache reads a key no application stores from each store, straight from the store and without writing, and tells how many ms that took. stats are what the backend tells: INFO of the server of a redis store, where stores on one server share every number but keys, the keys in the database of their connection; the stats summed over the servers of a memcached store that answer; the files in the directory of a file store, up to %d of them. maxMemory is null without a limit, maxMemoryPolicy tells which keys Redis evicts once it reaches it, and hitRatio, of the key lookups since the server started, is null before any. A memcached store hides a server that is down, so its stats are null then instead of an error. opcache.hitRate is a percentage, full means scripts that do not fit run uncached, validatesTimestamps that it checks the file of a cached script for changes, and usedMemory is null when PHP tells it below zero, as it can in a thread of a ZTS build such as FrankenPHP. queues counts the pending, delayed and reserved jobs of each queue, size being all of them, and how many seconds the oldest pending job has waited. deploySteps lists the steps of the deploy, such as the migrations, whose table records each file that ran: pending counts the files it does not record, so the code may expect what is not there yet, and pendingNames holds the first %d of them. A file that runs on a queue is pending until its job has run. skipped files decline to run and everyRun files run on every deploy and are never recorded, so neither is pending. A part that could not be read leaves its numbers null and names in error the class of the exception it failed with; the message is left out, as it can name the hosts and credentials of the config. warnings lists what needs attention: debug mode, an APP_URL without https and a default queue connection of the sync driver, mailer of the log or array transport or cache store of the array driver, each in production; less than %d%% of the disk free; a Redis server with a memory limit that evicts no keys; OPcache full, or validating timestamps in production; a queue whose oldest pending job has waited more than %d seconds; and a deploy step with pending files. A warning names a store, a queue, a deploy step or a driver, never another value of the config.';

    /**
     * @param  Closure(bool): (array<array-key, mixed>|false)  $opcacheStatus  opcache_get_status(), of the process that answers.
     * @param  CarbonImmutable  $processStartedAt  When the application booted in the process that answers.
     */
    public function __construct(
        private Application $app,
        private ConfigRepository $config,
        private CacheFactory $cache,
        private QueueFactory $queue,
        private LogSources $sources,
        private LogRedactionService $logRedactionService,
        private HealthConfig $healthConfig,
        private HealthWarningService $healthWarningService,
        private DeployStepService $deployStepService,
        private Closure $opcacheStatus,
        private CarbonImmutable $processStartedAt,
    ) {}

    public function health(): HealthDto
    {
        $application = $this->application();
        $disk = $this->disk();
        $cache = array_map($this->cacheStore(...), $this->healthConfig->cacheStores);
        $opcache = $this->opcache();
        $queues = array_map($this->queue(...), $this->healthConfig->queues);
        $deploySteps = array_map($this->deployStepService->read(...), $this->healthConfig->deploySteps);

        return new HealthDto(
            meta: new HealthMetaDto(
                ...$this->logRedactionService->maskMeta(),
                process: PHP_SAPI,
                processStartedAt: $this->processStartedAt->format('Y-m-d H:i:s'),
                checkedAt: CarbonImmutable::now()->format('Y-m-d H:i:s'),
                timezone: date_default_timezone_get(),
            ),
            warnings: $this->healthWarningService->warnings($application, $disk, $cache, $opcache, $queues, $deploySteps),
            application: $application,
            disk: $disk,
            cache: $cache,
            opcache: $opcache,
            queues: $queues,
            deploySteps: $deploySteps,
            note: sprintf(self::NOTE, $this->healthConfig->cacheFiles, DeployStepService::MAX_NAMES, $this->healthConfig->diskFreePercent, $this->healthConfig->queueWaitSeconds),
        );
    }

    private function application(): ApplicationHealthDto
    {
        // The cache driver of maintenance mode reads a cache store, which can be down.
        try {
            $maintenance = $this->app->isDownForMaintenance();
            $error = null;
        } catch (Throwable $throwable) {
            $maintenance = null;
            $error = $throwable::class;
        }

        $compiledViews = $this->config->get('view.compiled');
        $release = $this->healthConfig->release;

        return new ApplicationHealthDto(
            environment: $this->app->environment(),
            release: $release === null ? null : $this->logRedactionService->redact($release),
            debug: $this->config->boolean('app.debug'),
            laravelVersion: $this->app->version(),
            phpVersion: PHP_VERSION,
            maintenance: $maintenance,
            configCached: $this->app->configurationIsCached(),
            routesCached: $this->app->routesAreCached(),
            eventsCached: $this->app->eventsAreCached(),
            viewsCached: is_string($compiledViews) && (glob($compiledViews.'/*.php') ?: []) !== [],
            error: $error,
        );
    }

    private function disk(): DiskHealthDto
    {
        $storage = $this->app->storagePath();
        // disk_free_space() warns about a directory that is not there instead of answering.
        $exists = is_dir($storage);

        return new DiskHealthDto(
            freeBytes: $exists ? (int) disk_free_space($storage) : null,
            totalBytes: $exists ? (int) disk_total_space($storage) : null,
            logs: array_map($this->logFiles(...), $this->sources->all()),
        );
    }

    private function logFiles(LogSource $source): LogFilesDto
    {
        $files = $source->existingFiles();

        return new LogFilesDto(
            source: $source->name,
            files: count($files),
            bytes: array_sum(array_map(static fn (string $file): int => new SplFileInfo($source->filePath($file))->getSize(), $files)),
        );
    }

    private function redisStats(Connection $connection): ServerStatsDto
    {
        $info = $this->flatInfo($connection->command('info'));
        $keys = $connection->command('dbsize');
        $hits = self::integer($info, 'keyspace_hits') ?? 0;
        $maxMemory = self::integer($info, 'maxmemory');
        $maxMemoryPolicy = $info['maxmemory_policy'] ?? null;

        return new ServerStatsDto(
            usedMemory: self::integer($info, 'used_memory'),
            // Redis tells no limit as 0.
            maxMemory: $maxMemory === 0 ? null : $maxMemory,
            maxMemoryPolicy: is_string($maxMemoryPolicy) ? $maxMemoryPolicy : null,
            evictedKeys: self::integer($info, 'evicted_keys'),
            hitRatio: $this->ratio($hits, $hits + (self::integer($info, 'keyspace_misses') ?? 0)),
            clients: self::integer($info, 'connected_clients'),
            uptimeSeconds: self::integer($info, 'uptime_in_seconds'),
            keys: is_int($keys) ? $keys : null,
        );
    }

    /**
     * phpredis answers INFO with one list of fields, Predis with a list per section.
     *
     * @return array<array-key, mixed>
     */
    private function flatInfo(mixed $info): array
    {
        $fields = [];

        foreach (is_array($info) ? $info : [] as $field => $value) {
            if (is_array($value)) {
                $fields += $value;
            } else {
                $fields[$field] = $value;
            }
        }

        return $fields;
    }

    private function cacheStore(string $name): CacheStoreHealthDto
    {
        $driver = $this->config->get('cache.stores.'.$name.'.driver');
        $driver = is_string($driver) ? $driver : null;

        try {
            $store = $this->cache->store($name)->getStore();
            $started = CarbonImmutable::now();
            // Straight from the store, so no cache event reaches the listeners of the application.
            $store->get(self::PROBE_KEY);
            $latencyMs = (int) $started->diffInMilliseconds(CarbonImmutable::now());

            return new CacheStoreHealthDto($name, $driver, $latencyMs, $this->cacheStats($store), error: null);
        } catch (Throwable $throwable) {
            return new CacheStoreHealthDto($name, $driver, latencyMs: null, stats: null, error: $throwable::class);
        }
    }

    private function cacheStats(Store $store): ServerStatsDto|FileCacheStatsDto|null
    {
        return match (true) {
            $store instanceof RedisStore => $this->redisStats($store->connection()),
            $store instanceof MemcachedStore => $this->memcachedStats($store->getMemcached()->getStats()),
            $store instanceof FileStore => $this->fileStats($store->getDirectory()),
            default => null,
        };
    }

    /**
     * Summed over the servers that answer, which Memcached tells by a process ID; the youngest of them tells the uptime.
     */
    private function memcachedStats(mixed $servers): ?ServerStatsDto
    {
        $answering = array_filter(
            is_array($servers) ? $servers : [],
            static fn (mixed $server): bool => is_array($server) && self::integer($server, 'pid') > 0,
        );

        if ($answering === []) {
            return null;
        }

        $total = static fn (string $field): int => array_sum(array_map(static fn (array $server): int => self::integer($server, $field) ?? 0, $answering));
        $hits = $total('get_hits');

        return new ServerStatsDto(
            usedMemory: $total('bytes'),
            maxMemory: $total('limit_maxbytes'),
            maxMemoryPolicy: null,
            evictedKeys: $total('evictions'),
            hitRatio: $this->ratio($hits, $hits + $total('get_misses')),
            clients: $total('curr_connections'),
            uptimeSeconds: min(array_map(static fn (array $server): int => self::integer($server, 'uptime') ?? 0, $answering)),
            keys: $total('curr_items'),
        );
    }

    private function fileStats(string $directory): FileCacheStatsDto
    {
        $files = 0;
        $bytes = 0;

        if (is_dir($directory)) {
            /** @var SplFileInfo $file */
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($files === $this->healthConfig->cacheFiles) {
                    return new FileCacheStatsDto($files, $bytes, incomplete: true);
                }

                $files++;
                $bytes += $file->getSize();
            }
        }

        return new FileCacheStatsDto($files, $bytes, incomplete: false);
    }

    private function opcache(): OpcacheHealthDto
    {
        // opcache.restrict_api answers a script outside its path with a warning.
        try {
            $status = ($this->opcacheStatus)(false);
        } catch (Throwable $throwable) {
            return new OpcacheHealthDto(null, null, null, null, null, null, null, $throwable::class);
        }

        if ($status === false) {
            return new OpcacheHealthDto(false, null, null, null, null, null, null, null);
        }

        $memory = $this->nested($status, 'memory_usage');
        $usedMemory = self::integer($memory, 'used_memory');
        $statistics = $this->nested($status, 'opcache_statistics');
        $hitRate = $statistics['opcache_hit_rate'] ?? null;

        return new OpcacheHealthDto(
            enabled: ($status['opcache_enabled'] ?? false) === true,
            full: ($status['cache_full'] ?? false) === true,
            validatesTimestamps: filter_var(ini_get('opcache.validate_timestamps'), FILTER_VALIDATE_BOOLEAN),
            // A thread of a ZTS build can read opcache.memory_consumption as 0 (php-src GH-22216).
            usedMemory: $usedMemory < 0 ? null : $usedMemory,
            freeMemory: self::integer($memory, 'free_memory'),
            hitRate: is_numeric($hitRate) ? round((float) $hitRate, 2) : null,
            scripts: self::integer($statistics, 'num_cached_scripts'),
            error: null,
        );
    }

    private function queue(MonitoredQueue $monitored): QueueHealthDto
    {
        try {
            $queue = $this->queue->connection($monitored->connection);
            $oldestPending = $queue->creationTimeOfOldestPendingJob($monitored->queue);

            return new QueueHealthDto(
                connection: $monitored->connection,
                queue: $monitored->queue,
                size: $queue->size($monitored->queue),
                pending: $queue->pendingSize($monitored->queue),
                delayed: $queue->delayedSize($monitored->queue),
                reserved: $queue->reservedSize($monitored->queue),
                // The clocks of the servers that push jobs can run ahead of this one.
                oldestPendingSeconds: is_numeric($oldestPending) ? max(0, CarbonImmutable::now()->getTimestamp() - (int) $oldestPending) : null,
                error: null,
            );
        } catch (Throwable $throwable) {
            return new QueueHealthDto($monitored->connection, $monitored->queue, null, null, null, null, null, $throwable::class);
        }
    }

    private function ratio(int $hits, int $lookups): ?float
    {
        return $lookups === 0 ? null : round($hits / $lookups, 4);
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    private static function integer(array $values, string $key): ?int
    {
        $value = $values[$key] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function nested(array $values, string $key): array
    {
        $value = $values[$key] ?? null;

        return is_array($value) ? $value : [];
    }
}
