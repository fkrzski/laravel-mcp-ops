<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Schedule;

enum TaskStatusEnum: string
{
    case OnTime = 'on_time';

    case Late = 'late';

    case NeverSeen = 'never_seen';
}
