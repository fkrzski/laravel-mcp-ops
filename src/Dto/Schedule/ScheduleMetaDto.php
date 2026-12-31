<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Schedule;

final readonly class ScheduleMetaDto
{
    /**
     * @param  string  $source  The source the runs were read from.
     * @param  string  $timezone  The one of every time in the answer, as the log writes it.
     * @param  string|null  $from  The first day history counts, Y-m-d; null without a period.
     * @param  string|null  $until  The last day history counts, Y-m-d; null without a period.
     * @param  string|null  $oldestDay  The day of the oldest entry the source still holds, so the oldest run the tool can see.
     * @param  list<string>  $masks  The built-in masks applied to the text.
     * @param  int  $customMasks  How many masks of the application's own were applied too.
     * @param  bool  $incomplete  scan_bytes ran out before every task was found and the period read, so never_seen and history only cover what is newer than readBackTo.
     * @param  string|null  $readBackTo  The time of the oldest entry read, Y-m-d H:i:s; null when reading did not run out.
     */
    public function __construct(
        public string $source,
        public string $timezone,
        public ?string $from,
        public ?string $until,
        public ?string $oldestDay,
        public array $masks,
        public int $customMasks,
        public bool $incomplete,
        public ?string $readBackTo,
    ) {}
}
