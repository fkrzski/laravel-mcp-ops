<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Logs;

/**
 * Entries of one error: the same exception class thrown from the same place, or the same message logged without an exception.
 */
final readonly class ExceptionGroupDto
{
    /**
     * @param  string|null  $class  Null for entries logged without an exception.
     * @param  string  $message  Of the newest entry, masked and cut short, with numbers, UUIDs and hex strings replaced by a marker.
     * @param  string|null  $location  file:line relative to the application: the first stack frame outside vendor/ and the entry files. Null when no such frame is left.
     * @param  array<string, int>  $perDay  Entries per day of the log's timestamps, Y-m-d, oldest first; a day without any is left out.
     * @param  array<string, int>|null  $perHour  Entries per hour of the log's timestamps, H, oldest first, for a period of one day; an hour without any is left out. Null for a longer period, so the answer does not grow with it.
     * @param  string  $firstSeen  The oldest entry in the period, Y-m-d H:i:s as the log writes it.
     * @param  string  $lastSeen  The newest entry in the period.
     * @param  LogEntryDto|null  $sample  The newest entry as log-entries returns it, or null once the answer holds as much text as it may.
     */
    public function __construct(
        public ?string $class,
        public string $message,
        public ?string $location,
        public int $count,
        public array $perDay,
        public ?array $perHour,
        public string $firstSeen,
        public string $lastSeen,
        public ?LogEntryDto $sample,
    ) {}
}
