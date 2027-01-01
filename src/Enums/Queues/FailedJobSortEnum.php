<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Queues;

enum FailedJobSortEnum: string
{
    case Count = 'count';
    case LastSeen = 'last_seen';
}
