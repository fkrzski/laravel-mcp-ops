<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Health;

final readonly class CacheStoreHealthDto
{
    /**
     * @param  string|null  $driver  Of cache.stores; null for a store the config does not name a driver of.
     * @param  int|null  $latencyMs  How long reading a key the store does not hold took; null when it failed.
     * @param  ServerStatsDto|FileCacheStatsDto|null  $stats  For the redis, memcached and file drivers alone; null for a Memcached store none of whose servers answers.
     * @param  string|null  $error  The class of the exception reading the store failed with.
     */
    public function __construct(
        public string $store,
        public ?string $driver,
        public ?int $latencyMs,
        public ServerStatsDto|FileCacheStatsDto|null $stats,
        public ?string $error,
    ) {}
}
