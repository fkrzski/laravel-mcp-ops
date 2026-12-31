<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

use Fkrzski\LaravelMcpOps\Enums\Queues\FailedJobSortEnum;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;

final readonly class FailedJobQueryDto
{
    public function __construct(
        public LogPeriod $period,
        public FailedJobSortEnum $sort,
        public int $limit,
    ) {}
}
