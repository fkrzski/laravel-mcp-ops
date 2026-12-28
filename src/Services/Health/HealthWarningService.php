<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Health;

use Fkrzski\LaravelMcpOps\Dto\Health\ApplicationHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\CacheStoreHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\DeployStepHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\DiskHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\OpcacheHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\QueueHealthDto;
use Fkrzski\LaravelMcpOps\Dto\Health\ServerStatsDto;
use Fkrzski\LaravelMcpOps\Support\Health\HealthConfig;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Foundation\Application;

/**
 * What in the answer of the health tool needs attention, each named without a value of the config but a store, a queue, a deploy step or a driver.
 */
final readonly class HealthWarningService
{
    private const string DEBUG = 'Debug mode is on in production, so error pages show stack traces and exception messages to every visitor. Set APP_DEBUG to false.';

    private const string APP_URL = 'APP_URL does not use https in production, so the links the application builds outside a request, such as in a mail sent from a queue, point to http. Set APP_URL to the https address of the application.';

    private const string SYNC_QUEUE = 'The default queue connection uses the sync driver in production, so every job runs inside the request or command that dispatches it instead of on a worker. Point QUEUE_CONNECTION at a connection your workers process.';

    private const string MAILER = 'The default mailer uses the %s transport in production, so no mail reaches its recipients. Point MAIL_MAILER at a mailer that delivers mail.';

    private const string ARRAY_CACHE = 'The default cache store uses the array driver in production, so what it caches stays in the memory of one process, where no other process sees it and a restart drops it. Point CACHE_STORE at a store every process shares.';

    private const string DISK = 'The disk storage_path() sits on has less free space than mcp-ops.health.disk_free_percent asks for, and writing logs, cache files and uploads fails once it is full. Free some space or grow the disk.';

    private const string NO_EVICTION = 'Cache store %s: its Redis server has a memory limit and evicts no keys (maxmemory-policy noeviction), so every write fails once the limit is reached. Raise maxmemory, or pick an eviction policy such as allkeys-lru for a server that only caches.';

    private const string OPCACHE_FULL = 'OPcache is full, so scripts that do not fit run uncached and are compiled again on every request. Raise opcache.memory_consumption or opcache.max_accelerated_files.';

    private const string TIMESTAMPS = 'OPcache checks the files of cached scripts for changes in production, which costs a look at the file system on every include. Set opcache.validate_timestamps to 0 and restart PHP on deploy.';

    private const string QUEUE_WAIT = 'Queue %s: its oldest pending job has waited longer than mcp-ops.health.queue_wait_seconds allows, so its workers fall behind or none are running.';

    private const string DEPLOY_STEP = 'Deploy step %s: %d %s not run, so the code may expect what is not there yet. Run the step again and read its output.';

    public function __construct(
        private Application $app,
        private ConfigRepository $config,
        private HealthConfig $healthConfig,
    ) {}

    /**
     * In the order of the parts of the answer.
     *
     * @param  list<CacheStoreHealthDto>  $cache
     * @param  list<QueueHealthDto>  $queues
     * @param  list<DeployStepHealthDto>  $deploySteps
     * @return list<string>
     */
    public function warnings(ApplicationHealthDto $application, DiskHealthDto $disk, array $cache, OpcacheHealthDto $opcache, array $queues, array $deploySteps = []): array
    {
        $production = $this->app->isProduction();
        $warnings = $production ? $this->productionWarnings($application) : [];

        if ($disk->freeBytes !== null && $disk->totalBytes !== null && $disk->freeBytes * 100 < $disk->totalBytes * $this->healthConfig->diskFreePercent) {
            $warnings[] = self::DISK;
        }

        foreach ($cache as $store) {
            if ($store->stats instanceof ServerStatsDto && $store->stats->maxMemory !== null && $store->stats->maxMemoryPolicy === 'noeviction') {
                $warnings[] = sprintf(self::NO_EVICTION, $store->store);
            }
        }

        if ($opcache->full === true) {
            $warnings[] = self::OPCACHE_FULL;
        }

        if ($production && $opcache->validatesTimestamps === true) {
            $warnings[] = self::TIMESTAMPS;
        }

        foreach ($queues as $queue) {
            if ($queue->oldestPendingSeconds !== null && $queue->oldestPendingSeconds > $this->healthConfig->queueWaitSeconds) {
                $warnings[] = sprintf(self::QUEUE_WAIT, $queue->connection.':'.$queue->queue);
            }
        }

        foreach ($deploySteps as $deployStep) {
            if ($deployStep->pending > 0) {
                $warnings[] = sprintf(self::DEPLOY_STEP, $deployStep->step, $deployStep->pending, $deployStep->pending === 1 ? 'file has' : 'files have');
            }
        }

        return $warnings;
    }

    /**
     * @return list<string>
     */
    private function productionWarnings(ApplicationHealthDto $application): array
    {
        $warnings = [];

        if ($application->debug) {
            $warnings[] = self::DEBUG;
        }

        $url = $this->config->get('app.url');

        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            $warnings[] = self::APP_URL;
        }

        if ($this->defaultDriver('queue', 'connections', 'driver') === 'sync') {
            $warnings[] = self::SYNC_QUEUE;
        }

        $transport = $this->defaultDriver('mail', 'mailers', 'transport');

        if (in_array($transport, ['log', 'array'], true)) {
            $warnings[] = sprintf(self::MAILER, $transport);
        }

        if ($this->defaultDriver('cache', 'stores', 'driver') === 'array') {
            $warnings[] = self::ARRAY_CACHE;
        }

        return $warnings;
    }

    private function defaultDriver(string $config, string $entries, string $key): mixed
    {
        return data_get($this->config->get($config.'.'.$entries), [$this->config->get($config.'.default'), $key]);
    }
}
