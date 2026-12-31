<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Schedule;

use Fkrzski\LaravelMcpOps\Dto\Schedule\RunHistoryDto;
use Fkrzski\LaravelMcpOps\Support\Percentiles;

/**
 * Counts the runs and skips of one task within a period, handed over newest first.
 */
final class RunTally
{
    private int $runs = 0;

    private int $failed = 0;

    private int $skipped = 0;

    /** @var list<int> Of the runs that ended. */
    private array $times = [];

    private ?string $lastFailedAt = null;

    public function addSkip(): void
    {
        $this->skipped++;
    }

    /**
     * @param  int|null  $ms  Null for a run without an end.
     * @param  string|null  $failedAt  When a run that failed ended.
     */
    public function addRun(?int $ms, ?string $failedAt): void
    {
        $this->runs++;

        if ($ms !== null) {
            $this->times[] = $ms;
        }

        if ($failedAt !== null) {
            $this->failed++;
            $this->lastFailedAt ??= $failedAt;
        }
    }

    public function history(): RunHistoryDto
    {
        $times = $this->times;
        sort($times);

        return new RunHistoryDto(
            runs: $this->runs,
            failed: $this->failed,
            skipped: $this->skipped,
            unfinished: $this->runs - count($times),
            p50Ms: $times === [] ? null : Percentiles::nearestRank($times, 50),
            maxMs: array_last($times),
            lastFailedAt: $this->lastFailedAt,
        );
    }
}
