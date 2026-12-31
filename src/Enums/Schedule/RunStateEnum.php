<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Schedule;

/**
 * What a record of the run recorder tells of a task.
 */
enum RunStateEnum: string
{
    case Started = 'started';
    case Done = 'done';
    case Failed = 'failed';
    case Skipped = 'skipped';
}
