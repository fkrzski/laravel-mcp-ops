<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

final readonly class FailedJobGroupDto
{
    /**
     * @param  string|null  $job  The masked display name of the jobs; null when their payload holds none that can be read.
     * @param  string|null  $class  Of the exception thrown last, not of its causes; null for one that cannot be read.
     * @param  string  $message  Of the newest job, masked and cut short, with numbers, UUIDs and hex strings replaced by a marker.
     * @param  string|null  $location  file:line relative to the application: the first place outside vendor/ and the entry files. Null when there is none.
     * @param  array<string, int>  $perDay  Jobs per day they failed on, Y-m-d, oldest first; a day without any is left out.
     * @param  array<string, int>|null  $perHour  Jobs per hour they failed in, H, oldest first, for a period of one day; null for a longer one.
     * @param  string  $firstSeen  When the oldest job of the period failed, Y-m-d H:i:s.
     * @param  string  $lastSeen  When the newest one did.
     * @param  array<string, int>  $queues  Jobs per connection:queue, most first.
     * @param  list<string>  $newestIds  At most five, newest first, as queue:retry takes them.
     * @param  string|null  $sample  The exception of the newest job, masked and cut short as an entry of log-entries, or null once the answer holds as much text as it may.
     */
    public function __construct(
        public ?string $job,
        public ?string $class,
        public string $message,
        public ?string $location,
        public int $count,
        public array $perDay,
        public ?array $perHour,
        public string $firstSeen,
        public string $lastSeen,
        public array $queues,
        public array $newestIds,
        public ?string $sample,
    ) {}
}
