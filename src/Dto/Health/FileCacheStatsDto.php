<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Health;

final readonly class FileCacheStatsDto
{
    /**
     * @param  bool  $incomplete  Counting stopped at mcp-ops.health.cache_files, so the store holds more.
     */
    public function __construct(
        public int $files,
        public int $bytes,
        public bool $incomplete,
    ) {}
}
