<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Logs;

enum ExceptionSortEnum: string
{
    case Count = 'count';
    case LastSeen = 'last_seen';
}
