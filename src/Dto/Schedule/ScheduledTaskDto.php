<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Schedule;

use Fkrzski\LaravelMcpOps\Enums\Schedule\TaskStatusEnum;

final readonly class ScheduledTaskDto
{
    /**
     * @param  string|null  $description  Null for a command without one.
     * @param  string|null  $command  Null for a callback or a job.
     * @param  string  $timezone  The one the cron expression is read in.
     * @param  string  $nextRun  Y-m-d H:i:s in the timezone of the log.
     * @param  list<string>  $environments  The only environments the task runs in; empty for every one.
     * @param  bool  $filtered  The task runs only when its when() or skip() callbacks allow, so only a log with its skips can tell it is late.
     * @param  bool  $otherEnvironment  The task does not run in this environment, so it is never late.
     * @param  ScheduleRunDto|null  $lastRun  The newest run in the log; null when it holds none.
     * @param  ScheduleSkipDto|null  $lastSkip  The newest skip since lastRun started; null without one, or when the log holds no records of the run recorder.
     * @param  RunHistoryDto|null  $history  Null without a period, or when the log holds no records of the run recorder.
     */
    public function __construct(
        public ?string $description,
        public ?string $command,
        public string $expression,
        public string $timezone,
        public string $nextRun,
        public bool $withoutOverlapping,
        public bool $onOneServer,
        public bool $inBackground,
        public array $environments,
        public bool $filtered,
        public bool $otherEnvironment,
        public ?ScheduleRunDto $lastRun,
        public ?ScheduleSkipDto $lastSkip,
        public TaskStatusEnum $status,
        public ?RunHistoryDto $history,
    ) {}
}
