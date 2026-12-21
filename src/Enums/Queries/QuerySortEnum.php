<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Queries;

enum QuerySortEnum: string
{
    case Total = 'total';

    case Count = 'count';

    case P95 = 'p95';
}
