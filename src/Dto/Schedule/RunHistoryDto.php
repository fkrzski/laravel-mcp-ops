<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Schedule;

/**
 * The runs of one task that started within a period, and its skips.
 */
final readonly class RunHistoryDto
{
    /**
     * @param  int  $unfinished  The runs without an end: still going, or killed before it.
     * @param  int|null  $p50Ms  By the nearest rank over the runs that ended, however they did; null without one.
     * @param  string|null  $lastFailedAt  When the newest run that failed ended, Y-m-d H:i:s.
     */
    public function __construct(
        public int $runs,
        public int $failed,
        public int $skipped,
        public int $unfinished,
        public ?int $p50Ms,
        public ?int $maxMs,
        public ?string $lastFailedAt,
    ) {}
}
