<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Logs;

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

    public function scanBudget(): string
    {
        return intdiv($this->scanBytes, 1024 ** 2).' MB';
    }
}
