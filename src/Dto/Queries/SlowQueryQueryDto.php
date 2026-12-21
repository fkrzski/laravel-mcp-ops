<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queries;

use Fkrzski\LaravelMcpOps\Enums\Queries\QuerySortEnum;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;

final readonly class SlowQueryQueryDto
{
    public function __construct(
        public LogPeriod $period,
        public QuerySortEnum $sort,
        public int $limit,
    ) {}
}
