<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Logs;

/**
 * The orders the exceptions tool lists its groups in, both highest first.
 */
enum ExceptionSortEnum: string
{
    case Count = 'count';
    case LastSeen = 'last_seen';
}
