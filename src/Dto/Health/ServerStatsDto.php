<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Health;

/**
 * What a Redis or Memcached server tells about itself; a number the server leaves out is null.
 */
final readonly class ServerStatsDto
{
    /**
     * @param  int|null  $maxMemory  Null without a limit.
     * @param  string|null  $maxMemoryPolicy  Redis: which keys it evicts once it reaches maxMemory, such as allkeys-lru, or noeviction for none; null for Memcached, which tells no policy.
     * @param  float|null  $hitRatio  Of the key lookups since the server started, from 0 to 1; null before any.
     * @param  int|null  $keys  Redis: in the database of the connection of the store, the one number stores on the same server do not share. Memcached: on all its servers that answer.
     */
    public function __construct(
        public ?int $usedMemory,
        public ?int $maxMemory,
        public ?string $maxMemoryPolicy,
        public ?int $evictedKeys,
        public ?float $hitRatio,
        public ?int $clients,
        public ?int $uptimeSeconds,
        public ?int $keys,
    ) {}
}
