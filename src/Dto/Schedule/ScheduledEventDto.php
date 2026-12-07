<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Schedule;

/**
 * What the schedule tool keeps of one task of the application's scheduler, as it was defined: its text still needs masking before it leaves the application.
 */
final readonly class ScheduledEventDto
{
    /**
     * @param  string|null  $description  The description of the task; for a callback or a job, what schedule:run shows in its place. Null for a command without one.
     * @param  string|null  $command  The command line of a command task, as schedule:list shows it. Null for a callback or a job.
     * @param  string  $logKey  What schedule:run writes between the brackets of the Running line of the task.
     * @param  string  $timezone  The one the cron expression is read in.
     * @param  list<string>  $environments  The only environments the task runs in; empty for every one.
     * @param  bool  $filtered  The task runs only when its when() or skip() callbacks allow, which are never called here.
     */
    public function __construct(
        public ?string $description,
        public ?string $command,
        public string $logKey,
        public string $expression,
        public string $timezone,
        public bool $withoutOverlapping,
        public bool $onOneServer,
        public bool $inBackground,
        public array $environments,
        public bool $filtered,
    ) {}
}
