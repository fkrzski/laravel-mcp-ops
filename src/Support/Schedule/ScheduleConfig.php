<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Schedule;

final readonly class ScheduleConfig
{
    /**
     * @param  string|null  $source  The name of the console source that holds the output of schedule:run; null hides the tool.
     * @param  int  $toleranceMinutes  How long after its due time a run may start before the task counts as late.
     */
    public function __construct(
        public ?string $source,
        public int $toleranceMinutes,
    ) {}
}
