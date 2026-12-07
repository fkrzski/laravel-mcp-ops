<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Health;

final readonly class DiskHealthDto
{
    /**
     * @param  int|null  $freeBytes  Of the filesystem storage_path() sits on; null while that directory is not there.
     * @param  list<LogFilesDto>  $logs  In the order of mcp-ops.sources.
     */
    public function __construct(
        public ?int $freeBytes,
        public ?int $totalBytes,
        public array $logs,
    ) {}
}
