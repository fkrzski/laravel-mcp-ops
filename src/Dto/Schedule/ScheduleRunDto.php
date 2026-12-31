<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Schedule;

use Fkrzski\LaravelMcpOps\Enums\Schedule\RunResultEnum;

final readonly class ScheduleRunDto
{
    /**
     * @param  string  $startedAt  Y-m-d H:i:s as the log writes it.
     * @param  RunResultEnum|null  $result  Null while the run is still going, or when the log holds no end of it.
     * @param  string|null  $duration  As schedule:run writes it, e.g. 638.44ms or 1m 3s; null along with the result.
     */
    public function __construct(
        public string $startedAt,
        public ?RunResultEnum $result,
        public ?string $duration,
    ) {}
}
