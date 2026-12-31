<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Schedule;

use Fkrzski\LaravelMcpOps\Enums\Schedule\SkipReasonEnum;

final readonly class ScheduleSkipDto
{
    /**
     * @param  string  $at  Y-m-d H:i:s as the log writes it.
     * @param  SkipReasonEnum|null  $reason  Null where Laravel told none, as before 13.41.
     */
    public function __construct(
        public string $at,
        public ?SkipReasonEnum $reason,
    ) {}
}
