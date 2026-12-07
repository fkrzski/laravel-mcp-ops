<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Logs;

/**
 * How much one answer of a tool may hold, from mcp-ops.limits.
 */
final readonly class LogLimits
{
    public function __construct(
        public int $defaultEntries,
        public int $maxEntries,
        public int $pageCharacters,
        public int $scanBytes,
        public int $entryCharacters,
        public int $lineCharacters,
        public int $frameCharacters,
        public int $defaultGroups,
        public int $maxGroups,
        public int $defaultJobs,
        public int $maxJobs,
        public int $defaultRoutes,
        public int $maxRoutes,
    ) {}

    /**
     * scan_bytes as the notes and descriptions of the tools tell it, e.g. 128 MB.
     */
    public function scanBudget(): string
    {
        return intdiv($this->scanBytes, 1024 ** 2).' MB';
    }
}
