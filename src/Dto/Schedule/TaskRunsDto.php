<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Schedule;

/**
 * What a log tells of the runs of one task.
 */
final readonly class TaskRunsDto
{
    /**
     * @param  list<ScheduleSkipDto>  $skips  Newest first, the newest skip for each reason since the last run started.
     */
    public function __construct(
        public ?ScheduleRunDto $lastRun = null,
        public array $skips = [],
        public ?RunHistoryDto $history = null,
    ) {}
}
