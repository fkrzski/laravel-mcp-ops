<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Schedule;

final readonly class ScheduleConfig
{
    /**
     * @param  bool  $record  Whether the runs of the tasks are logged at all.
     * @param  string|null  $channel  The channel of config/logging.php that gets the records; null writes a file of their own.
     * @param  string|null  $source  The name of the monolog source that holds the records, or of the console source that holds the output of schedule:run; null hides the tool.
     * @param  int  $toleranceMinutes  How long after its due time a run may start before the task counts as late.
     */
    public function __construct(
        public bool $record,
        public ?string $channel,
        public ?string $source,
        public int $toleranceMinutes,
    ) {}
}
