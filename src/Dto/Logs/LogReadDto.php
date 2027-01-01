<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Logs;

use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogCursor;

final readonly class LogReadDto
{
    /**
     * @param  string  $from  Y-m-d, or Y-m-d H:i:s for a period asked for with a time; the oldest day of the source for the whole log.
     * @param  string  $until  Y-m-d, or Y-m-d H:i:s.
     * @param  string|null  $oldestDay  The day of the oldest entry the source still holds.
     * @param  bool  $incomplete  The read stopped at scan_bytes before the start of the period.
     * @param  string|null  $readBackTo  The time of the oldest record read, Y-m-d H:i:s, or the end of until when none was.
     * @param  LogCursor|null  $next  Where the next page starts, once the read stopped before the start of the period.
     */
    public function __construct(
        public string $source,
        public string $from,
        public string $until,
        public ?string $oldestDay,
        public bool $incomplete,
        public ?string $readBackTo,
        public ?LogCursor $next,
    ) {}
}
