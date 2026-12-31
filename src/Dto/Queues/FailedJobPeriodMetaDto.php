<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

use Fkrzski\LaravelMcpOps\Enums\Queues\FailedJobDriverEnum;

final readonly class FailedJobPeriodMetaDto
{
    /**
     * @param  string|null  $oldestDay  The day the oldest job in the store failed; null for an empty store.
     * @param  list<string>  $masks  The built-in masks applied to the text.
     * @param  int  $customMasks  How many masks of the application's own were applied too.
     * @param  bool  $incomplete  scan_bytes ran out before the start of the period, so the numbers leave out what is older than readBackTo.
     * @param  string|null  $readBackTo  When the oldest job read failed, Y-m-d H:i:s; null once the whole period was read.
     */
    public function __construct(
        public ?FailedJobDriverEnum $driver,
        public string $from,
        public string $until,
        public ?string $oldestDay,
        public array $masks,
        public int $customMasks,
        public bool $incomplete,
        public ?string $readBackTo,
    ) {}
}
