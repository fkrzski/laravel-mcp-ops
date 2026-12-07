<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Logs;

/**
 * The meta of a tool that counts the entries of a whole period, so it also tells how far scan_bytes let it read.
 */
final readonly class LogPeriodMetaDto
{
    /**
     * @param  string|null  $oldestDay  The day of the oldest entry the source still holds.
     * @param  list<string>  $masks  The built-in masks applied to the text.
     * @param  int  $customMasks  How many masks of the application's own were applied too.
     * @param  bool  $incomplete  scan_bytes ran out before the start of the period, so the numbers leave out what is older than readBackTo.
     * @param  string|null  $readBackTo  The time of the oldest entry read, Y-m-d H:i:s; null once the whole period was read.
     */
    public function __construct(
        public string $source,
        public string $from,
        public string $until,
        public ?string $oldestDay,
        public array $masks,
        public int $customMasks,
        public bool $incomplete,
        public ?string $readBackTo,
    ) {}
}
