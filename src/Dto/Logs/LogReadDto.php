<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Logs;

use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogCursor;

/**
 * What a read of a log source covered, for the meta of the tool that read it.
 */
final readonly class LogReadDto
{
    /**
     * @param  string  $from  Y-m-d; the oldest day of the source for a period without a first day.
     * @param  string  $until  Y-m-d.
     * @param  string|null  $oldestDay  The day of the oldest entry the source still holds.
     * @param  bool  $incomplete  scan_bytes ran out before the read got to the start of the period.
     * @param  string|null  $readBackTo  The time of the oldest record read before scan_bytes ran out, Y-m-d H:i:s.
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
