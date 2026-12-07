<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Health;

use Fkrzski\LaravelMcpOps\ValueObjects\Health\MonitoredQueue;

/**
 * What the health tool reads beyond the application itself, from mcp-ops.health.
 */
final readonly class HealthConfig
{
    /**
     * @param  list<string>  $cacheStores  Stores of cache.stores it reads a key of.
     * @param  list<MonitoredQueue>  $queues  The queues it counts the jobs of.
     * @param  int  $cacheFiles  The most files of a file store it counts.
     * @param  string|null  $release  The version the application names itself, null without one.
     * @param  int  $diskFreePercent  Less free space on the disk than this share of it warns.
     * @param  int  $queueWaitSeconds  An oldest pending job that has waited longer than this warns.
     */
    public function __construct(
        public array $cacheStores,
        public array $queues,
        public int $cacheFiles,
        public ?string $release,
        public int $diskFreePercent,
        public int $queueWaitSeconds,
    ) {}
}
