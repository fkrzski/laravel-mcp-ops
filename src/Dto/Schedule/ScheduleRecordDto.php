<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Schedule;

use Fkrzski\LaravelMcpOps\Enums\Schedule\RunStateEnum;
use Fkrzski\LaravelMcpOps\Enums\Schedule\SkipReasonEnum;

/**
 * One record of the run recorder.
 */
final readonly class ScheduleRecordDto
{
    /**
     * @param  string  $at  When it was written, Y-m-d H:i:s.
     * @param  string|null  $startedAt  When the run it ends started, Y-m-d H:i:s; null for a start, for a skip that never started and for the end of a task in background.
     * @param  int|null  $ms  Null like startedAt.
     */
    public function __construct(
        public string $task,
        public RunStateEnum $state,
        public string $at,
        public ?string $startedAt,
        public ?int $ms,
        public ?SkipReasonEnum $reason,
    ) {}
}
